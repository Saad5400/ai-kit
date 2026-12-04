<?php

namespace Saad\AiKit\Agents;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * The fleet's ONE tool-naming rule: a tool is called by the snake_case of
 * its class basename (`ReadAttachment` → `read_attachment`) — what every
 * app's prompts already say, and what the MCP adapter already exposes
 * ({@see AiToolAdapter}). Chat tools used to be called by the PascalCase
 * basename (laravel/ai's default and the kit's ClassifiedTool), and the
 * model, reading snake_case in its instructions, called names that did not
 * exist — most of the "unavailable tool" crashes in the 2026-12 audits.
 *
 * {@see key()} is the tolerant fold the step loop uses to still resolve a
 * name written in another case (a stored paused call from before the
 * rename, a model echoing the old prompt): `read_attachment`,
 * `ReadAttachment` and `readAttachment` share one key.
 */
final class ToolName
{
    public static function canonical(string|object $toolOrClass): string
    {
        $class = is_object($toolOrClass) ? $toolOrClass::class : $toolOrClass;

        return Str::snake(class_basename($class));
    }

    public static function key(string $name): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
    }

    /**
     * Whether ClassifiedTool and AskUser use the canonical name
     * (`ai-kit.tools.canonical_names`, default true).
     */
    public static function canonicalByDefault(): bool
    {
        return (bool) config('ai-kit.tools.canonical_names', true);
    }

    /**
     * The tool a name calls: the exact name first, then — the transition
     * alias — the ONE tool whose name folds to the same {@see key()}. Two
     * tools sharing a key is ambiguous: logged with both names and treated
     * as unknown. Searches tools nested in a ToolSearch too.
     *
     * @param  iterable<int, mixed>  $tools
     */
    public static function find(string $name, iterable $tools): ?Tool
    {
        $flat = self::flatten($tools);

        foreach ($flat as $tool) {
            if (ToolNameResolver::resolve($tool) === $name) {
                return $tool;
            }
        }

        $key = self::key($name);
        $matches = array_values(array_filter($flat, fn (Tool $tool): bool => self::key(ToolNameResolver::resolve($tool)) === $key));

        if (count($matches) > 1) {
            Log::warning('ai-kit: a tool name folds onto several tools; treating it as unknown', [
                'called' => $name,
                'colliding' => array_map(fn (Tool $tool): string => ToolNameResolver::resolve($tool), $matches),
            ]);

            return null;
        }

        return $matches[0] ?? null;
    }

    /**
     * @param  iterable<int, mixed>  $tools
     * @return list<Tool>
     */
    private static function flatten(iterable $tools): array
    {
        $flat = [];

        foreach ($tools as $tool) {
            if ($tool instanceof ToolSearch) {
                array_push($flat, ...self::flatten($tool->tools));
            } elseif ($tool instanceof Tool) {
                $flat[] = $tool;
            }
        }

        return $flat;
    }
}
