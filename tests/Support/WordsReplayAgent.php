<?php

namespace Saad\AiKit\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Promptable;
use Saad\AiKit\Conversations\ReplaysUserWords;

/** A remembering agent on the kit's replay trait; per-agent switch via a static. */
class WordsReplayAgent implements Agent, Conversational
{
    use Promptable;
    use ReplaysUserWords;

    public static ?bool $envelopes = null;

    public function instructions(): string
    {
        return 'You chat.';
    }

    protected function replayUserEnvelopes(): bool
    {
        return self::$envelopes ?? (bool) config('ai-kit.conversations.replay_user_envelopes', true);
    }
}
