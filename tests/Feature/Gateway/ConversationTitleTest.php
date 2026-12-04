<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Conversations\UserPromptEnvelope;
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
    $GLOBALS['titlePrompts'] = [];
    Http::fake(function ($request) {
        $body = $request->data();
        $isTitle = str_starts_with((string) ($body['messages'][0]['content'] ?? ''), ConversationTitle::INSTRUCTION_PREFIX);

        if ($isTitle) {
            $GLOBALS['titleModels'][] = $body['model'] ?? null;
            $GLOBALS['titlePrompts'][] = $body['messages'][1]['content'] ?? null;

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

function longEnvelope(): string
{
    return UserPromptEnvelope::wrap([str_repeat('Attachment inventory: lecture-notes.pdf (12 pages). ', 20)], 'help me with java classes');
}

it('titles from the user\'s words, not the envelope\'s context the vendor truncates to 500 chars', function () {
    (new RememberingPlainAgent)->forUser((object) ['id' => 7])
        ->prompt(longEnvelope(), provider: 'openrouter', model: 'turn/model');

    expect(mb_strlen(longEnvelope()))->toBeGreaterThan(500)
        ->and($GLOBALS['titlePrompts'])->toBe(['help me with java classes']);
});

it('cleans the vendor\'s fallback title (generate_title off) to the user\'s words in the kit store', function () {
    config()->set('ai.conversations.generate_title', false);
    app()->instance(ConversationStore::class, new EncryptedConversationStore);

    (new RememberingPlainAgent)->forUser((object) ['id' => 7])
        ->prompt(longEnvelope(), provider: 'openrouter', model: 'turn/model');

    expect(DB::table('agent_conversations')->value('title'))->toBe('help me with java classes')
        ->and(UserPromptEnvelope::titleText('plain words'))->toBe('plain words')
        ->and(UserPromptEnvelope::titleText(UserPromptEnvelope::HEADER."\n\nctx\n\n".UserPromptEnvelope::SENTINEL.'hello'))->toBe('hello');
});

it('re-QA privacy: another user\'s words never become a title', function () {
    $a = UserPromptEnvelope::wrap(["Attachments:\n- grades.pdf"], 'My national ID is 1234567890, please fix my grade');

    // Same worker, user A's job: the vendor's cut of A's envelope gives A's words.
    expect(UserPromptEnvelope::titleText(Str::limit($a, 50, preserveWords: true)))->toBe('My national ID is 1234567890, please fix my grade');

    // User B types only the header (bare prompt: wrap() clears the memory).
    $b = UserPromptEnvelope::HEADER;
    expect(UserPromptEnvelope::wrap([], $b))->toBe($b)
        ->and(UserPromptEnvelope::titleText($b))->toBe($b);

    // A header-prefixed text that is not an exact vendor cut never matches.
    UserPromptEnvelope::wrap(["Attachments:\n- grades.pdf"], 'My national ID is 1234567890, please fix my grade');
    expect(UserPromptEnvelope::titleText(UserPromptEnvelope::HEADER."\nAttach"))->toBe(UserPromptEnvelope::HEADER."\nAttach")
        ->and(UserPromptEnvelope::titleText(UserPromptEnvelope::HEADER))->toBe(UserPromptEnvelope::HEADER);

    // The next queue job (or Octane request) starts with no memory at all.
    app()->forgetScopedInstances();
    expect(UserPromptEnvelope::titleText(Str::limit($a, 50, preserveWords: true)))->toBe(Str::limit($a, 50, preserveWords: true));
});
