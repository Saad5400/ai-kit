<?php

namespace Saad\AiKit\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * A remembering agent with one tool, FindFile, whose handler throws
 * whatever {@see $throws} holds (nothing when null) — for the tool-error
 * guard: an unknown tool name and a throwing handler must not fail the turn.
 */
class FragileToolsAgent implements Agent, Conversational, HasTools
{
    use Promptable;
    use RemembersConversations;

    public static ?Throwable $throws = null;

    public static int $calls = 0;

    public function instructions(): string
    {
        return 'You find files.';
    }

    public function tools(): iterable
    {
        return [new class implements Tool
        {
            public function name(): string
            {
                return 'FindFile';
            }

            public function description(): Stringable|string
            {
                return 'Finds a file by id.';
            }

            public function handle(Request $request): Stringable|string
            {
                FragileToolsAgent::$calls++;

                if (FragileToolsAgent::$throws !== null) {
                    throw FragileToolsAgent::$throws;
                }

                return 'found';
            }

            public function schema(JsonSchema $schema): array
            {
                return ['id' => $schema->string()->required()];
            }
        }];
    }
}
