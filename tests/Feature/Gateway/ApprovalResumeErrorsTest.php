<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\ConversationStore;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Safety\Exceptions\BudgetExceededException;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\Qa\ExplodingAgent;
use Saad\AiKit\Tests\Support\Qa\ExplodingApprovalTool;
use Saad\AiKit\Usage\UsageEvent;

/**
 * QA H4: an approved call that throws on RESUME went through laravel/ai's
 * own catch — the raw message (SQL + a user's email) reached the model, and
 * a control-flow throw was swallowed. It now gets the kit's tool-error
 * treatment, and control flow propagates.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);
    app()->instance(ConversationStore::class, new EncryptedConversationStore);

    ExplodingApprovalTool::$throws = null;
    ExplodingApprovalTool::$calls = 0;

    $GLOBALS['resumeReplies'] = [];
    $GLOBALS['resumeRequests'] = [];
    Http::fake(function ($request) {
        $GLOBALS['resumeRequests'][] = $request->data();

        return Http::response(array_shift($GLOBALS['resumeReplies']) ?? throw new OutOfBoundsException('No reply queued.'));
    });
});

function resumePause(): string
{
    $GLOBALS['resumeReplies'][] = OpenRouterSse::body([
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_purge', 'type' => 'function', 'function' => ['name' => 'purge_widget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
    ]);

    $paused = (new ExplodingAgent)->forUser((object) ['id' => 7])->stream('purge widget 4', provider: 'openrouter', model: 'test/model');
    (new StreamEventMapper)->run($paused, fn () => null);

    return $paused->conversationId;
}

function resumeApprove(string $conversationId)
{
    return (new StreamEventMapper)->run(
        (new ExplodingAgent)->continue($conversationId, (object) ['id' => 7])
            ->stream(Decisions::from(['call_purge' => true]), provider: 'openrouter', model: 'test/model'),
        fn () => null,
    );
}

it('hides a resumed tool\'s raw exception from the model and flags it', function () {
    $conversation = resumePause();

    ExplodingApprovalTool::$throws = new QueryException('pgsql', 'select * from "users" where "email" = ?', ['victim@example.com'], new Exception('SQLSTATE[22P02]: invalid input'));
    $GLOBALS['resumeReplies'][] = OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'Sorry, it failed.'], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3]),
    ]);

    $result = resumeApprove($conversation);

    $tool = collect(end($GLOBALS['resumeRequests'])['messages'])->firstWhere('role', 'tool');

    expect($result->failed)->toBeFalse()
        ->and($tool['content'])->not->toContain('victim@example.com')
        ->and($tool['content'])->not->toContain('select * from')
        ->and($tool['content'])->toContain("The tool 'purge_widget' failed (QueryException).")
        ->and(UsageEvent::query()->orderByDesc('id')->first()->context)->toMatchArray(['tool_error' => 'purge_widget']);
});

it('re-raises a control-flow exception a resumed tool throws', function () {
    $conversation = resumePause();

    ExplodingApprovalTool::$throws = new BudgetExceededException(1.0, 1.0, 60);

    expect(fn () => resumeApprove($conversation))->toThrow(BudgetExceededException::class);
});

it('re-raises resumed control flow with the guard switched off, and stays stock otherwise', function () {
    config()->set('ai-kit.chat.tool_errors.enabled', false);

    $conversation = resumePause();

    ExplodingApprovalTool::$throws = new BudgetExceededException(1.0, 1.0, 60);

    expect(fn () => resumeApprove($conversation))->toThrow(BudgetExceededException::class);
});

it('hands the raw resumed failure to the model with handler_exceptions off (stock)', function () {
    config()->set('ai-kit.chat.tool_errors.handler_exceptions', false);

    $conversation = resumePause();

    ExplodingApprovalTool::$throws = new RuntimeException('raw widget failure');
    $GLOBALS['resumeReplies'][] = OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'Sorry.'], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
    ]);

    $result = resumeApprove($conversation);

    $tool = collect(end($GLOBALS['resumeRequests'])['messages'])->firstWhere('role', 'tool');

    expect($result->failed)->toBeFalse()
        ->and($tool['content'])->toContain('The tool call failed: raw widget failure');
});

it('re-QA 6: a nested agent run inside a resumed tool is not treated as a resume', function () {
    $conversationId = resumePause();

    FragileToolsAgent::$throws = new RuntimeException('nested boom');
    ExplodingApprovalTool::$during = fn () => (new FragileToolsAgent)
        ->prompt('find a1', provider: 'openrouter', model: 'test/model')->text;

    $GLOBALS['resumeReplies'][] = OpenRouterSse::completion('', toolCalls: [['id' => 'call_find', 'type' => 'function', 'function' => ['name' => 'FindFile', 'arguments' => '{"id":"a1"}']]]);
    $GLOBALS['resumeReplies'][] = OpenRouterSse::completion('Could not find it.');
    $GLOBALS['resumeReplies'][] = OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'Done.'], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
    ]);

    try {
        resumeApprove($conversationId);
    } finally {
        ExplodingApprovalTool::$during = null;
        FragileToolsAgent::$throws = null;
    }

    // The nested run's failed tool result is its own step's (named by the
    // real class), not a resume failure.
    $nested = json_encode($GLOBALS['resumeRequests'][2]['messages'] ?? []);

    expect($nested)->toContain('RuntimeException')
        ->and($nested)->not->toContain('ResumedToolFailed');
});
