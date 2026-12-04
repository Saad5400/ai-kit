<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Usage\UsageEvent;

/**
 * 0.17.0: a completed turn's row says `empty` when the reply carried no
 * text, and `max_steps` when the step budget ran out — both were `ok`.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);
    config()->set('ai-kit.chat.reply_checks.enabled', false);

    $GLOBALS['statusReplies'] = [];
    Http::fake(fn () => array_shift($GLOBALS['statusReplies']) ?? throw new OutOfBoundsException('No reply queued.'));
});

function statusQueue(array ...$bodies): void
{
    foreach ($bodies as $body) {
        $GLOBALS['statusReplies'][] = Http::response($body);
    }
}

function statusToolCall(string $id = 'call_find'): array
{
    return OpenRouterSse::completion('', toolCalls: [['id' => $id, 'type' => 'function', 'function' => ['name' => 'FindFile', 'arguments' => '{"id":"a1"}']]]);
}

function statusRun(): string
{
    (new FragileToolsAgent)->forUser((object) ['id' => 7])->prompt('find a1', provider: 'openrouter', model: 'test/model');

    return UsageEvent::query()->sole()->status;
}

it('records ok for a turn that answered', function () {
    statusQueue(OpenRouterSse::completion('Here it is.'));

    expect(statusRun())->toBe('ok');
});

it('records empty for a turn whose reply has no text', function () {
    config()->set('ai-kit.chat.wrap_up.on_blank_final', false);
    statusQueue(OpenRouterSse::completion(''));

    expect(statusRun())->toBe('empty');
});

it('records max_steps when the model still calls tools on the last step', function () {
    config()->set('ai-kit.chat.wrap_up.on_exhaustion', false);
    statusQueue(statusToolCall('c1'), statusToolCall('c2'));

    expect(statusRun())->toBe('max_steps')
        ->and(UsageEvent::query()->sole()->context)->toMatchArray(['max_steps' => true]);
});

it('records max_steps when the wrap-up rescued an exhausted turn', function () {
    statusQueue(statusToolCall('c1'), statusToolCall('c2'), OpenRouterSse::completion('Summary of what I found.'));

    expect(statusRun())->toBe('max_steps');
});
