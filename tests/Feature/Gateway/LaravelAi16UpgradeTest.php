<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Exceptions\ToolExecutionException;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ToolInputDelta;
use Laravel\Ai\Streaming\Events\ToolInputError;
use Laravel\Ai\Streaming\Events\ToolInputStart;
use Saad\AiKit\Gateway\ConversationTitle;
use Saad\AiKit\Gateway\ToolCallGuardLoop;
use Saad\AiKit\Safety\Exceptions\AiKilledException;
use Saad\AiKit\Safety\Exceptions\BudgetExceededException;
use Saad\AiKit\Streaming\ErrorCode;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Streaming\TurnCancelledException;
use Saad\AiKit\Support\TurnContext;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\GatewayFactory;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\RememberingNoteAgent;
use Saad\AiKit\Tests\Support\RememberingPlainAgent;
use Saad\AiKit\Usage\UsageEvent;

/**
 * The behaviour laravel/ai 1.3–1.6 changed under the kit (0.18.0): each
 * case pins the guarantee the kit kept, end to end through the guarded
 * OpenRouter provider over faked HTTP.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);

    FragileToolsAgent::$throws = null;
    FragileToolsAgent::$calls = 0;
    RememberingNoteAgent::$saved = [];
    RememberingNoteAgent::$afterSave = null;

    $GLOBALS['upReplies'] = [];
    $GLOBALS['upRequests'] = [];
    Http::fake(function ($request) {
        $GLOBALS['upRequests'][] = $request->data();

        return array_shift($GLOBALS['upReplies']) ?? throw new OutOfBoundsException('No reply queued.');
    });
});

afterEach(fn () => TurnContext::endTurn());

function upQueue(mixed ...$bodies): void
{
    foreach ($bodies as $body) {
        $GLOBALS['upReplies'][] = Http::response($body);
    }
}

function upCallStep(string $tool = 'FindFile'): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => '{"id":"lec1.pdf"}']]]], finishReason: 'tool_calls'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
    ]);
}

function upAnswerStep(string $answer = 'ok'): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => $answer], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
    ]);
}

function upToolMessage(int $request): string
{
    $tool = collect($GLOBALS['upRequests'][$request]['messages'])->firstWhere('role', 'tool');

    return (string) ($tool['content'] ?? '');
}

function upStream(): array
{
    $events = [];
    $result = (new StreamEventMapper)->run(
        (new FragileToolsAgent)->forUser((object) ['id' => 7])->stream('translate lec1', provider: 'openrouter', model: 'test/model'),
        function (string $event, array $data) use (&$events) {
            $events[] = [$event, $data];
        },
    );

    return [$result, $events];
}

// ── 1. ToolExecutionException (laravel/ai 1.4 "let agents recover from tool failures") ──

it('masks a throwing handler on the non-streamed path too, and never reports it', function () {
    Exceptions::fake();

    FragileToolsAgent::$throws = new QueryException('pgsql', 'select * from attachments where uuid = ?', ['lec1.pdf'], new RuntimeException('invalid input syntax'));

    upQueue(
        OpenRouterSse::completion('', toolCalls: [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'FindFile', 'arguments' => '{"id":"lec1.pdf"}']]]),
        OpenRouterSse::completion('That id was not valid.'),
    );

    $response = (new FragileToolsAgent)->forUser((object) ['id' => 7])->prompt('translate lec1', provider: 'openrouter', model: 'test/model');

    expect($response->text)->toBe('That id was not valid.')
        ->and(upToolMessage(1))->toContain("The tool 'FindFile' failed (QueryException).")
        ->not->toContain('select')->not->toContain('lec1.pdf')->not->toContain('The tool call failed:');

    // Stock reports every tool failure; the guard logs a warning instead.
    Exceptions::assertNothingReported();
});

it('ends the turn on control flow a handler throws, on both paths', function (Throwable $exception, string $path) {
    FragileToolsAgent::$throws = $exception;

    if ($path === 'stream') {
        upQueue(upCallStep());

        expect(fn () => upStream())->toThrow($exception::class);
    } else {
        upQueue(OpenRouterSse::completion('', toolCalls: [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'FindFile', 'arguments' => '{}']]]));

        expect(fn () => (new FragileToolsAgent)->forUser((object) ['id' => 7])->prompt('x', provider: 'openrouter', model: 'test/model'))
            ->toThrow($exception::class);
    }

    // The model was never asked again: the turn ended at the throw.
    expect($GLOBALS['upRequests'])->toHaveCount(1);
})->with([
    'stop' => [fn () => new TurnCancelledException],
    'kill switch' => [fn () => new AiKilledException],
    'budget' => [fn () => new BudgetExceededException(2.0, 1.0, 60)],
])->with(['stream', 'prompt']);

it('still ends the turn on control flow with the guard switched off', function () {
    config()->set('ai-kit.chat.tool_errors.enabled', false);
    FragileToolsAgent::$throws = new TurnCancelledException;

    upQueue(upCallStep());

    expect(fn () => upStream())->toThrow(TurnCancelledException::class)
        ->and($GLOBALS['upRequests'])->toHaveCount(1);
});

it('is stock 1.6 recovery with handler_exceptions off: the raw message reaches the model', function () {
    Exceptions::fake();
    config()->set('ai-kit.chat.tool_errors.handler_exceptions', false);
    FragileToolsAgent::$throws = new RuntimeException('disk on fire');

    upQueue(upCallStep(), upAnswerStep());

    [$result] = upStream();

    expect($result->failed)->toBeFalse()
        ->and(upToolMessage(1))->toBe('The tool call failed: disk on fire');

    Exceptions::assertReported(RuntimeException::class);
});

it('unwraps nested tool-execution wrappers', function () {
    $original = new TurnCancelledException;

    expect(ToolCallGuardLoop::unwrap(new ToolExecutionException(new ToolExecutionException($original))))->toBe($original)
        ->and(ToolCallGuardLoop::unwrap($original))->toBe($original);
});

// ── 2. Conversation titles are a ConversationTitleAgent run (1.4 / 1.4.1) ──

it('meters a conversation title once: no agent-event row, the turn row untouched', function () {
    config()->set('ai.conversations.generate_title', true);
    Context::add('ai-kit.feature', 'chat');

    $prompted = [];
    Event::listen(AgentPrompted::class, function (AgentPrompted $event) use (&$prompted) {
        $prompted[] = $event->prompt->agent::class;
    });

    TurnContext::beginTurn('t-title');
    TurnContext::flag('before_title', true);

    // The turn runs first; the conversation (and its title) is stored after it.
    upQueue(
        OpenRouterSse::completion('Sure.', usage: ['prompt_tokens' => 100, 'completion_tokens' => 20, 'cost' => 0.002], id: 'gen-turn'),
        OpenRouterSse::completion('Java Help', usage: ['prompt_tokens' => 30, 'completion_tokens' => 4, 'cost' => 0.0001], id: 'gen-title'),
    );

    (new RememberingPlainAgent)->forUser((object) ['id' => 7])->prompt('help me with java', provider: 'openrouter', model: 'turn/model');

    $rows = UsageEvent::query()->orderBy('id')->get();

    expect($prompted)->toContain(ConversationTitleAgent::class)
        ->and($rows)->toHaveCount(2)
        ->and($rows->where('agent', ConversationTitleAgent::class))->toBeEmpty()
        ->and($rows->firstWhere('feature', ConversationTitle::FEATURE)->generation_ids)->toBe(['gen-title'])
        ->and($rows->firstWhere('feature', 'chat')->generation_ids)->toBe(['gen-turn'])
        ->and($rows->firstWhere('feature', 'chat')->cost_usd)->toEqualWithDelta(0.002, 1e-9)
        // The title run did not consume the turn's flags.
        ->and($rows->firstWhere('feature', 'chat')->context)->toMatchArray(['before_title' => true]);
});

it('records a failed title on its own row only, and the turn still completes', function () {
    config()->set('ai.conversations.generate_title', true);

    upQueue(
        OpenRouterSse::completion('Sure.', id: 'gen-turn'),
        ['error' => ['code' => 400, 'message' => 'bad title request']],
    );

    $response = (new RememberingPlainAgent)->forUser((object) ['id' => 7])->prompt('hello', provider: 'openrouter', model: 'turn/model');

    expect($response->text)->toBe('Sure.')
        ->and(UsageEvent::query()->where('status', 'failed')->get()->pluck('feature')->all())->toBe([ConversationTitle::FEATURE])
        ->and(UsageEvent::query()->where('status', 'ok')->where('agent', RememberingPlainAgent::class)->count())->toBe(1);
});

// ── 4. New stream events (1.4.2) and the finish-less stream (1.6) ──

it('streams tool input ahead of the call under the resolved tool name, and keeps it off the wire', function () {
    $events = [];
    GatewayFactory::streamed(GatewayFactory::gateway(), [
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'lookup', 'arguments' => '{"q":']]]]),
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"x"}']]]], finishReason: 'tool_calls'),
    ], $events);

    $inputs = array_values(array_filter($events, fn ($e) => $e instanceof ToolInputStart || $e instanceof ToolInputDelta));

    expect($inputs)->toHaveCount(3)
        ->and($inputs[0])->toBeInstanceOf(ToolInputStart::class)
        ->and($inputs[0]->toolName)->toBe('lookup');

    // The mapper sends no frame for them: the chip opens on the call.
    upQueue(upCallStep(), upAnswerStep('done'));

    [, $wire] = upStream();

    expect(collect($wire)->where(0, 'tool')->pluck('1.status')->all())->toBe(['running', 'done']);
});

it('ignores a cut-off tool input on the wire', function () {
    $emitted = [];

    (new StreamEventMapper)->run([
        new ToolInputStart('e1', 'call_1', 'FindFile', time()),
        new ToolInputDelta('e2', 'call_1', '{"id":', time()),
        new ToolInputError('e3', 'call_1', 'FindFile', '{"id":', 'did not complete', time()),
    ], function (string $event, array $data) use (&$emitted) {
        $emitted[] = $event;
    });

    expect($emitted)->toBe(['done']);
});

it('fails a stream that ended without a finish reason as provider_unavailable', function () {
    $events = [];
    $step = GatewayFactory::streamed(GatewayFactory::gateway(), [
        OpenRouterSse::chunk(['content' => 'half an ans']),
    ], $events);

    expect($step)->toBeNull()
        ->and(ErrorCode::forException(new StreamErrorException))->toBe(ErrorCode::PROVIDER_UNAVAILABLE)
        ->and(ErrorCode::forException(new StreamErrorException(new Error('e', '400', 'bad', false, time()))))->toBe(ErrorCode::STREAM_ERROR);

    // End to end: the turn fails with the classified code.
    upQueue(OpenRouterSse::body([OpenRouterSse::chunk(['content' => 'half an ans'])]));

    expect(fn () => upStream())->toThrow(StreamErrorException::class);
});

// ── 6. The failed step's usage (1.4.3) ──

it('puts the usage frame seen before an in-stream error on the Error, and on the failed row', function () {
    $failed = [];
    Event::listen(StepFailed::class, function (StepFailed $event) use (&$failed) {
        $failed[] = $event;
    });

    $GLOBALS['upReplies'][] = Http::response(OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'Saving it. '], id: 'gen-save'),
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_save', 'function' => ['name' => 'SaveNote', 'arguments' => '{"text":"buy milk"}']]]], finishReason: 'tool_calls', id: 'gen-save'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5, 'cost' => 0.001], id: 'gen-save'),
    ]));
    $GLOBALS['upReplies'][] = Http::response(OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'I saved'], id: 'gen-died'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 40, 'completion_tokens' => 3], id: 'gen-died'),
        ['id' => 'gen-died', 'error' => ['code' => 502, 'message' => 'Provider returned error']],
    ]));

    $result = (new StreamEventMapper)->run(
        (new RememberingNoteAgent)->forUser((object) ['id' => 7])->stream('remember to buy milk', provider: 'openrouter', model: 'test/model'),
        fn () => null,
    );

    $row = UsageEvent::sole();

    expect($result->failed)->toBeTrue()
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->usage)->toBeInstanceOf(TextUsage::class)
        ->and($failed[0]->usage->inputTokens)->toBe(40)
        ->and($row->status)->toBe('failed')
        // The completed step's tokens plus the failed step's.
        ->and($row->prompt_tokens)->toBe(50)
        ->and($row->completion_tokens)->toBe(8)
        ->and($row->cost_usd)->toEqualWithDelta(0.001, 1e-9);
});

// ── 5. In-body OpenRouter errors are failover-able (1.6) ──

it('classifies an in-body 429 / overload error of a 200 response for failover', function () {
    upQueue(['error' => ['code' => 429, 'message' => 'slow down']]);

    expect(fn () => (new RememberingPlainAgent)->forUser((object) ['id' => 7])->prompt('hi', provider: 'openrouter', model: 'test/model'))
        ->toThrow(RateLimitedException::class);

    upQueue(['error' => ['code' => 529, 'message' => 'overloaded']]);

    expect(fn () => (new RememberingPlainAgent)->forUser((object) ['id' => 8])->prompt('hi', provider: 'openrouter', model: 'test/model'))
        ->toThrow(ProviderOverloadedException::class);
});

it('still turns an empty 200 body into an AiException', function () {
    upQueue('');

    expect(fn () => (new RememberingPlainAgent)->forUser((object) ['id' => 7])->prompt('hi', provider: 'openrouter', model: 'test/model'))
        ->toThrow(AiException::class, 'Empty or invalid OpenRouter response.');
});
