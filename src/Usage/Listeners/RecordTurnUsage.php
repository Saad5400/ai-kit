<?php

namespace Saad\AiKit\Usage\Listeners;

use Illuminate\Support\Facades\Context;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\AgentResponse;
use Saad\AiKit\Conversations\ReplyText;
use Saad\AiKit\Gateway\ConversationTitle;
use Saad\AiKit\Gateway\SpendCollector;
use Saad\AiKit\Gateway\StepGuard;
use Saad\AiKit\Support\TurnContext;
use Saad\AiKit\Usage\ActiveRuns;
use Saad\AiKit\Usage\Events\TurnUsageRecorded;
use Saad\AiKit\Usage\InterruptedSpend;
use Saad\AiKit\Usage\TraceLogger;
use Saad\AiKit\Usage\UsageEvent;

/**
 * Writes the canonical usage row when a turn completes.
 *
 * Cost comes from ONE place: the exact `usage.cost` OpenRouter reports for
 * the generation, captured by the spend collector. There is no price-table
 * fallback (DECISIONS.md #26c) — the provider already tells us what the turn
 * cost, and a hand-maintained per-million table can only ever drift away from
 * that truth and then quietly bill the difference. A turn whose cost the
 * provider did not report records `cost_usd` NULL with no `cost_source`, and
 * downstream billing waives it rather than guessing.
 *
 * Metering must never break a turn: failures are reported and swallowed.
 */
class RecordTurnUsage
{
    public function __construct(
        protected SpendCollector $spend,
        protected TraceLogger $trace,
        protected ?InterruptedSpend $interrupted = null,
        protected ?ActiveRuns $runs = null,
    ) {}

    public function handle(AgentPrompted $event): void
    {
        // The title run is metered on its own ({@see ConversationTitle}); a
        // row here would bill it twice and drain the turn's collector.
        if (ConversationTitle::isTitleAgent($event->prompt->agent)) {
            return;
        }

        rescue(fn () => $this->record($event));
    }

    protected function record(AgentPrompted $event): void
    {
        $this->runs?->forget($event->invocationId);

        $response = $event->response;
        $usage = $response->usage;
        $model = $response->meta->model ?? $event->prompt->model;
        $participant = $response->conversationUser;

        [$cost, $generationIds, $pending] = $this->collectSpend();
        [$durationMs, $ttftMs] = TurnContext::consume($event->invocationId);

        // What the gateway's step guard observed this turn — a wrap-up
        // completion and why, a stripped markup leak, a salvaged or retried
        // step — so the bench can count the turns that needed rescuing.
        $flags = TurnContext::consumeFlags();

        $costSource = $cost !== null ? 'provider' : null;

        $usageEvent = UsageEvent::create([
            'invocation_id' => $event->invocationId,
            'conversation_id' => $response->conversationId,
            'participant_type' => $participant !== null ? Conversation::participantType($participant) : null,
            'participant_id' => $participant !== null ? (string) Conversation::participantKey($participant) : null,
            'agent' => $event->prompt->agent::class,
            'feature' => Context::get(config('ai-kit.usage.feature_context_key', 'ai-kit.feature')),
            'provider' => $response->meta->provider ?? $event->prompt->provider()->name(),
            'model' => $model,
            'streamed' => $event instanceof AgentStreamed,
            // Column names predate laravel/ai 1.0 and apps read them, so they
            // stay. The values are 1.0's INCLUSIVE counts: input includes
            // cached + cache-written tokens, output includes reasoning —
            // exactly what OpenRouter's prompt/completion_tokens always
            // reported, so the numbers did not move. The breakdown counts are
            // null when a provider does not report them; the columns are not.
            'prompt_tokens' => $usage->inputTokens,
            'completion_tokens' => $usage->outputTokens,
            'cache_write_input_tokens' => $usage->cacheWriteInputTokens ?? 0,
            'cache_read_input_tokens' => $usage->cacheReadInputTokens ?? 0,
            'reasoning_tokens' => $usage->reasoningTokens ?? 0,
            'cost_usd' => $cost,
            'cost_source' => $costSource,
            'generation_ids' => $generationIds !== [] ? $generationIds : null,
            'duration_ms' => $durationMs,
            'ttft_ms' => $ttftMs,
            'status' => $response->hasPendingApprovals() ? 'paused' : 'ok',
            'context' => ($context = $this->withOutcome($response, $flags)) !== [] ? $context : null,
            'created_at' => now(),
        ]);

        $this->trace->turn($usageEvent);

        // Its own rescue: an app listener that throws must not stop the
        // cut-off generations below from being priced.
        rescue(fn () => event(new TurnUsageRecorded($usageEvent)));

        // A generation cut off on the way to completion — a failover attempt,
        // a sub-agent — was still billed: price it after the fact.
        $this->interrupted?->track($usageEvent, $pending, TurnContext::turnId(), TurnContext::turnMeta());
    }

    /**
     * The flags plus `outcome` for a completed turn that did not end well:
     * `max_steps` (the step budget ran out) › `empty` (the turn ran the model
     * and its reply has no text). `status` is NOT touched — apps bill and
     * filter on `ok` (DECISIONS #40). A paused turn, or one that made no
     * model call at all (a rejected approval resumes without one), has no
     * outcome.
     *
     * @param  array<string, mixed>  $flags
     * @return array<string, mixed>
     */
    protected function withOutcome(AgentResponse $response, array $flags): array
    {
        if ($response->hasPendingApprovals()) {
            return $flags;
        }

        $outcome = match (true) {
            ($flags['max_steps'] ?? false) === true,
            ($flags['wrap_up'] ?? null) === StepGuard::STEP_EXHAUSTION => TurnUsageRecorded::MAX_STEPS,
            $response->steps->isNotEmpty() && trim(ReplyText::of($response)) === '' => TurnUsageRecorded::EMPTY,
            default => null,
        };

        return $outcome === null ? $flags : [...$flags, 'outcome' => $outcome];
    }

    /**
     * Read the collector's cost and generation ids, clearing it unless the
     * app still drains it itself (dual-write transition).
     *
     * @return array{0: ?float, 1: list<string>, 2: list<string>}
     */
    protected function collectSpend(): array
    {
        $cost = $this->spend->totalCost();
        $generationIds = $this->spend->generationIds();
        if (! config('ai-kit.usage.drain_spend', true)) {
            // The app drains the collector itself; its pending generations
            // stay with it (priced here, they would be priced again by the
            // next row that reads the undrained collector).
            return [$cost > 0 ? $cost : null, $generationIds, []];
        }

        $pending = $this->spend->pendingGenerationIds();

        $this->spend->flush();

        return [$cost > 0 ? $cost : null, $generationIds, $pending];
    }
}
