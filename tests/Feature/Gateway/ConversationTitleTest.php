<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Saad\AiKit\Gateway\ConversationTitle;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\RememberingPlainAgent;
use Saad\AiKit\Usage\UsageEvent;

/**
 * laravel/ai's title call used to fold into the first turn's spend and run
 * on the vendor's anthropic/claude-haiku-4.5 when the app set no cheapest
 * model. It is now its own usage row, on the kit's lane.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', true);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);
    config()->set('ai-kit.chat.model', 'lane/chat-model');
    config()->set('ai.providers.openrouter.models.text.cheapest', null);

    $GLOBALS['titleModels'] = [];
    Http::fake(function ($request) {
        $body = $request->data();
        $isTitle = str_starts_with((string) ($body['messages'][0]['content'] ?? ''), ConversationTitle::INSTRUCTION_PREFIX);

        if ($isTitle) {
            $GLOBALS['titleModels'][] = $body['model'] ?? null;

            return Http::response(OpenRouterSse::completion('Java Classes Help', usage: ['prompt_tokens' => 30, 'completion_tokens' => 4, 'cost' => 0.0001], id: 'gen-title'));
        }

        return Http::response(OpenRouterSse::completion('Sure.', usage: ['prompt_tokens' => 100, 'completion_tokens' => 20, 'cost' => 0.002], id: 'gen-turn'));
    });
});

it('meters the title on its own row and keeps it out of the turn\'s spend', function () {
    Context::add('ai-kit.feature', 'chat');

    (new RememberingPlainAgent)->forUser((object) ['id' => 7])
        ->prompt('help me with java classes', provider: 'openrouter', model: 'turn/model');

    $title = UsageEvent::query()->where('feature', ConversationTitle::FEATURE)->sole();
    $turn = UsageEvent::query()->where('feature', 'chat')->sole();

    expect($GLOBALS['titleModels'])->toBe(['lane/chat-model'])
        ->and($title->cost_usd)->toEqualWithDelta(0.0001, 1e-9)
        ->and($title->model)->toBe('lane/chat-model')
        ->and($title->generation_ids)->toBe(['gen-title'])
        ->and($turn->cost_usd)->toEqualWithDelta(0.002, 1e-9)
        ->and($turn->generation_ids)->toBe(['gen-turn']);
});

it('uses the configured title model, then the configured cheapest model', function () {
    config()->set('ai.providers.openrouter.models.text.cheapest', 'cfg/cheapest');

    (new RememberingPlainAgent)->forUser((object) ['id' => 7])->prompt('hi there', provider: 'openrouter', model: 'turn/model');

    config()->set('ai-kit.conversations.title_model', 'cfg/title');

    (new RememberingPlainAgent)->forUser((object) ['id' => 8])->prompt('hi again', provider: 'openrouter', model: 'turn/model');

    expect($GLOBALS['titleModels'])->toBe(['cfg/cheapest', 'cfg/title']);
});
