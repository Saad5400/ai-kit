<?php

namespace Saad\AiKit\Replies;

/**
 * Implemented by an agent that picks its own default reply checks instead of
 * `ai-kit.chat.reply_checks.defaults` — return `[]` to turn them off for
 * that agent (a surface where "I'll get back to you" is a legitimate
 * ending). Checks registered for the turn with {@see ReplyChecks::register()}
 * still run.
 */
interface ConfiguresReplyChecks
{
    /**
     * @return list<class-string<ReplyCheck>>
     */
    public function replyChecks(): array;
}
