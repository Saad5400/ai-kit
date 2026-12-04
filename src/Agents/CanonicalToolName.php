<?php

namespace Saad\AiKit\Agents;

/**
 * Give a laravel/ai tool the fleet's canonical name ({@see ToolName}):
 * `use CanonicalToolName;` on the tool class. A tool that must be called
 * something else declares its own `name()` instead.
 */
trait CanonicalToolName
{
    public function name(): string
    {
        return ToolName::canonical(static::class);
    }
}
