<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Messages\UserMessage;
use Saad\AiKit\Catalog\ConfigCatalogSource;
use Saad\AiKit\Catalog\ModelRouting;
use Saad\AiKit\Tests\Support\GatewayFactory;
use Saad\AiKit\Tests\Support\OpenRouterSse;

/**
 * Over the SHIPPED catalog (config/ai-kit.php as released), not a fixture:
 * for every capped model with fallbacks, the chain request carries the
 * primary's `provider.max_price` over the WHOLE `models` list — so a
 * fallback whose catalog (list) price is above that cap is priced out of
 * OpenRouter's chain — while the kit's client-side hop sends that fallback
 * under its OWN routing, where it is sendable.
 *
 * What this proves is the payload, offline. Whether OpenRouter has a host
 * for a fallback under the primary's cap is a LIVE fact (the catalog notes
 * some cheap hosts under it); a list price above the cap means the chain
 * only works while such a host is up — the hop does not depend on one.
 */
beforeEach(function () {
    Sleep::fake();
    $GLOBALS['chainBodies'] = [];
});

/**
 * @return array<string, array{0: string, 1: string, 2: array{prompt: float, completion: float}}>
 */
function chainPricedOut(): array
{
    $models = (array) require __DIR__.'/../../../config/ai-kit.php';
    $catalog = $models['catalog']['models'];
    $pairs = [];

    foreach ($catalog as $id => $entry) {
        $cap = $entry['provider_max_price'] ?? null;

        if (! is_array($cap) || ($entry['fallbacks'] ?? []) === []) {
            continue;
        }

        foreach ($entry['fallbacks'] as $fallback) {
            $f = $catalog[$fallback] ?? null;

            if ($f !== null && ((float) $f['input_usd_per_million'] > (float) $cap['prompt'] || (float) $f['output_usd_per_million'] > (float) $cap['completion'])) {
                $pairs["{$id} → {$fallback}"] = [$id, $fallback, $cap];
            }
        }
    }

    return $pairs;
}

function chainGateway()
{
    return GatewayFactory::gateway(['retry' => ['attempts' => 1]], null, new ModelRouting(new ConfigCatalogSource(config())));
}

function chainFake(array $replies): void
{
    Http::fake(function ($request) use (&$replies) {
        $reply = array_shift($replies);

        if ($reply !== null) {
            $GLOBALS['chainBodies'][] = $request->data();
        }

        return $reply;
    });
}

it('finds the priced-out pairs the audit named in the shipped catalog', function () {
    expect(array_keys(chainPricedOut()))->toContain(
        'deepseek/deepseek-v4-flash-0731 → z-ai/glm-5.3-flash',
        'deepseek/deepseek-v4-flash-0731 → deepseek/deepseek-v4-pro-0813',
    );
});

it('sends the chain under the primary\'s cap, and the hop under the fallback\'s own routing', function (string $primary, string $fallback, array $cap) {
    $catalog = config('ai-kit.catalog.models');
    $index = array_search($fallback, $catalog[$primary]['fallbacks'], true);

    // refuse the primary and every fallback before this one, then answer
    $refusals = array_fill(0, $index + 1, Http::response(['error' => ['message' => 'Rate limit exceeded']], 429));
    chainFake([...$refusals, Http::response(OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'ok'], finishReason: 'stop', model: $fallback),
        OpenRouterSse::usageFrame(['prompt_tokens' => 3, 'completion_tokens' => 2]),
    ]))]);

    iterator_to_array(chainGateway()->generateStreamStep(
        'inv-chain', GatewayFactory::provider(), $primary, null, [new UserMessage('hi')], [], null, null, null, new StepContext,
    ), false);

    $chain = $GLOBALS['chainBodies'][0];
    $hop = end($GLOBALS['chainBodies']);
    $own = $catalog[$fallback]['provider_max_price'] ?? null;

    // the chain: every model under the primary's cap — the fallback's list price is above it
    expect($chain['model'])->toBe($primary)
        ->and($chain['models'])->toContain($fallback)
        ->and($chain['provider']['max_price'])->toBe($cap)
        // the hop: the fallback itself, never under the primary's cap
        ->and($hop['model'])->toBe($fallback)
        ->and($hop['provider']['max_price'] ?? null)->toBe($own)
        ->and($hop['provider']['max_price'] ?? null)->not->toBe($cap);
})->with(chainPricedOut());
