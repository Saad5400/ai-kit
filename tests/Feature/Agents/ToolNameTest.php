<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Saad\AiKit\Agents\CanonicalToolName;
use Saad\AiKit\Agents\ToolName;
use Saad\AiKit\Approvals\Classified\AskUser;
use Saad\AiKit\Approvals\Classified\ClassifiedTool;
use Saad\AiKit\Conversations\ConversationContent;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Tests\Support\ClassifiedDeleteTool;
use Saad\AiKit\Tests\Support\DeleteWidgetTool;
use Saad\AiKit\Tests\Support\LookupWidgetTool;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\Qa\AppWriteTool;

/**
 * One naming rule for the fleet (audit 2026-12: prompts said snake_case,
 * ClassifiedTool answered to PascalCase, and the model's calls hit nothing).
 */
uses(RefreshDatabase::class);

class SnakeRenamedDeleteWidget extends DeleteWidgetTool
{
    public function name(): string
    {
        return 'delete_widget';
    }
}

class RenamedApprovalAgent implements Agent, Conversational, HasTools
{
    use Promptable;
    use RemembersConversations;

    public static bool $renamed = false;

    public function instructions(): string
    {
        return 'You manage widgets.';
    }

    public function tools(): iterable
    {
        return [new LookupWidgetTool, self::$renamed ? new SnakeRenamedDeleteWidget : new DeleteWidgetTool];
    }
}

class TraitNamedTool
{
    use CanonicalToolName;
}

class DeclaredNameTool extends ClassifiedDeleteTool
{
    public function name(): string
    {
        return 'remove_it';
    }
}

it('derives the canonical snake_case name, and folds every case onto one key', function () {
    expect(ToolName::canonical('App\\Ai\\Tools\\ReadAttachment'))->toBe('read_attachment')
        ->and(ToolName::canonical(new TraitNamedTool))->toBe('trait_named_tool')
        ->and((new TraitNamedTool)->name())->toBe('trait_named_tool')
        ->and(ToolName::key('read_attachment'))->toBe(ToolName::key('ReadAttachment'))->toBe(ToolName::key('readAttachment'));
});

it('names ClassifiedTool and AskUser canonically, keeps the ledger label, and lets a declared name win', function () {
    $tool = new ClassifiedDeleteTool;

    expect($tool->name())->toBe('classified_delete_tool')
        ->and($tool->ledgerActionType())->toBe('ClassifiedDeleteTool')
        ->and((new AskUser)->name())->toBe('ask_user')
        ->and((new DeclaredNameTool)->name())->toBe('remove_it')
        // a declared name stays the ledger label, as before 0.17.0
        ->and((new DeclaredNameTool)->ledgerActionType())->toBe('remove_it');

    config()->set('ai-kit.tools.canonical_names', false);

    expect($tool->name())->toBe('ClassifiedDeleteTool');
});

it('resolves a fold match only when it is unique, logging a collision', function () {
    Log::spy();

    $a = new class
    {
        use CanonicalToolName;
    };

    expect(ToolName::find('DeleteWidget', [new SnakeRenamedDeleteWidget]))->toBeInstanceOf(SnakeRenamedDeleteWidget::class)
        ->and(ToolName::find('delete_widget', [new DeleteWidgetTool]))->toBeInstanceOf(DeleteWidgetTool::class)
        ->and(ToolName::find('nothing', [new DeleteWidgetTool]))->toBeNull()
        ->and(ToolName::find('deleteWidget', [new DeleteWidgetTool, new SnakeRenamedDeleteWidget]))->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c) => str_contains($m, 'folds onto several tools')
        && $c['colliding'] === ['DeleteWidget', 'delete_widget'])->once();
});

it('resumes a call paused under the old name against the renamed tool', function (bool $toolErrors) {
    config()->set('ai-kit.chat.tool_errors.enabled', $toolErrors);
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);

    DeleteWidgetTool::$invocations = 0;
    RenamedApprovalAgent::$renamed = false;

    $replies = [
        OpenRouterSse::body([
            OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_del', 'type' => 'function', 'function' => ['name' => 'DeleteWidget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
        ]),
        OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => 'Widget 4 is gone.'], finishReason: 'stop'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
        ]),
    ];
    Http::fake(function () use (&$replies) {
        return Http::response(array_shift($replies));
    });

    $paused = (new RenamedApprovalAgent)->forUser((object) ['id' => 7])
        ->stream('delete widget 4', provider: 'openrouter', model: 'test/model');
    (new StreamEventMapper)->run($paused, fn () => null);

    // The deploy renames the tool between the pause and the decision.
    RenamedApprovalAgent::$renamed = true;

    $result = (new StreamEventMapper)->run(
        (new RenamedApprovalAgent)->continue($paused->conversationId, (object) ['id' => 7])
            ->stream(Decisions::from(['call_del' => true]), provider: 'openrouter', model: 'test/model'),
        fn () => null,
    );

    expect($result->failed)->toBeFalse()
        ->and(DeleteWidgetTool::$invocations)->toBe(1)
        ->and($result->answer())->toBe('Widget 4 is gone.');
})->with([
    'tool errors on' => [true],
    // QA M4: the fold is not behind the error policy
    'tool errors off' => [false],
]);

it('renames a folded call to the tool\'s real name on the result and the stored step', function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);
    app()->instance(ConversationStore::class, new EncryptedConversationStore);

    $replies = [
        OpenRouterSse::body([
            OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_look', 'type' => 'function', 'function' => ['name' => 'lookup_widget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
        ]),
        OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => 'Found it.'], finishReason: 'stop'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
        ]),
    ];
    Http::fake(function () use (&$replies) {
        return Http::response(array_shift($replies));
    });

    $frames = [];
    $result = (new StreamEventMapper)->run(
        (new RenamedApprovalAgent)->forUser((object) ['id' => 7])->stream('look up 4', provider: 'openrouter', model: 'test/model'),
        function (string $event, array $data) use (&$frames) {
            if ($event === 'tool') {
                $frames[] = ($data['status'] ?? '').':'.($data['name'] ?? '');
            }
        },
    );

    $row = DB::table('agent_conversation_messages')->where('role', 'assistant')->first();
    $steps = json_decode((string) ConversationContent::reveal($row->steps), true);

    expect($result->toolResults[0]->name)->toBe('LookupWidget')
        ->and($steps[0]['tool_calls'][0]['name'])->toBe('LookupWidget')
        // re-QA 3: the running frame carries the resolved name too
        ->and($result->toolCalls[0]->name)->toBe('LookupWidget')
        ->and($frames)->toBe(['running:LookupWidget', 'done:LookupWidget']);
});

it('QA H1: an app ClassifiedTool may declare its own protected actionType()', function () {
    expect(class_exists(AppWriteTool::class))->toBeTrue()
        ->and(method_exists(ClassifiedTool::class, 'actionType'))->toBeFalse();
});
