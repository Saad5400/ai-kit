<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\ConversationStore;
use Saad\AiKit\Conversations\ConversationContent;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Replies\ConfiguresReplyChecks;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\RememberingApprovalAgent;
use Saad\AiKit\Tests\Support\RememberingPlainAgent;
use Saad\AiKit\Usage\UsageEvent;

/**
 * Catodemy AI audit 2026-12 §2.5: «سأبدأ الترجمة الآن» three times in a
 * row with no tool call — the student paid for seven paused turns and got
 * nothing. A step that closes on a promise while the turn has called no
 * tool gets ONE retry with a nudge, inside the same step.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);

    FragileToolsAgent::$throws = null;
    FragileToolsAgent::$calls = 0;

    $GLOBALS['promiseReplies'] = [];
    $GLOBALS['promiseRequests'] = [];
    Http::fake(function ($request) {
        $GLOBALS['promiseRequests'][] = $request->data();

        return array_shift($GLOBALS['promiseReplies']) ?? throw new OutOfBoundsException('No reply queued.');
    });
});

class RoomyFragileToolsAgent extends FragileToolsAgent
{
    public function maxSteps(): int
    {
        return 6;
    }
}

function promiseQueue(mixed ...$bodies): void
{
    foreach ($bodies as $body) {
        $GLOBALS['promiseReplies'][] = Http::response(is_array($body) ? $body : $body);
    }
}

function promiseText(string $text): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => $text], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3, 'cost' => 0.001]),
    ]);
}

function promiseToolCall(): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_find', 'type' => 'function', 'function' => ['name' => 'FindFile', 'arguments' => '{"id":"a1"}']]]], finishReason: 'tool_calls'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3, 'cost' => 0.001]),
    ]);
}

function promiseRun(string $agent = FragileToolsAgent::class): array
{
    $wire = '';
    $result = (new StreamEventMapper)->run(
        (new $agent)->forUser((object) ['id' => 7])->stream('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model'),
        function (string $event, array $data) use (&$wire) {
            if ($event === 'delta') {
                $wire .= $data['text'];
            }
        },
    );

    return [$result, $wire];
}

function promiseStoredReply(): string
{
    return (string) ConversationContent::reveal(DB::table('agent_conversation_messages')->where('role', 'assistant')->value('content'));
}

it('retries a promise once, and the retry\'s tool call runs', function () {
    promiseQueue(promiseText('تمام، سأبدأ الترجمة الآن.'), promiseToolCall(), promiseText('تمت الترجمة ✅'));

    [$result, $wire] = promiseRun();

    $nudged = $GLOBALS['promiseRequests'][1]['messages'];

    expect($GLOBALS['promiseRequests'])->toHaveCount(3)
        ->and(end($nudged)['role'])->toBe('user')
        ->and(end($nudged)['content'])->toContain('called no tool')
        ->and($nudged[count($nudged) - 2])->toMatchArray(['role' => 'assistant', 'content' => 'تمام، سأبدأ الترجمة الآن.'])
        // the retry offers the same tools
        ->and($GLOBALS['promiseRequests'][1])->toHaveKey('tools')
        ->and(FragileToolsAgent::$calls)->toBe(1)
        ->and($result->failed)->toBeFalse()
        ->and($wire)->toStartWith('تمام، سأبدأ الترجمة الآن.')
        ->and($result->answer())->toBe('تمت الترجمة ✅')
        ->and(promiseStoredReply())->toBe('تمت الترجمة ✅')
        // metered: one usage row, its context flagged, both requests' cost
        ->and(UsageEvent::query()->sole()->context)->toMatchArray(['reply_retried' => 'AnnouncedActionCheck']);
});

it('lets the retry answer instead, and stores the answer without the promise', function () {
    promiseQueue(promiseText("I'll translate it now."), promiseText('I need the file first — please attach it.'));

    [$result] = promiseRun();

    expect($GLOBALS['promiseRequests'])->toHaveCount(2)
        ->and(promiseStoredReply())->toBe('I need the file first — please attach it.')
        ->and($result->answer())->toBe('I need the file first — please attach it.');
});

it('retries only once, even when the retry promises again', function () {
    promiseQueue(promiseText('سأبدأ الترجمة الآن.'), promiseText('سأبدأ الترجمة الآن.'));

    promiseRun();

    expect($GLOBALS['promiseRequests'])->toHaveCount(2)
        ->and(FragileToolsAgent::$calls)->toBe(0);
});

it('QA M1: retries a promise on the final step even after an earlier tool call (the audit case)', function () {
    promiseQueue(
        OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => 'دعيني أفتح الملف المرفق لأفهم المشكلة.']),
            OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_find', 'type' => 'function', 'function' => ['name' => 'FindFile', 'arguments' => '{"id":"a1"}']]]], finishReason: 'tool_calls'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3, 'cost' => 0.001]),
        ]),
        promiseText('فهمت — هذا الملف لم يُترجم كاملًا. سأبدأ ترجمة الملف.'),
        promiseText('أحتاج موافقتك على بطاقة الترجمة أولًا.'),
    );

    // a real step budget: the promise is not on the tool-less final step
    [$result] = promiseRun(RoomyFragileToolsAgent::class);

    expect($GLOBALS['promiseRequests'])->toHaveCount(3)
        ->and($result->answer())->toBe('أحتاج موافقتك على بطاقة الترجمة أولًا.')
        ->and(promiseStoredReply())->toBe('أحتاج موافقتك على بطاقة الترجمة أولًا.');
});

it('QA M2: an agent can turn the default checks off', function () {
    promiseQueue(promiseText('سأبدأ الترجمة الآن.'));

    (new StreamEventMapper)->run(
        (new class extends FragileToolsAgent implements ConfiguresReplyChecks
        {
            public function replyChecks(): array
            {
                return [];
            }
        })->forUser((object) ['id' => 7])->stream('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model'),
        fn () => null,
    );

    expect($GLOBALS['promiseRequests'])->toHaveCount(1);
});

it('does not retry an ordinary answer', function () {
    promiseQueue(promiseText('The answer is 42.'));
    promiseRun();

    expect($GLOBALS['promiseRequests'])->toHaveCount(1);
});

it('does not retry with the switch off', function () {
    config()->set('ai-kit.chat.reply_checks.enabled', false);
    promiseQueue(promiseText('سأبدأ الترجمة الآن.'));
    promiseRun();

    expect($GLOBALS['promiseRequests'])->toHaveCount(1);
});

it('does not retry when the agent offers no tools', function () {
    config()->set('ai-kit.chat.reply_checks.enabled', true);
    promiseQueue(promiseText('سأبدأ الترجمة الآن.'));

    (new StreamEventMapper)->run(
        (new RememberingPlainAgent)->forUser((object) ['id' => 7])->stream('hi', provider: 'openrouter', model: 'test/model'),
        fn () => null,
    );

    expect($GLOBALS['promiseRequests'])->toHaveCount(1);
});

it('retries on the non-streamed path too, replacing the promise', function () {
    promiseQueue(
        OpenRouterSse::completion('سأترجم الملف إلى العربية الآن.'),
        OpenRouterSse::completion('تحتاج إرفاق الملف أولًا.'),
    );

    $response = (new FragileToolsAgent)->forUser((object) ['id' => 7])
        ->prompt('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model');

    expect($GLOBALS['promiseRequests'])->toHaveCount(2)
        ->and($response->text)->toBe('تحتاج إرفاق الملف أولًا.');
});

it('spends the retry per invocation, not per process', function () {
    promiseQueue(
        OpenRouterSse::completion('سأترجم الملف الآن.'),
        OpenRouterSse::completion('أرفق الملف أولًا.'),
        OpenRouterSse::completion('سأترجم الملف الآن.'),
        OpenRouterSse::completion('أرفق الملف أولًا.'),
    );

    // two prompts in one process, no TurnContext turn around either
    foreach ([1, 2] as $_) {
        $response = (new FragileToolsAgent)->forUser((object) ['id' => 7])
            ->prompt('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model');

        expect($response->text)->toBe('أرفق الملف أولًا.');
    }

    expect($GLOBALS['promiseRequests'])->toHaveCount(4);
});

it('QA H3: a blank retry keeps the original answer, with no replace and nothing wiped', function () {
    promiseQueue(promiseText('سأبدأ الترجمة الآن.'), promiseText(''));

    $frames = [];
    $result = (new StreamEventMapper)->run(
        (new FragileToolsAgent)->forUser((object) ['id' => 7])->stream('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model'),
        function (string $event, array $data) use (&$frames) {
            $frames[] = [$event, $data];
        },
    );

    expect(array_column($frames, 0))->not->toContain('replace')
        ->and(end($frames)[1])->not->toHaveKey('reply')
        ->and($result->answer())->toBe('سأبدأ الترجمة الآن.')
        ->and(promiseStoredReply())->toBe('سأبدأ الترجمة الآن.')
        ->and(UsageEvent::query()->sole()->context)->toMatchArray(['reply_retry_dropped' => 'blank']);
});

it('QA M3: a rate-limited retry keeps the original answer instead of failing the turn', function () {
    config()->set('ai-kit.gateway.failover.client_side.enabled', false);
    $GLOBALS['promiseReplies'] = [Http::response(promiseText('I will translate it now.')), Http::response(['error' => ['message' => 'Rate limit exceeded']], 429)];

    [$result, $wire] = promiseRun();

    expect($result->failed)->toBeFalse()
        ->and($wire)->toBe('I will translate it now.')
        ->and(promiseStoredReply())->toBe('I will translate it now.')
        ->and(DB::table('agent_conversation_messages')->where('role', 'assistant')->value('status'))->toBe('completed');
});

it('QA M3: a retry that errors mid-stream keeps the original answer', function () {
    $GLOBALS['promiseReplies'] = [
        Http::response(promiseText('I will translate it now.')),
        Http::response(OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => 'Partial ']),
            ['id' => 'gen-retry', 'error' => ['code' => 502, 'message' => 'Provider returned error']],
        ])),
    ];

    [$result, $wire] = promiseRun();

    expect($result->failed)->toBeFalse()
        ->and($wire)->toBe('I will translate it now.')
        ->and(promiseStoredReply())->toBe('I will translate it now.');
});

it('QA M3: a throwing non-streamed retry keeps the original answer', function () {
    config()->set('ai-kit.gateway.failover.client_side.enabled', false);
    $GLOBALS['promiseReplies'] = [Http::response(OpenRouterSse::completion('سأترجم الملف إلى العربية الآن.')), Http::response(['error' => ['message' => 'Rate limit exceeded']], 429)];

    $response = (new FragileToolsAgent)->forUser((object) ['id' => 7])
        ->prompt('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model');

    expect($response->text)->toBe('سأترجم الملف إلى العربية الآن.');
});

it('re-QA 5: a retry that only calls a gated tool keeps the visible promise as the paused turn\'s lead-in', function () {
    app()->instance(ConversationStore::class, new EncryptedConversationStore);

    promiseQueue(
        promiseText('I will delete widget 4 now.'),
        OpenRouterSse::body([
            OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_del', 'type' => 'function', 'function' => ['name' => 'DeleteWidget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3, 'cost' => 0.001]),
        ]),
    );

    $frames = [];
    $wire = '';
    $result = (new StreamEventMapper)->run(
        (new RememberingApprovalAgent)->forUser((object) ['id' => 7])
            ->stream('delete widget 4', provider: 'openrouter', model: 'test/model'),
        function (string $event, array $data) use (&$frames, &$wire) {
            $frames[] = $event;
            $wire .= $event === 'delta' ? $data['text'] : '';
        },
    );

    $row = DB::table('agent_conversation_messages')->where('role', 'assistant')->sole();

    expect($GLOBALS['promiseRequests'])->toHaveCount(2)
        ->and($result->paused)->toBeTrue()
        ->and($wire)->toBe('I will delete widget 4 now.')
        ->and($frames)->not->toContain('replace')
        ->and(ConversationContent::reveal($row->content))->toBe('I will delete widget 4 now.');
});
