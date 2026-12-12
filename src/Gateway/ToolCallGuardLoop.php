<?php

namespace Saad\AiKit\Gateway;

use Closure;
use Generator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Exceptions\ToolExecutionException;
use Laravel\Ai\Gateway\RunContext;
use Laravel\Ai\Gateway\TextGenerationLoop;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Ai\Tools\ToolNameResolver;
use Saad\AiKit\Agents\ToolName;
use Saad\AiKit\Replies\ReplyChecks;
use Saad\AiKit\Safety\Exceptions\AiKilledException;
use Saad\AiKit\Safety\Exceptions\AiUnavailableException;
use Saad\AiKit\Safety\Exceptions\BudgetExceededException;
use Saad\AiKit\Safety\Exceptions\TooManyConcurrentTurnsException;
use Saad\AiKit\Streaming\TurnCancelledException;
use Saad\AiKit\Support\TurnContext;
use Throwable;

/**
 * laravel/ai's step loop with the two tool failures that used to kill a
 * whole turn turned into tool RESULTS the model can recover from.
 *
 *  - AN UNKNOWN TOOL. A model that calls a tool the step did not offer
 *    (`read_attachment` on a surface that has none, `invoke_tool`, a
 *    PascalCase `CorpusSearch`) made stock throw NoSuchToolException and the
 *    turn failed. It now gets a failed result — "Tool 'X' does not exist.
 *    Available tools: …" (stock's own repair wording, which stock only uses
 *    behind the per-agent `#[RepairToolCalls]` attribute) — and the loop
 *    goes on. Every such round is an ordinary step, so it counts against
 *    the step budget like any other; a model that keeps inventing names
 *    still meets the final, tool-less step.
 *  - A HANDLER THAT THROWS. A tool's own exception (a QueryException from a
 *    malformed id, a lookup that blew up) used to propagate out of the loop
 *    and fail the turn. It is now logged (warning, with the tool, the
 *    exception and the turn id) and handed to the model as a failed result
 *    telling it the call failed and not to retry it unchanged. The
 *    exception's MESSAGE reaches the model only for the classes listed in
 *    `ai-kit.chat.tool_errors.expose` (argument-shaped errors); anything
 *    else — a database error carrying SQL and bindings — is named by class
 *    only. Stock already turns a ValidationException into its messages;
 *    that path is untouched. Control-flow exceptions (a stop, the kill
 *    switch, the budget guard) always propagate.
 *
 * Both are counted on the turn's usage row: `TurnContext::flag()` with
 * `unknown_tool` / `tool_error` (the tool's name).
 *
 * Since laravel/ai 1.4 stock itself turns a throwing handler into a failed
 * result (wrapping it in ToolExecutionException) — but with the RAW message
 * and with control flow swallowed. The guard rides that seam
 * ({@see failedToolResult()}): it unwraps, re-throws control flow and masks.
 *
 * `ai-kit.chat.tool_errors.enabled` = false restores stock behaviour,
 * except that control-flow exceptions still end the turn. Installed by
 * {@see GuardedOpenRouterProvider}; the drift guard pins
 * TextGenerationLoop.php, whose protected seams this rides.
 */
class ToolCallGuardLoop extends TextGenerationLoop
{
    /**
     * Exceptions that are a turn's control flow, never a tool's failure.
     *
     * @var list<class-string<Throwable>>
     */
    public const PROPAGATE = [
        TurnCancelledException::class,
        AiKilledException::class,
        AiUnavailableException::class,
        BudgetExceededException::class,
        TooManyConcurrentTurnsException::class,
    ];

