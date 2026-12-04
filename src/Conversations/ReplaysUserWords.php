<?php

namespace Saad\AiKit\Conversations;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Messages\Message;

/**
 * Use INSTEAD of laravel/ai's RemembersConversations on an agent whose prior
 * user turns should replay as the user's words plus kept evidence, not as
 * whole prompt envelopes ({@see UserTurnReplay}). Per agent: override
 * {@see replayUserEnvelopes()}; otherwise `ai-kit.conversations.replay_user_envelopes`
 * decides (default true — today's behaviour, so adopting the trait alone
 * changes nothing).
 */
trait ReplaysUserWords
{
    use RemembersConversations {
        messages as protected storedConversationMessages;
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(): iterable
    {
        return UserTurnReplay::apply($this->storedConversationMessages(), $this->replayUserEnvelopes());
    }

    /**
     * Whether prior user turns replay as stored (whole envelopes).
     */
    protected function replayUserEnvelopes(): bool
    {
        return (bool) config('ai-kit.conversations.replay_user_envelopes', true);
    }
}
