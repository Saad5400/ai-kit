<?php

namespace Saad\AiKit\Gateway;

use Laravel\Ai\Gateway\TextGenerationLoop;
use Laravel\Ai\Providers\OpenRouterProvider;

/**
 * The stock OpenRouter provider, running its steps through the kit's
 * {@see ToolCallGuardLoop} — an unknown tool name or a throwing tool handler
 * becomes a tool error the model recovers from instead of a failed turn.
 * Registered by {@see GatewayServiceProvider} in place of the stock class;
 * everything else (the text gateway, embeddings, audio…) is stock.
 */
class GuardedOpenRouterProvider extends OpenRouterProvider
{
    /**
     * The provider's configured cheapest model, or — when the app set none —
     * the kit's chat lane (`ai-kit.chat.model`), never the vendor's
     * hard-coded `anthropic/claude-haiku-4.5`: an unconfigured app must not
     * silently bill a model nobody chose (conversation titles,
     * `#[UseCheapestModel]` agents).
     */
    public function cheapestTextModel(): string
    {
        $configured = $this->config['models']['text']['cheapest'] ?? null;

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $lane = config('ai-kit.chat.model');

        return is_string($lane) && $lane !== '' ? $lane : parent::cheapestTextModel();
    }

    public function textGenerationLoop(): TextGenerationLoop
    {
        return $this->textGenerationLoop ??= new ToolCallGuardLoop($this->textGateway());
    }
}
