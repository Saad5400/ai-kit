<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\AiManager;
use Laravel\Ai\Exceptions\NoSuchToolException;
use Saad\AiKit\Gateway\GuardedOpenRouterProvider;
use Saad\AiKit\Gateway\ToolCallGuardLoop;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Streaming\TurnCancelledException;
use Saad\AiKit\Support\TurnContext;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Usage\UsageEvent;

/**
 * Catodemy AI audit 2026-12 §6: "Model tried to call unavailable tool
 * 'read_attachment' / 'invoke_tool' / 'CorpusSearch'" failed 7 turns, and a
 * filename passed as an attachment uuid threw a QueryException out of a tool
 * and failed 4 more. Both now come back to the model as tool errors.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);

    FragileToolsAgent::$throws = null;
    FragileToolsAgent::$calls = 0;

    $GLOBALS['guardReplies'] = [];
    $GLOBALS['guardRequests'] = [];
    Http::fake(function ($request) {
        $GLOBALS['guardRequests'][] = $request->data();

        return array_shift($GLOBALS['guardReplies']) ?? throw new OutOfBoundsException('No reply queued.');
    });
});

afterEach(fn () => TurnContext::endTurn());

function guardQueue(string ...$bodies): void
{
    foreach ($bodies as $body) {
        $GLOBALS['guardReplies'][] = Http::response($body);
    }
}

function guardCallStep(string $tool, string $id = 'call_1', string $args = '{"id":"lec1.pdf"}'): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => $id, 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => $args]]]], finishReason: 'tool_calls'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
    ]);
}

function guardAnswerStep(string $answer): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => $answer], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
    ]);
}

/** The tool message the model received on the given request. */
function guardToolMessage(int $request): string
{
    $tool = collect($GLOBALS['guardRequests'][$request]['messages'])->firstWhere('role', 'tool');

    return (string) ($tool['content'] ?? '');
}

function guardRun(): array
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

it('registers the guarded provider for openrouter', function () {
    expect(app(AiManager::class)->textProvider('openrouter'))->toBeInstanceOf(GuardedOpenRouterProvider::class)
        ->and(app(AiManager::class)->textProvider('openrouter')->textGenerationLoop())->toBeInstanceOf(ToolCallGuardLoop::class);
});

it('answers an unknown tool with a tool error naming the real tools, and the turn completes', function () {
    TurnContext::beginTurn('t-unknown');
    Log::spy();

    guardQueue(guardCallStep('read_attachment'), guardAnswerStep('I could not open that file, but here is what I know.'));

    [$result, $events] = guardRun();

    expect($result->failed)->toBeFalse()
        ->and($result->answer())->toBe('I could not open that file, but here is what I know.')
        ->and(guardToolMessage(1))->toContain("Tool 'read_attachment' does not exist")->toContain('Available tools: FindFile')
        ->and($events)->toContain(['tool', ['id' => 'call_1', 'name' => 'read_attachment', 'status' => 'done', 'successful' => false]])
        ->and(UsageEvent::query()->sole()->context)->toMatchArray(['unknown_tool' => 'read_attachment']);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'does not exist'))->once();
});

it('hands a throwing handler back as a tool error, never leaking a database message', function () {
    TurnContext::beginTurn('t-throw');

    FragileToolsAgent::$throws = new QueryException('pgsql', 'select * from attachments where uuid = ?', ['lec1.pdf'], new RuntimeException('invalid input syntax for type uuid: "lec1.pdf"'));

    guardQueue(guardCallStep('FindFile'), guardAnswerStep('That file id was not valid.'));

    [$result, $events] = guardRun();

    expect($result->failed)->toBeFalse()
        ->and(FragileToolsAgent::$calls)->toBe(1)
        ->and(guardToolMessage(1))->toContain("The tool 'FindFile' failed (QueryException).")
        ->not->toContain('select')->not->toContain('lec1.pdf')
        ->and($events)->toContain(['tool', ['id' => 'call_1', 'name' => 'FindFile', 'status' => 'done', 'successful' => false]])
        ->and(UsageEvent::query()->sole()->context)->toMatchArray(['tool_error' => 'FindFile']);
});

it('exposes the message of an argument-shaped exception', function () {
    FragileToolsAgent::$throws = new InvalidArgumentException('id must be an attachment uuid, got "lec1.pdf"');

    guardQueue(guardCallStep('FindFile'), guardAnswerStep('ok'));

    guardRun();

    expect(guardToolMessage(1))->toContain('id must be an attachment uuid');
});

it('lets control-flow exceptions through', function () {
    FragileToolsAgent::$throws = new TurnCancelledException;

    guardQueue(guardCallStep('FindFile'));

    expect(fn () => guardRun())->toThrow(TurnCancelledException::class);
});

it('is stock behaviour with the guard off', function () {
    config()->set('ai-kit.chat.tool_errors.enabled', false);

    guardQueue(guardCallStep('read_attachment'));

    expect(fn () => guardRun())->toThrow(NoSuchToolException::class);
});
