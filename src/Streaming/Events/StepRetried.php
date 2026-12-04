<?php

namespace Saad\AiKit\Streaming\Events;

use Laravel\Ai\Streaming\Events\StreamEvent;
use Saad\AiKit\Replies\ReplyChecks;
use Saad\AiKit\Streaming\StreamResult;

/**
 * Yielded by the gateway, INSIDE a step, right before it re-requests that
 * step and lets the retry REPLACE what the step said so far (today: a
 * reply-check retry — {@see ReplyChecks}; `reason`
 * is the name of the check that sent it back).
 * The step's stored text is the retry's alone; a fold that tracks the
 * reply from the stream (the mapper's {@see StreamResult::answer()})
 * starts the step's text over here. Not a step boundary: laravel/ai and the
 * kit's InterruptedTurns only cut steps at StreamStart, and every other
 * consumer ignores an event it does not know. Never reaches the wire.
 */
class StepRetried extends StreamEvent
{
    public function __construct(
        public string $id,
        public string $reason,
        public int $timestamp,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'invocation_id' => $this->invocationId,
            'type' => 'step_retried',
            'reason' => $this->reason,
            'timestamp' => $this->timestamp,
        ];
    }
}
