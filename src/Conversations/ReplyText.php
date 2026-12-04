<?php

namespace Saad\AiKit\Conversations;

use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;

/**
 * THE reply a turn delivers — one rule for every surface (web `done`, the
 * stored `content`, a Telegram message, an MCP answer), so no app re-derives
 * it from the raw stream.
 *
 * THE RULE: the reply is the text of the turn's LAST step — the model's
 * last round trip. Text written in earlier steps was said BEFORE a tool call
 * («خليني أدور…», "Let me check the course material…", a greeting the
 * answer then repeats) and is process, not answer: it stays on the steps
 * (the model's history replays it faithfully) and on the wire (a UI may show
 * it as transient status — the kit's `groupSegments()` files it into the
 * process disclosure), but it is never glued onto the delivered reply.
 *
 *  - completed turn: the last step carried no tool calls; its text IS the answer
 *    (a step-guard wrap-up is merged into that step, so it is included);
 *  - paused turn: the last step holds the calls awaiting a decision; its text
 *    is the card's lead-in;
 *  - a last step with no text at all (the wrap-up off, or failed) falls back
 *    to every step's non-blank text joined — today's behaviour, and better
 *    than an empty bubble. Callers that must never send narration (a reply
 *    under a person's own name) pass `fallbackToWhole: false` and treat ''
 *    as a failed answer.
 *
 * Failed turns are not this class's business: what a failed row shows is the
 * partial text the user watched stream, and the store keeps it as it was.
 *
 * `ai-kit.chat.reply.final_step_only` (default true) switches the rule off
 * fleet-wide: {@see of()} and the store then return the whole text, exactly
 * as before 0.17.0. {@see fromSteps()} always applies the rule — it is the
 * pure function, for callers that already decided.
 */
final class ReplyText
{
    /**
     * Whether the final-step rule is on (`ai-kit.chat.reply.final_step_only`).
     */
    public static function finalStepOnly(): bool
    {
        return (bool) config('ai-kit.chat.reply.final_step_only', true);
    }

    /**
     * The reply a finished (or paused) response delivers, honouring the
     * config switch. Takes the vendor's StreamableAgentResponse (after it
     * was iterated) or any AgentResponse; a response that carries no steps
     * (a resume that ran no model call) returns its text unchanged.
     */
    public static function of(AgentResponse|StreamableAgentResponse $response, bool $fallbackToWhole = true): string
    {
        $whole = (string) $response->text;

        if (! self::finalStepOnly()) {
            return $whole;
        }

        $steps = self::stepsOf($response);

        return $steps === [] ? $whole : self::fromSteps($steps, $fallbackToWhole);
    }

    /**
     * The final-step rule over a step list: vendor {@see Step} objects, the
     * stored `steps` column's arrays (`content`), or plain strings (one per
     * step) — so a stored row, a live response and a fold that tracked its
     * own step texts all go through the same function.
     *
     * @param  iterable<int, Step|array<string, mixed>|string>  $steps
     */
    public static function fromSteps(iterable $steps, bool $fallbackToWhole = true): string
    {
        $texts = [];

        foreach ($steps as $step) {
            $texts[] = self::textOf($step);
        }

        if ($texts === []) {
            return '';
        }

        $last = $texts[array_key_last($texts)];

        if (trim($last) !== '' || ! $fallbackToWhole) {
            return $last;
        }

        return self::whole($texts);
    }

    /**
     * Every step's non-blank text, joined the way the stored history and
     * the vendor's combined text join steps.
     *
     * @param  iterable<int, Step|array<string, mixed>|string>  $steps
     */
    public static function whole(iterable $steps): string
    {
        $parts = [];

        foreach ($steps as $step) {
            $text = self::textOf($step);

            if (trim($text) !== '') {
                $parts[] = $text;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * @return list<Step>
     */
    private static function stepsOf(AgentResponse|StreamableAgentResponse $response): array
    {
        if ($response instanceof AgentResponse) {
            return $response->steps->values()->all();
        }

        // A streamable response keeps its events once iterated; the run's
        // steps ride on its closing StreamEnd (or the ToolApprovalRequest a
        // paused run ends on) — exactly where StreamedAgentResponse reads them.
        $closing = isset($response->events)
            ? $response->events->filter(fn ($event): bool => $event instanceof StreamEnd || $event instanceof ToolApprovalRequest)->last()
            : null;

        return $closing === null ? [] : $closing->steps->values()->all();
    }

    /**
     * @param  Step|array<string, mixed>|string  $step
     */
    private static function textOf(mixed $step): string
    {
        return match (true) {
            $step instanceof Step => $step->text,
            is_array($step) => (string) ($step['content'] ?? $step['text'] ?? ''),
            default => (string) $step,
        };
    }
}
