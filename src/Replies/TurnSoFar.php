<?php

namespace Saad\AiKit\Replies;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * What a {@see ReplyCheck} knows about the turn the reply would end: the
 * tool calls the turn has made and their results (everything after the
 * turn's user message), the tools the model could call on this step, and
 * the user's message.
 */
final readonly class TurnSoFar
{
    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  list<ToolResult>  $toolResults
     * @param  list<string>  $offeredTools
     */
    public function __construct(
        public array $toolCalls = [],
        public array $toolResults = [],
        public array $offeredTools = [],
        public bool $isFinalStep = false,
        public ?string $userMessage = null,
        public ?object $agent = null,
    ) {}

    /**
     * Read the turn off the messages a step was generated from.
     *
     * @param  array<int, mixed>  $messages
     * @param  list<string>  $offeredTools
     */
    public static function fromMessages(array $messages, array $offeredTools = [], bool $isFinalStep = false, ?object $agent = null): self
    {
        $calls = [];
        $results = [];
        $user = null;

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $message = $messages[$i];

            if ($message instanceof UserMessage) {
                $user = (string) $message->content;

                break;
            }

            if ($message instanceof ToolResultMessage) {
                array_unshift($results, ...$message->toolResults->values()->all());
            } elseif ($message instanceof AssistantMessage) {
                array_unshift($calls, ...$message->toolCalls->values()->all());
            }
        }

        return new self($calls, $results, $offeredTools, $isFinalStep, $user, $agent);
    }

    public function usedTools(): bool
    {
        return $this->toolCalls !== [] || $this->toolResults !== [];
    }
}
