<?php

namespace Saad\AiKit\Gateway;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\TextResponse;
use Saad\AiKit\Conversations\UserPromptEnvelope;
use Saad\AiKit\Usage\UsageEvent;
use Throwable;

/**
 * laravel/ai's conversation-title call, metered on its own.
 *
 * RememberConversation::generateTitle() prompts laravel/ai's
 * ConversationTitleAgent (≥ 1.4; before that a bare
 * `textGenerationLoop()->generate()`), so its cost lands in the turn's spend
 * collector and would be billed to the user as part of their first turn,
 * under the turn's model. Since 1.4 the title run also fires its own
 * PromptingAgent / AgentPrompted / AgentFailed: the kit's usage listeners
 * skip it ({@see isTitleAgent()}) — this class writes its ONE row, so a
 * title is never metered twice nor drains the turn's collector. The kit's loop
 * recognises the call ({@see isTitleCall()}: the vendor's fixed title
 * instruction, no tools; RememberConversation.php is pinned by the drift
 * guard) and:
 *  - runs it on `ai-kit.conversations.title_model`, else the provider's
 *    cheapest model — which the kit resolves to the chat lane when the app
 *    configured none ({@see GuardedOpenRouterProvider::cheapestTextModel()});
 *  - takes its spend OUT of the turn's collector (the collector is restored
 *    to what it held before the call) and writes it as its own usage row,
 *    feature `conversation_title` ({@see UsageEvent::record()});
 *  - titles from the user's WORDS, not a kit envelope's context
 *    ({@see UserPromptEnvelope::titleText()}, {@see messages()}).
 */
final class ConversationTitle
{
    public const FEATURE = 'conversation_title';

    /** The opening of laravel/ai's title instruction (RememberConversation). */
    public const INSTRUCTION_PREFIX = 'Generate a concise 3-5 word title for a conversation';

    /**
     * The agent laravel/ai prompts for a conversation's title (≥ 1.4). Its
     * run is metered by {@see metered()} alone, so every agent-event
     * listener that writes or drains usage skips it.
     */
    public static function isTitleAgent(mixed $agent): bool
    {
        return $agent instanceof ConversationTitleAgent;
    }

    /**
     * @param  array<int, mixed>  $tools
     */
    public static function isTitleCall(?string $instructions, array $tools): bool
    {
        return $tools === [] && is_string($instructions) && str_starts_with($instructions, self::INSTRUCTION_PREFIX);
    }

    /**
     * The title call's messages with a kit envelope reduced to the user's
     * words (the vendor sends `Str::limit($prompt, 500)`, mostly context).
     *
     * @param  array<int, mixed>  $messages
     * @return array<int, mixed>
     */
    public static function messages(array $messages): array
    {
        return array_map(function (mixed $message): mixed {
            if (! $message instanceof UserMessage || ! is_string($message->content)) {
                return $message;
            }

            $words = UserPromptEnvelope::titleText($message->content);

            return $words === $message->content ? $message : new UserMessage(Str::limit($words, 500), $message->attachments);
        }, $messages);
    }

    public static function model(string $fallback): string
    {
        $model = config('ai-kit.conversations.title_model');

        return is_string($model) && $model !== '' ? $model : $fallback;
    }

    /**
     * @param  Closure(string): TextResponse  $call
     */
    public static function metered(TextProvider $provider, string $model, Closure $call): TextResponse
    {
        $spend = self::collector();
        $before = $spend !== null ? self::snapshot($spend) : null;
        $started = hrtime(true);
        $status = 'ok';
        $response = null;

        try {
            return $response = $call($model);
        } catch (Throwable $e) {
            $status = 'failed';

            throw $e;
        } finally {
            $cost = null;
            $ids = [];

            if ($spend !== null && $before !== null) {
                $cost = max(0.0, $spend->totalCost() - $before['total']);
                $ids = array_values(array_diff($spend->generationIds(), $before['ids'][1], $before['ids'][0]));

                self::restore($spend, $before);
            }

            UsageEvent::record(
                source: 'laravel/ai:conversation-title',
                provider: $provider->name(),
                model: $model,
                costUsd: $cost !== null && $cost > 0 ? $cost : null,
                status: $status,
                durationMs: (int) ((hrtime(true) - $started) / 1_000_000),
                promptTokens: (int) ($response?->usage->inputTokens ?? 0),
                completionTokens: (int) ($response?->usage->outputTokens ?? 0),
                feature: self::FEATURE,
                attributes: $ids !== [] ? ['generation_ids' => $ids] : [],
            );
        }
    }

    private static function collector(): ?SpendCollector
    {
        $container = Container::getInstance();

        return $container->bound(SpendCollector::class) ? $container->make(SpendCollector::class) : null;
    }

    /**
     * @return array{total: float, cost: array<int, float>, ids: array<int, list<string>>, pending: list<string>}
     */
    private static function snapshot(SpendCollector $spend): array
    {
        return [
            'total' => $spend->totalCost(),
            'cost' => [1 => $spend->totalCost(true), 0 => $spend->totalCost(false)],
            'ids' => [1 => $spend->generationIds(true), 0 => $spend->generationIds(false)],
            'pending' => $spend->pendingGenerationIds(),
        ];
    }

    /**
     * Put the collector back to exactly what the turn had accumulated.
     *
     * @param  array{total: float, cost: array<int, float>, ids: array<int, list<string>>, pending: list<string>}  $before
     */
    private static function restore(SpendCollector $spend, array $before): void
    {
        $spend->flush();

        foreach ([true, false] as $streamed) {
            if ($before['cost'][(int) $streamed] > 0) {
                $spend->recordCost($before['cost'][(int) $streamed], $streamed);
            }

            foreach ($before['ids'][(int) $streamed] as $id) {
                $spend->recordGenerationId($id, $streamed);
            }
        }

        foreach ($before['pending'] as $id) {
            $spend->recordPendingGeneration($id);
        }
    }
}
