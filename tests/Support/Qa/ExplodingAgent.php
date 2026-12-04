<?php

namespace Saad\AiKit\Tests\Support\Qa;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Saad\AiKit\Tests\Support\LookupWidgetTool;

class ExplodingAgent implements Agent, Conversational, HasTools
{
    use Promptable;
    use RemembersConversations;

    public function instructions(): string
    {
        return 'You manage widgets.';
    }

    public function tools(): iterable
    {
        return [new LookupWidgetTool, new ExplodingApprovalTool];
    }
}
