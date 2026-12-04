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
    public function textGenerationLoop(): TextGenerationLoop
    {
        return $this->textGenerationLoop ??= new ToolCallGuardLoop($this->textGateway());
    }
}
