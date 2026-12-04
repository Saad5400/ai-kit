<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Approvals\Decisions;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\RememberingApprovalAgent;
use Saad\AiKit\Usage\UsageEvent;

/**
 * 0.17.0: a completed turn's row carries `context.outcome` = `empty` when
 * the reply had no text, `max_steps` when the step budget ran out. The
 * `status` stays `ok` — apps bill and filter on it (QA H2: s-grade waives
 * the charge for any status outside its whereIn list).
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

function statusRun(): ?string
{
    (new FragileToolsAgent)->forUser((object) ['id' => 7])->prompt('find a1', provider: 'openrouter', model: 'test/model');

    $row = UsageEvent::query()->sole();

    expect($row->status)->toBe('ok');

    return $row->context['outcome'] ?? null;
}

it('records no outcome for a turn that answered', function () {
    statusQueue(OpenRouterSse::completion('Here it is.'));

    expect(statusRun())->toBeNull();
});

it('records the empty outcome for a turn whose reply has no text', function () {
    config()->set('ai-kit.chat.wrap_up.on_blank_final', false);
    statusQueue(OpenRouterSse::completion(''));

    expect(statusRun())->toBe('empty');
});

it('records the max_steps outcome when the model still calls tools on the last step', function () {
    config()->set('ai-kit.chat.wrap_up.on_exhaustion', false);
    statusQueue(statusToolCall('c1'), statusToolCall('c2'));

    expect(statusRun())->toBe('max_steps')
        ->and(UsageEvent::query()->sole()->context)->toMatchArray(['max_steps' => true]);
});

it('records the max_steps outcome when the wrap-up rescued an exhausted turn', function () {
    statusQueue(statusToolCall('c1'), statusToolCall('c2'), OpenRouterSse::completion('Summary of what I found.'));

    expect(statusRun())->toBe('max_steps');
});

it('QA H2: a rejected approval records ok with no empty outcome', function () {
    statusQueue(OpenRouterSse::completion('', toolCalls: [['id' => 'call_del', 'type' => 'function', 'function' => ['name' => 'DeleteWidget', 'arguments' => '{"id":4}']]]));

    $paused = (new RememberingApprovalAgent)->forUser((object) ['id' => 7])->prompt('delete widget 4', provider: 'openrouter', model: 'test/model');

    (new RememberingApprovalAgent)->continue($paused->conversationId, (object) ['id' => 7])
        ->prompt(Decisions::from(['call_del' => false]), provider: 'openrouter', model: 'test/model');

    $rows = UsageEvent::query()->orderBy('id')->get();

    expect($rows->pluck('status')->all())->toBe(['paused', 'ok'])
        ->and($rows->last()->context['outcome'] ?? null)->toBeNull();
});
