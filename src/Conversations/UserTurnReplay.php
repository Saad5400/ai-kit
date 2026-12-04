<?php

namespace Saad\AiKit\Conversations;

use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\UserMessage;

/**
 * How PRIOR user turns replay to the model. Default (and every agent that
 * does not opt in): exactly as stored — the whole prompt envelope, per-turn
 * context and all, which is what every app did before 0.17.0.
 *
 * Opted in ({@see ReplaysUserWords} with `replayUserEnvelopes()` false, or
 * `ai-kit.conversations.replay_user_envelopes` = false for every agent that
 * uses the trait): each prior user turn replays as
 * {@see UserPromptEnvelope::replayText()} — the user's words plus the blocks
 * the envelope marked to keep (attachment extractions), so a later «أكمل»
 * still has the file's contents. The stored row and its attachments are
 * untouched; only what the model is sent changes.
 */
final class UserTurnReplay
{
    /**
     * @param  iterable<int, Message>  $messages
     * @return list<Message>
     */
    public static function apply(iterable $messages, bool $envelopes): array
    {
        $out = [];

        foreach ($messages as $message) {
            $out[] = $envelopes ? $message : self::userWords($message);
        }

        return $out;
    }

    private static function userWords(Message $message): Message
    {
        if ($message->role !== MessageRole::User || ! is_string($message->content)) {
            return $message;
        }

        $text = UserPromptEnvelope::replayText($message->content);

        if ($text === $message->content) {
            return $message;
        }

        return $message instanceof UserMessage
            ? new UserMessage($text, $message->attachments)
            : new Message(MessageRole::User, $text);
    }
}
