<?php

namespace Saad\AiKit\Streaming;

use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Streaming\Events\Error;
use Saad\AiKit\Conversations\ReplyText;

/**
 * What one folded stream produced: the bookkeeping the mapper collects while
 * mapping (whether or not the corresponding wire events were emitted), handed
 * to the `done`-payload closure and returned to the caller. Tool results feed
 * post-stream extension events (uqucc extracts citations from them); usage
 * feeds spend recording.
 */
class StreamResult
{
    public bool $failed = false;

    public ?Error $error = null;

    /**
     * The text actually emitted on the wire, after the transformer pipeline —
     * EVERY step's text, narration included. The reply is {@see answer()}.
     */
    public string $text = '';

    /**
     * The wire text split per step (a new entry at each `StreamStart`, i.e.
     * each model round trip), for {@see answer()}.
     *
     * @var list<string>
     */
    public array $stepTexts = [];

    /** @var list<ToolCall> */
    public array $toolCalls = [];

    /** @var list<ToolResult> */
    public array $toolResults = [];

    public ?TextUsage $usage = null;

    /**
     * The conversation a turn that did not complete was stored in (see
     * {@see StoredConversation}) — set on the failed path, null otherwise.
     * A completed turn's id comes from the vendor response as always.
     */
    public ?string $conversationId = null;

    /**
     * The reply as rewritten after the stream ({@see StreamEventMapper::rewriteReply()},
     * or a retried final step) — what {@see answer()} returns once set, and
     * what the `replace {text}` frame carried. Null: nothing was rewritten.
     */
    public ?string $reply = null;

    /**
     * Whether the gateway re-requested the CURRENT (last) step
     * ({@see Events\StepRetried}) — its superseded text streamed, so the
     * mapper sends `replace` with the step's final text.
     */
    public bool $finalStepRetried = false;

    /**
     * Whether the turn paused on a tool that needs approval
     * (a ToolApprovalRequest). Its text is a lead-in to the card, not a
     * reply, so the mapper runs no rewriters and sends no `replace`; the
     * resumed turn settles its own reply.
     */
    public bool $paused = false;

    /**
     * The stored assistant message this turn's reply lives in, when the
     * fold could see the remembering response (null otherwise).
     */
    public ?string $assistantMessageId = null;

    /**
     * The reply this turn delivers — the last step's wire text, under the
     * kit's one rule ({@see ReplyText}); the whole {@see $text} when
     * `ai-kit.chat.reply.final_step_only` is off. Use it for a `done`
     * payload's message text instead of `$text`.
     */
    public function answer(bool $fallbackToWhole = true): string
    {
        if ($this->reply !== null) {
            return $this->reply;
        }

        if (! ReplyText::finalStepOnly() || $this->stepTexts === []) {
            return $this->text;
        }

        return ReplyText::fromSteps($this->stepTexts, $fallbackToWhole);
    }
}
