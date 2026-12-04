<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Saad\AiKit\Usage\Events\TurnUsageRecorded;
use Saad\AiKit\Usage\UsageEvent;

uses(RefreshDatabase::class);

it('records a non-agent usage row without firing the turn event', function () {
    Event::fake([TurnUsageRecorded::class]);
    Context::add('ai-kit.feature', 'rag');

    $row = UsageEvent::record('App\\Rag\\Embedder', 'openrouter', 'openai/text-embedding-3-small', costUsd: 0.00002, promptTokens: 812, context: ['chunks' => 12]);

    expect($row)->not->toBeNull()
        ->and($row->fresh()->only(['agent', 'provider', 'model', 'feature', 'status', 'cost_source', 'prompt_tokens', 'context']))->toBe([
            'agent' => 'App\\Rag\\Embedder',
            'provider' => 'openrouter',
            'model' => 'openai/text-embedding-3-small',
            'feature' => 'rag',
            'status' => 'ok',
            'cost_source' => 'provider',
            'prompt_tokens' => 812,
            'context' => ['chunks' => 12],
        ])
        ->and($row->invocation_id)->toBeString();

    Event::assertNotDispatched(TurnUsageRecorded::class);
});

it('is a no-op with the usage module off', function () {
    config()->set('ai-kit.modules.usage', false);

    expect(UsageEvent::record('x', 'openrouter', 'm'))->toBeNull()
        ->and(UsageEvent::query()->count())->toBe(0);
});
