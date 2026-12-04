<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Saad\AiKit\Catalog\ConfigCatalogSource;
use Saad\AiKit\Catalog\ModelRouting;
use Saad\AiKit\Gateway\ModelCircuitBreaker;
use Saad\AiKit\Gateway\ReasoningOpenRouterGateway;
use Saad\AiKit\Tests\Support\GatewayFactory;
use Saad\AiKit\Tests\Support\OpenRouterSse;

/**
 * Catodemy AI audit 2026-12 §6: the Oct 11-15 storm — 24 turns failed with
 * "Application rate limited by AI provider [openrouter]" on
 * deepseek-v4-flash-0731. Its catalog fallbacks rode the request as
 * OpenRouter's `models`, but under the primary's `provider.max_price`
 * (0.10/0.20), which prices glm-5.3-flash (0.15/0.50) and v4-pro
 * (0.58/1.74) out: the chain could never serve. A refused step now hops to
 * the fallback model itself, under that model's own routing.
 */
beforeEach(function () {
    Sleep::fake();

    config()->set('ai-kit.catalog.models', [
        'cheap/primary' => [
            'input_usd_per_million' => 0.02, 'output_usd_per_million' => 0.2,
            'fallbacks' => ['mid/fallback', 'big/fallback'],
            'provider_max_price' => ['prompt' => 0.05, 'completion' => 0.30],
        ],
        'mid/fallback' => ['input_usd_per_million' => 0.15, 'output_usd_per_million' => 0.5, 'fallbacks' => ['cheap/primary']],
        'big/fallback' => ['input_usd_per_million' => 0.5, 'output_usd_per_million' => 1.5],
    ]);

    $GLOBALS['hopBodies'] = [];
});

function hopGateway(array $config = [], ?ModelCircuitBreaker $breaker = null): ReasoningOpenRouterGateway
{
    return GatewayFactory::gateway(
        array_replace_recursive(['retry' => ['attempts' => 1]], $config),
        $breaker,
        new ModelRouting(new ConfigCatalogSource(config())),
    );
}

function hopFake(array $replies): void
{
    // Stacked fakes: an exhausted earlier one returns null and the next
    // answers, so a body is recorded only by the fake that replies.
    Http::fake(function ($request) use (&$replies) {
        $reply = array_shift($replies);

        if ($reply !== null) {
            $GLOBALS['hopBodies'][] = $request->data();
        }

        return $reply;
    });
}

function hopStream(ReasoningOpenRouterGateway $gateway): array
{
    $events = iterator_to_array($gateway->generateStreamStep(
        'inv-test', GatewayFactory::provider(), 'cheap/primary', null, [new UserMessage('hi')], [], null, null, null, new StepContext,
    ), false);

    return $events;
}

function hopAnswer(string $model): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'answer from '.$model], finishReason: 'stop', model: $model),
        OpenRouterSse::usageFrame(['prompt_tokens' => 3, 'completion_tokens' => 2]),
    ]);
}

it('hops a rate-limited streamed step to the fallback model, under its own routing, with backoff', function () {
    hopFake([
        Http::response(['error' => ['message' => 'Rate limit exceeded']], 429),
        Http::response(hopAnswer('mid/fallback')),
    ]);

    $events = hopStream(hopGateway());

    $text = implode('', array_map(fn ($e) => $e->delta, array_filter($events, fn ($e) => $e instanceof TextDelta)));

    expect($GLOBALS['hopBodies'])->toHaveCount(2)
        ->and($GLOBALS['hopBodies'][0]['model'])->toBe('cheap/primary')
        ->and($GLOBALS['hopBodies'][0]['provider']['max_price'])->toBe(['prompt' => 0.05, 'completion' => 0.30])
        ->and($GLOBALS['hopBodies'][1]['model'])->toBe('mid/fallback')
        ->and($GLOBALS['hopBodies'][1])->not->toHaveKey('provider.max_price')
        ->and($GLOBALS['hopBodies'][1]['models'])->toBe(['mid/fallback', 'cheap/primary'])
        ->and(collect($events)->first(fn ($e) => $e instanceof StreamStart)->model)->toBe('mid/fallback')
        ->and($text)->toBe('answer from mid/fallback');

    Sleep::assertSleptTimes(1);
});

it('hops the non-streamed step too, and stops after max_hops', function () {
    hopFake([
        Http::response('busy', 429),
        Http::response('busy', 503),
        Http::response(OpenRouterSse::completion('from big', model: 'big/fallback')),
    ]);

    $step = hopGateway()->generateTextStep(
        GatewayFactory::provider(), 'cheap/primary', null, [new UserMessage('hi')], [], null, null, null, new StepContext,
    );

    expect($step->text)->toBe('from big')
        ->and(array_column($GLOBALS['hopBodies'], 'model'))->toBe(['cheap/primary', 'mid/fallback', 'big/fallback']);

    hopFake([Http::response('busy', 429), Http::response('busy', 429)]);
    $GLOBALS['hopBodies'] = [];

    expect(fn () => hopGateway(['failover' => ['client_side' => ['max_hops' => 1]]])->generateTextStep(
        GatewayFactory::provider(), 'cheap/primary', null, [new UserMessage('hi')], [], null, null, null, new StepContext,
    ))->toThrow(RateLimitedException::class);

    expect($GLOBALS['hopBodies'])->toHaveCount(2);
});

it('skips a model whose breaker is open without calling it', function () {
    $breaker = new ModelCircuitBreaker(cache()->store('array'), failureThreshold: 1);
    $breaker->recordFailure('openrouter', 'cheap/primary');

    hopFake([Http::response(hopAnswer('mid/fallback'))]);

    hopStream(hopGateway(breaker: $breaker));

    expect(array_column($GLOBALS['hopBodies'], 'model'))->toBe(['mid/fallback']);

    // QA LOW: the skipped model made no request, so there is no backoff.
    Sleep::assertNeverSlept();
});

it('does not hop on insufficient credits, or with client-side failover off', function () {
    hopFake([Http::response('no credits', 402)]);

    expect(fn () => hopStream(hopGateway()))->toThrow(InsufficientCreditsException::class);

    $GLOBALS['hopBodies'] = [];
    hopFake([Http::response('busy', 429)]);

    expect(fn () => hopStream(hopGateway(['failover' => ['client_side' => ['enabled' => false]]])))->toThrow(RateLimitedException::class)
        ->and($GLOBALS['hopBodies'])->toHaveCount(1);
});
