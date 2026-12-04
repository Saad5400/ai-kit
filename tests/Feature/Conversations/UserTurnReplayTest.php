<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Conversations\UserPromptEnvelope;
use Saad\AiKit\Conversations\UserTurnReplay;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\WordsReplayAgent;

/**
 * Prior user turns replay as stored by default; an agent that opts in
 * replays the user's words plus the evidence its envelope marked to keep —
 * never losing a file's contents on «أكمل».
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);
    app()->instance(ConversationStore::class, new EncryptedConversationStore);
    WordsReplayAgent::$envelopes = null;

    $GLOBALS['replayRequests'] = [];
    Http::fake(function ($request) {
        $GLOBALS['replayRequests'][] = $request->data();

        return Http::response(OpenRouterSse::completion('ok'));
    });
});

function replayEnvelope(): string
{
    return UserPromptEnvelope::wrap(['Surface: the Java 1 notebook'], 'ترجم هذا الملف', keep: ["Extracted text of deck.pdf:\nSlide 1 — Classes"]);
}

function replayHistory(): array
{
    $agent = (new WordsReplayAgent)->forUser((object) ['id' => 7]);
    $agent->prompt(replayEnvelope(), provider: 'openrouter', model: 'test/model');

    (new WordsReplayAgent)->continue($agent->currentConversation(), (object) ['id' => 7])
        ->prompt('أكمل', provider: 'openrouter', model: 'test/model');

    return $GLOBALS['replayRequests'][1]['messages'];
}

it('replays whole envelopes by default — today\'s behaviour', function () {
    $messages = replayHistory();

    expect(collect($messages)->firstWhere('role', 'user')['content'])->toBe(replayEnvelope());
});

it('replays the user\'s words plus the kept evidence when the agent opts in', function () {
    WordsReplayAgent::$envelopes = false;

    $first = collect(replayHistory())->firstWhere('role', 'user')['content'];

    expect($first)->toContain('ترجم هذا الملف')
        ->toContain('Slide 1 — Classes')
        ->not->toContain('Surface: the Java 1 notebook');
});

it('follows the config default for agents on the trait', function () {
    config()->set('ai-kit.conversations.replay_user_envelopes', false);

    expect(collect(replayHistory())->firstWhere('role', 'user')['content'])->not->toContain('Surface:');
});

it('keeps an envelope that marks nothing whole, and passes plain text through', function () {
    $old = UserPromptEnvelope::wrap(["Extracted text:\nSlide 1"], 'translate');

    $out = UserTurnReplay::apply([
        new UserMessage($old, []),
        new Message('user', 'plain'),
        new Message('assistant', UserPromptEnvelope::HEADER.' not a user row'),
    ], envelopes: false);

    expect($out[0]->content)->toBe($old)
        ->and($out[1]->content)->toBe('plain')
        ->and($out[2]->content)->toBe(UserPromptEnvelope::HEADER.' not a user row');
});

it('writes the keep section, and replayText reduces it', function () {
    expect(replayEnvelope())->toBe(
        UserPromptEnvelope::HEADER."\n\nSurface: the Java 1 notebook\n\n"
        .UserPromptEnvelope::KEEP."\n\nExtracted text of deck.pdf:\nSlide 1 — Classes\n\n"
        .UserPromptEnvelope::SENTINEL.'ترجم هذا الملف',
    )
        ->and(UserPromptEnvelope::replayText(replayEnvelope()))->toBe(
            UserPromptEnvelope::HEADER."\n\nExtracted text of deck.pdf:\nSlide 1 — Classes\n\n".UserPromptEnvelope::SENTINEL.'ترجم هذا الملف',
        )
        ->and(UserPromptEnvelope::replayText(UserPromptEnvelope::wrap(['ctx'], 'hi', keep: [])))->toBe('hi')
        ->and(UserPromptEnvelope::displayText(replayEnvelope()))->toBe('ترجم هذا الملف')
        ->and(UserPromptEnvelope::wrap(['ctx'], 'hi'))->not->toContain(UserPromptEnvelope::KEEP);
});
