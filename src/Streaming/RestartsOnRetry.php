<?php

namespace Saad\AiKit\Streaming;

/**
 * Optional for a {@see TextTransformer} that keeps per-reply state (an echo
 * guard that only inspects a reply's opening, a counter): {@see restart()}
 * is called when the gateway re-requests a step ({@see Events\StepRetried})
 * after the pipeline flushed what it held, and on the private copy that
 * transforms a rewritten reply ({@see StreamEventMapper::rewriteReply()}) —
 * so the retried step and the rewritten reply are judged as fresh replies.
 */
interface RestartsOnRetry
{
    public function restart(): void;
}
