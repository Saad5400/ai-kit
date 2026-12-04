<?php

namespace Saad\AiKit\Replies;

/**
 * One deterministic look at a reply BEFORE it ends the turn. Return null when
 * the reply stands, or a nudge — a short instruction to the model — when it
 * must be redone. The kit then re-requests the step ONCE with the nudge as a
 * transient user message (never persisted), and the retry replaces the
 * reply ({@see ReplyChecks}). One retry per turn, shared by every check: a
 * check cannot loop the model, and a check that fires on the retry too is
 * simply not asked again.
 *
 * A check must be cheap and pure (no model calls); it runs on every step
 * that would end a turn.
 */
interface ReplyCheck
{
    public function check(string $reply, TurnSoFar $turn): ?string;
}