    /**
     * One agent invocation = one reply-check scope: the "one retry" a turn
     * gets is spent per invocation, never process-wide (a worker that runs
     * a hundred prompts without a TurnContext turn must not spend the retry
     * once and keep it spent). Nested invocations (an agent-as-tool) get
     * their own scope.
     *
     * {@inheritdoc}
     */
    public function generate(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages = [],
        array $tools = [],
        ?array $schema = null,
        ?TextGenerationOptions $options = null,
        ?int $timeout = null,
        ?array $approval = null,
        ?Closure $recordApprovalResults = null,
        ?RunContext $context = null,
    ): TextResponse {
        if (ConversationTitle::isTitleCall($instructions, $tools)) {
            return ConversationTitle::metered(
                $provider,
                ConversationTitle::model($model),
                fn (string $model): TextResponse => parent::generate($provider, $model, $instructions, ConversationTitle::messages($messages), $tools, $schema, $options, $timeout, $approval, $recordApprovalResults, $context),
            );
        }

        ReplyChecks::enterInvocation();
        $outer = $this->enterRun();

        try {
            return parent::generate($provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $approval, $recordApprovalResults, $context);
        } finally {
            $this->leaveRun($outer);
            ReplyChecks::leaveInvocation();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function stream(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages = [],
        array $tools = [],
        ?array $schema = null,
        ?TextGenerationOptions $options = null,
        ?int $timeout = null,
        ?array $approval = null,
        ?Closure $recordApprovalResults = null,
        ?array $validatedApproval = null,
        ?RunContext $context = null,
    ): Generator {
        ReplyChecks::enterInvocation();
        $outer = $this->enterRun();

        try {
            return yield from parent::stream($invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $approval, $recordApprovalResults, $validatedApproval, $context);
        } finally {
            $this->leaveRun($outer);
            ReplyChecks::leaveInvocation();
        }
    }

    /**
     * The loop is one instance per provider, so an agent run nested inside
     * a resumed tool (a sub-agent on the same provider) would see the outer
     * run's resume state. Each run starts clean and puts the outer state
     * back when it ends.
     *
     * @return array{0: bool, 1: ?Throwable}
     */
    private function enterRun(): array
    {
        $outer = [$this->resuming, $this->controlFlow];

        $this->resuming = false;
        $this->controlFlow = null;

        return $outer;
    }

    /**
     * @param  array{0: bool, 1: ?Throwable}  $outer
     */
    private function leaveRun(array $outer): void
    {
        [$this->resuming, $this->controlFlow] = $outer;
    }

    /** Set while laravel/ai resolves an approval resume's decisions. */
    private bool $resuming = false;

    /** A control-flow exception a resumed tool threw, re-raised after the vendor swallowed it. */
    private ?Throwable $controlFlow = null;

    /**
     * The approval-resume twin of {@see resolvedToolResult()}. Stock runs an
     * approved call in its own `catch (Throwable)`: the raw exception
     * message reached the model ("The tool call failed: SQLSTATE… select *
     * from users where email = …") and a stop / kill switch / budget throw
     * was swallowed into a tool result. With the guard on, a resumed tool's
     * failure goes through the same expose policy and `tool_error` flag as
     * any other step. Control flow is re-raised whatever the guard setting
     * — no later approved call runs after it.
     *
     * {@inheritdoc}
     */
    protected function resolveApprovalResults(array $approval, array $messages, array $tools, ?array $validatedApproval = null, ?RunContext $context = null): array
    {
        // Not behind `handler_exceptions`: control flow re-raises even with
        // the guard off (as on the step path, {@see failedToolResult()});
        // only the masking is switched off ({@see executeTool()}).
        $this->resuming = true;
        $this->controlFlow = null;

        try {
            $results = parent::resolveApprovalResults($approval, $messages, $tools, $validatedApproval, $context);
        } finally {
            $this->resuming = false;
        }

        if ($this->controlFlow !== null) {
            [$exception, $this->controlFlow] = [$this->controlFlow, null];

            throw $exception;
        }

        return $results;
    }

    /**
     * {@inheritdoc}
     */
    protected function executeTool(Tool $tool, array $arguments, ?string $toolCallId = null, ?RunContext $context = null): string
    {
        if (! $this->resuming) {
            return parent::executeTool($tool, $arguments, $toolCallId, $context);
        }

        if ($this->controlFlow !== null) {
            throw $this->controlFlow;
        }

        try {
            return parent::executeTool($tool, $arguments, $toolCallId, $context);
        } catch (Throwable $exception) {
            $exception = self::unwrap($exception);

            if ($this->propagates($exception)) {
                throw $this->controlFlow = $exception;
            }

            if (! $this->enabled('handler_exceptions')) {
                // Stock recovery: its catch turns the raw message into the result.
                throw $exception;
            }

            // Stock prefixes "The tool call failed: " to this message.
            throw new ResumedToolFailed($this->failedToolMessage(
                new ToolCall((string) $toolCallId, ToolNameResolver::resolve($tool), $arguments),
                $exception,
            ));
        }
    }

    /**
     * The exact name first, then the transition alias: the ONE offered tool
     * whose name folds to the same key ({@see ToolName::find()}) — so a
     * model calling `ReadAttachment` for `read_attachment` (or the reverse),
     * and a call paused under a tool's old name, resolve. Every lookup the
     * loop makes (execution, approvals, resume validation) goes through here.
     *
     * {@inheritdoc}
     */
    protected function findTool(string $name, array $tools): ?Tool
    {
        // Always on — not behind `tool_errors.enabled`: a call paused under
        // a tool's pre-0.17 name must resume whatever the error policy (QA M4).
        $tool = ToolName::find($name, $tools);

        if ($tool !== null && ToolNameResolver::resolve($tool) !== $name) {
            TurnContext::flag('tool_name_repaired', $name.' → '.ToolNameResolver::resolve($tool));
        }

        return $tool;
    }

    /**
     * Stock throws NoSuchToolException here for an unknown name (unless the
     * agent opted into repair); with the guard on, the call is passed
     * through unresolved and {@see resolvedToolResult()} answers it.
     *
     * {@inheritdoc}
     */
    protected function resolveToolCalls(array $toolCalls, array $tools, bool $isFinalStep): array
    {
        // A call that resolved through the fold is renamed to the tool's
        // real name, so its result, its chip and the stored step all carry
        // one spelling — the one the model will see offered next step. (A
        // streamed call was already renamed before its running frame, by
        // ReasoningOpenRouterGateway::withResolvedToolNames(); this covers
        // the non-streamed path and resumed calls.)
        foreach ($toolCalls as $toolCall) {
            $tool = $this->findTool($toolCall->name, $tools);

            if ($tool !== null) {
                $toolCall->name = ToolNameResolver::resolve($tool);
            }
        }

        if (! $this->enabled('unknown_tools')) {
            return parent::resolveToolCalls($toolCalls, $tools, $isFinalStep);
        }

        $resolved = [];
        $pending = collect();

        foreach ($toolCalls as $toolCall) {
            if ($this->findTool($toolCall->name, $tools) === null) {
                $resolved[] = [$toolCall, null];

                continue;
            }

            [$one, $paused] = parent::resolveToolCalls([$toolCall], $tools, $isFinalStep);

            array_push($resolved, ...$one);
            $pending = $pending->concat($paused);
        }

        return [$resolved, $pending->values()];
    }

    /**
     * {@inheritdoc}
     */
    protected function resolvedToolResult(ToolCall $toolCall, ?Tool $tool, bool $isFinalStep, array $tools = [], ?RunContext $context = null): ToolResult
    {
        if ($isFinalStep) {
            // The model still wanted a tool on the loop's last step: the
            // step budget ran out (the usage row's `context.outcome` says
            // so, {@see \Saad\AiKit\Usage\Events\TurnUsageRecorded::MAX_STEPS}).
            TurnContext::flag('max_steps', true);

            return parent::resolvedToolResult($toolCall, $tool, $isFinalStep, $tools, $context);
        }

        if (! $tool instanceof Tool) {
            if (! $this->enabled('unknown_tools')) {
                return parent::resolvedToolResult($toolCall, $tool, $isFinalStep, $tools, $context);
            }

            return $this->recordedToolResult($this->toolResult(
                $toolCall,
                $this->unknownToolMessage($toolCall, $tools),
                failed: true,
            ), $context);
        }

        return parent::resolvedToolResult($toolCall, $tool, $isFinalStep, $tools, $context);
    }

    /**
     * Since laravel/ai 1.4 a throwing handler no longer escapes the loop:
     * stock wraps it in ToolExecutionException and turns it into a failed
     * result here — reporting it and handing the RAW message to the model.
     * Both the step path and the agent-as-tool streaming path come through
     * this seam, so the guard sits here:
     *
     *  - control flow (a stop, the kill switch, the budget guard) is
     *    unwrapped and re-thrown — it ends the turn, never becomes a result;
     *  - anything else goes through the expose policy and the `tool_error`
     *    flag ({@see failedToolMessage()}), logged as a warning instead of
     *    reported.
     *
     * Control flow propagates even with `tool_errors.enabled` = false (stock
     * 1.2 propagated EVERY handler exception, so swallowing a stop would be
     * a regression, not "stock"); only the message masking is switched off.
     *
     * {@inheritdoc}
     */
    protected function failedToolResult(ToolCall $toolCall, ToolExecutionException $exception): ToolResult
    {
        $original = self::unwrap($exception);

        if ($this->propagates($original)) {
            throw $original;
        }

        if (! $this->enabled('handler_exceptions')) {
            return parent::failedToolResult($toolCall, $exception);
        }

        return $this->toolResult($toolCall, $this->failedToolMessage($toolCall, $original), failed: true);
    }

    /**
     * The exception a tool really threw: laravel/ai ≥ 1.4 wraps it in
     * ToolExecutionException (nested once per agent-as-tool level).
     */
    public static function unwrap(Throwable $exception): Throwable
    {
        while ($exception instanceof ToolExecutionException) {
            $exception = $exception->exception;
        }

        return $exception;
    }

    /**
     * @param  array<int, mixed>  $tools
     */
    protected function unknownToolMessage(ToolCall $toolCall, array $tools): string
    {
        TurnContext::flag('unknown_tool', $toolCall->name);

        Log::warning('ai-kit: the model called a tool that does not exist; answered with a tool error', [
            'tool' => $toolCall->name,
            'available' => $this->availableToolNames($tools),
            'turn_id' => TurnContext::turnId(),
        ]);

        return "Tool '{$toolCall->name}' does not exist. Available tools: {$this->availableToolNames($tools)}. "
            .'Call one of the available tools by its exact name, or answer without a tool.';
    }

    protected function failedToolMessage(ToolCall $toolCall, Throwable $exception): string
    {
        TurnContext::flag('tool_error', $toolCall->name);

        Log::warning('ai-kit: a tool threw; answered the model with a tool error', [
            'tool' => $toolCall->name,
            'exception' => $exception::class,
            'message' => Str::limit($exception->getMessage(), 500),
            'turn_id' => TurnContext::turnId(),
        ]);

        $detail = $this->exposes($exception)
            ? ' '.Str::limit(trim($exception->getMessage()), 300)
            : '';

        return "The tool '{$toolCall->name}' failed (".class_basename($exception).').'.$detail
            .' Do not call it again with the same arguments. Check that every identifier is an exact value an earlier tool returned, '
            .'or answer the user without this tool and say plainly what could not be done.';
    }

    protected function propagates(Throwable $exception): bool
    {
        foreach ([...self::PROPAGATE, ...(array) config('ai-kit.chat.tool_errors.propagate', [])] as $class) {
            if ($exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    protected function exposes(Throwable $exception): bool
    {
        foreach ((array) config('ai-kit.chat.tool_errors.expose', []) as $class) {
            if (is_string($class) && $exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    protected function enabled(string $part): bool
    {
        return (bool) config('ai-kit.chat.tool_errors.enabled', true)
            && (bool) config("ai-kit.chat.tool_errors.{$part}", true);
    }
}
