<?php

namespace Saad\AiKit\Gateway;

use Generator;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Gateway\OpenRouter\OpenRouterGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Laravel\Ai\Streaming\Events\ToolInputStart;
use Laravel\Ai\Tools\ToolNameResolver;
use Saad\AiKit\Agents\ToolName;
use Saad\AiKit\Catalog\ModelRouting;
use Saad\AiKit\Replies\ReplyChecks;
use Saad\AiKit\Replies\TurnSoFar;
use Saad\AiKit\Streaming\ErrorCode;
use Saad\AiKit\Streaming\Events\StepRetried;
use Saad\AiKit\Streaming\TurnCancelledException;
use Saad\AiKit\Support\TurnContext;
use Saad\AiKit\Usage\InterruptedSpend;
use Throwable;

/**
 * Canonical OpenRouter gateway, consolidating the three app forks
 * (uqucc base + s-grade's non-stream generation-id capture).
 *
 * Deltas vs stock laravel/ai 1.0, all additive and none a copy of vendor
 * logic:
 *  - client(): retry with linear backoff on transient statuses
 *  - validateTextResponse(): null-safe (OpenRouter can 200 with empty body)
 *  - buildStepBody(): injects the catalog's server-side routing (`models`
 *    chain, `provider.max_price` cap); withholds tools on the final step and
 *    injects an answer-now nudge (a tool call emitted on the final step would
 *    be silently discarded by TextGenerationLoop)
 *  - audioFormat(): tolerant of the mimes stock's exact-match list throws on
 *  - parseTextResponse(): captures generation id + exact cost (non-streamed)
 *  - processTextStream(): a step cut off by a stop or a mid-stream failure
 *    is recorded too — priced if its cost arrived, else as a PENDING
 *    generation the kit prices afterwards (InterruptedSpend)
 *  - processTextStream()/parseServerSentEvents(): stock's stream loop over a
 *    tapped body — each chunk is read for generation id, cost and upstream,
 *    DeepSeek `reasoning_content` is renamed to `reasoning`, the first token
 *    stamps TTFT, and `content` passes the markup-leak filter before stock
 *    sees it
 *  - generateTextStep()/generateStreamStep(): circuit-breaker guard before
 *    the request, success/failure recording around it, and the step guard
 *    (leak salvage/retry, wrap-up)
 *  - overloadedStatusCodes(): stock's list plus 500/529, so post-retry 5xx
 *    failures convert to FailoverableException and fail over
 *
 * The drift-guard test pins the vendor sources these hooks ride on and
 * fails when upstream changes them.
 */
class ReasoningOpenRouterGateway extends OpenRouterGateway
{
    /**
     * Upstream providers the NEXT request built must exclude — set by the
     * markup-leak retry right before it re-runs a step and consumed by the
     * first body built after it, so a long-lived gateway instance (the
     * provider caches it per worker) never carries the exclusion into an
     * unrelated request.
     *
     * @var list<string>
     */
    protected array $ignoreProvidersOnce = [];

    /**
     * @param  array<string, mixed>  $config  The ai-kit.gateway config section.
     * @param  array<string, mixed>  $chat  The ai-kit.chat config section (wrap-up + tool-step knobs).
     */
    public function __construct(
        Dispatcher $events,
        protected SpendCollector $spend,
        protected array $config = [],
        protected ?ModelCircuitBreaker $breaker = null,
        protected ?ModelRouting $routing = null,
        protected array $chat = [],
    ) {
        parent::__construct($events);
    }

    /**
     * {@inheritdoc}
     */
    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $chain = $this->failoverChain($model);
        $last = null;

        $called = false;

        foreach ($chain as $hop => $candidate) {
            if ($hop > 0) {
                $this->hopTo($candidate, $model, $hop, $last, $called);
            }

            try {
                $this->breaker?->guard($provider->name(), $candidate);
            } catch (Throwable $exception) {
                if ($this->failsOver($exception, $hop, $chain)) {
                    $last = $exception;
                    $called = false;

                    continue;
                }

                throw $exception;
            }

            $called = true;

            try {
                $response = $this->guardedTextStep(
                    $provider, $candidate, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
                );
            } catch (Throwable $exception) {
                $this->recordStepFailure($provider->name(), $candidate, $exception);

                if ($this->failsOver($exception, $hop, $chain)) {
                    $last = $exception;

                    continue;
                }

                throw $exception;
            }

            $this->breaker?->recordSuccess($provider->name(), $candidate);

            return $response;
        }

        throw $last;
    }

    /**
     * The parent is a generator function, so its body — including the POST —
     * only runs on first iteration. The breaker guard must run eagerly, and
     * outcomes are recorded from inside a delegating generator.
     *
     * {@inheritdoc}
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        $chain = $this->failoverChain($model);

        if (count($chain) === 1) {
            $this->breaker?->guard($provider->name(), $model);

            return $this->recordingStream($provider->name(), $model, $this->withResolvedToolNames($this->guardedStream(
                $invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
            ), $tools));
        }

        return $this->failingOverStream(
            $chain, $invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
        );
    }

    /**
     * The step on the first model of the chain that ACCEPTS the request.
     * The request goes out before the first event is yielded (stock posts,
     * then streams), so priming each candidate's stream is where a 429, an
     * overloaded status or an open breaker surfaces — before anything has
     * reached the consumer. Once a candidate has yielded, it owns the step:
     * a mid-stream failure is the step's, as always.
     *
     * @param  list<string>  $chain
     * @return Generator<int, StreamEvent, mixed, StepResponse|null>
     */
    protected function failingOverStream(
        array $chain,
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        $last = null;

        $called = false;

        foreach ($chain as $hop => $candidate) {
            if ($hop > 0) {
                $this->hopTo($candidate, $model, $hop, $last, $called);
            }

            $called = false;

            try {
                $this->breaker?->guard($provider->name(), $candidate);

                $called = true;

                $stream = $this->recordingStream($provider->name(), $candidate, $this->withResolvedToolNames($this->guardedStream(
                    $invocationId, $provider, $candidate, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
                ), $tools));

                $stream->current();
            } catch (Throwable $exception) {
                if ($this->failsOver($exception, $hop, $chain)) {
                    $last = $exception;

                    continue;
                }

                throw $exception;
            }

            return yield from $stream;
        }

        throw $last;
    }

    /**
     * The models one step may be served by: the requested model, then —
     * with `failover.client_side` on — its catalog `fallbacks`, up to
     * `max_hops` of them.
     *
     * WHY, when the fallbacks already ride the request as OpenRouter's
     * `models` array: the request's `provider.max_price` applies to EVERY
     * model in that array, and a cheap primary's cap prices its fallbacks
     * out (deepseek-v4-flash-0731 capped at 0.10/0.20 behind glm-5.3-flash at
     * 0.15/0.50 and v4-pro at 0.58/1.74; today's 1017 at 0.05/0.30 behind
     * 0731 at 0.13/0.23 and glm). A rate-limited primary therefore came back
     * as a 429 with nowhere to fail over to — the Oct 11-15 storm, 24 failed
     * turns. A hop re-sends the step AS the fallback model, under that
     * model's own routing (its own chain and cap).
     *
     * @return list<string>
     */
    protected function failoverChain(string $model): array
    {
        $config = $this->config['failover']['client_side'] ?? [];

        if (! ($config['enabled'] ?? true) || $this->routing === null) {
            return [$model];
        }

        $fallbacks = array_slice(
            array_values(array_diff($this->routing->fallbacksFor($model), [$model])),
            0,
            max(0, (int) ($config['max_hops'] ?? 2)),
        );

        return [$model, ...$fallbacks];
    }

    /**
     * Whether a failure moves the step to the next model: a provider-health
     * failure (rate limit, overload, connection, an open breaker) with a
     * model still left. Insufficient credits are the account's, not the
     * model's — another model would fail the same way.
     *
     * @param  list<string>  $chain
     */
    protected function failsOver(Throwable $exception, int $hop, array $chain): bool
    {
        return $hop < count($chain) - 1
            && $exception instanceof FailoverableException
            && ! $exception instanceof InsufficientCreditsException;
    }

    protected function hopTo(string $candidate, string $model, int $hop, ?Throwable $after, bool $called = true): void
    {
        $backoff = (int) ($this->config['failover']['client_side']['backoff_ms'] ?? 500);

        // Back off only after a real call failed; a hop past a breaker-open
        // model made no request, so there is nothing to wait out.
        if ($backoff > 0 && $called) {
            Sleep::for($backoff * $hop)->milliseconds();
        }

        TurnContext::flag('failover', $candidate);

        Log::warning('ai-kit: model unavailable; failing the step over to its catalog fallback', [
            'from' => $model,
            'to' => $candidate,
            'hop' => $hop,
            'error' => $after === null ? null : $after::class.': '.$after->getMessage(),
        ]);
    }

    /**
     * One non-streamed step under the step guard — the same pipeline as
     * {@see guardedStream()} without events: strip → salvage → retry →
     * wrap-up. Nothing of a leaked first attempt has reached anyone here, so
     * a retry REPLACES it instead of being appended.
     */
    protected function guardedTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $step = parent::generateTextStep(
            $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
        );

        $offeredTools = $this->offeredTools($tools, $stepContext);

        if ($this->leakedWithoutToolCalls($step)) {
            $this->flagLeak($step, $provider, $model, $stepContext);

            $salvaged = $this->salvage($step, $tools, $offeredTools);

            if ($salvaged !== null) {
                $step = $salvaged;
            } elseif ($this->shouldRetryLeak()) {
                $this->excludeLeakingProviderOnce($step);

                $step = StepGuard::mergeRetry($step, parent::generateTextStep(
                    $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
                ), keepFirstText: false);
            }
        }

        if (($nudge = $this->replyNudge($step, $messages, $tools, $offeredTools, $stepContext, $options)) !== null) {
            $this->flagReplyRetry($nudge['check'], $step, $provider, $model, $stepContext);

            try {
                $retry = parent::generateTextStep(
                    $provider, $model, $instructions, StepGuard::wrapUpMessages($messages, $step, $nudge['nudge']), $tools, $schema, $options, $timeout, $stepContext,
                );
            } catch (Throwable $e) {
                $retry = $this->keptOriginal($e);
            }

            if ($retry !== null && ! StepGuard::isBlank($retry)) {
                $step = StepGuard::mergeReplyRetry($step, $retry);
            } elseif ($retry !== null) {
                $this->keptOriginal(null);
            }
        }

        $reason = $this->wrapUpReason($step, $messages, $stepContext, $offeredTools);

        if ($reason === null) {
            return $step;
        }

        $this->flagWrapUp($reason, $provider, $model, $stepContext);

        return StepGuard::merge($step, parent::generateTextStep(
            $provider,
            $model,
            $instructions,
            StepGuard::wrapUpMessages($messages, $step, $this->wrapUpInstruction($reason)),
            [],
            $schema,
            $options,
            $timeout,
            StepGuard::wrapUpContext($stepContext),
        ));
    }

    /**
     * One streamed step under the step guard. The parent's events pass
     * through untouched; what the guard adds is yielded INTO THE SAME
     * STEP, so the SDK loop, the mapper and the persisted assistant message
     * (the SDK combines every TextDelta it saw) all take the rescue as part
     * of this step's output. In order:
     *
     *  1. A step whose text carried tool-call markup but parsed no structured
     *     tool call is a provider failure. If the stripped block holds an
     *     intact DSML invoke of an OFFERED tool, it is salvaged — the tool
     *     call is yielded and the step returns as if the provider had parsed
     *     it. Otherwise the step is re-requested once, excluding the upstream
     *     that leaked; the retry's events follow the first attempt's clean
     *     narration in the same stream.
     *  2. A step that still needs a final answer ({@see StepGuard::wrapUpReason})
     *     gets one tool-less completion appended, on the same history plus
     *     the answer-now instruction, and is merged into a single response.
     *
     * A parent that ended on an `Error` event returns null; the guard steps
     * aside (the loop and the mapper already handle that path). So does a
     * leak retry or wrap-up that ends on one: the whole step fails, never
     * the pre-retry step passed off as a success.
     *
     * @return Generator<int, StreamEvent, mixed, StepResponse|null>
     */
    protected function guardedStream(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        $step = yield from parent::generateStreamStep(
            $invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
        );

        if (! $step instanceof StepResponse) {
            return $step;
        }

        $offeredTools = $this->offeredTools($tools, $stepContext);

        if ($this->leakedWithoutToolCalls($step)) {
            $this->flagLeak($step, $provider, $model, $stepContext);

            $salvaged = $this->salvage($step, $tools, $offeredTools);

            if ($salvaged !== null) {
                foreach ($salvaged->toolCalls as $toolCall) {
                    yield (new ToolCallEvent($this->generateEventId(), $toolCall, time()))->withInvocationId($invocationId);
                }

                $step = $salvaged;
            } elseif ($this->shouldRetryLeak()) {
                $this->excludeLeakingProviderOnce($step);

                $retry = yield from $this->withinSameStep(parent::generateStreamStep(
                    $invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext,
                ));

                if (! $retry instanceof StepResponse) {
                    return $retry;
                }

                $step = StepGuard::mergeRetry($step, $retry, keepFirstText: true);
            }
        }

        // A step about to end the turn passes the reply checks
        // (ReplyChecks; shipped: a promise of action with no tool call).
        // On a nudge: ONE re-request in the same step, the nudge as a
        // transient user message. The retry is BUFFERED, not streamed: only
        // a retry that came back usable (no error, not blank) reaches the
        // wire — a paragraph break, StepRetried (the mapper starts the step
        // over and sends `replace`), then its events — and replaces the
        // step. A retry that failed (429, a stream error, a throw) or came
        // back blank is dropped and the original answer stands: a guard
        // must never cost the user an answer they already had.
        if (($nudge = $this->replyNudge($step, $messages, $tools, $offeredTools, $stepContext, $options)) !== null) {
            $this->flagReplyRetry($nudge['check'], $step, $provider, $model, $stepContext);

            [$retry, $events] = $this->bufferedReplyRetry(parent::generateStreamStep(
                $invocationId, $provider, $model, $instructions, StepGuard::wrapUpMessages($messages, $step, $nudge['nudge']), $tools, $schema, $options, $timeout, $stepContext,
            ));

            // A retry that ACTS without words (tool calls, no text) keeps the
            // streamed text as its lead-in: no StepRetried, so the wire, a
            // paused turn's stored content and the step all keep what the
            // user already read ({@see StepGuard::mergeReplyRetry()}).
            if ($retry !== null && trim($retry->text) !== '') {
                yield (new TextDelta($this->generateEventId(), $this->generateEventId(), "\n\n", time()))->withInvocationId($invocationId);
                yield (new StepRetried($this->generateEventId(), $nudge['check'], time()))->withInvocationId($invocationId);
            }

            if ($retry !== null) {

                foreach ($events as $event) {
                    yield $event;
                }

                $step = StepGuard::mergeReplyRetry($step, $retry);
            }
        }

        $reason = $this->wrapUpReason($step, $messages, $stepContext, $offeredTools);

        if ($reason === null) {
            return $step;
        }

        $this->flagWrapUp($reason, $provider, $model, $stepContext);

        // The wire text must equal the merged step text the SDK persists, so
        // the paragraph break between narration and answer is yielded too —
        // and the wrap-up's own StreamStart is swallowed, because the SDK's
        // TextDelta::combine() cuts steps at StreamStart and joins them with
        // a blank line of its own, which would double this one.
        $separator = StepGuard::separator($step);

        if ($separator !== '') {
            yield (new TextDelta($this->generateEventId(), $this->generateEventId(), $separator, time()))->withInvocationId($invocationId);
        }

        $wrapUp = yield from $this->withinSameStep(parent::generateStreamStep(
            $invocationId,
            $provider,
            $model,
            $instructions,
            StepGuard::wrapUpMessages($messages, $step, $this->wrapUpInstruction($reason)),
            [],
            $schema,
            $options,
            $timeout,
            StepGuard::wrapUpContext($stepContext),
        ));

        // A wrap-up that ended on an in-stream Error (or without a step) is
        // the step's failure: returning null makes stock throw
        // StreamErrorException on the next pull, so the turn is stored as
        // failed with the text it streamed (InterruptedTurns). Returning the
        // pre-wrap-up step instead would pass the step off as a success
        // after the wire already said `error` — the step's tools (a
        // step-exhaustion wrap-up with tools not withheld) would run, and
        // the fold, which stops following a stream past its error, would
        // leave the vendor generator suspended with nothing stored.
        return $wrapUp instanceof StepResponse ? StepGuard::merge($step, $wrapUp) : $wrapUp;
    }

    /**
     * Delegate a re-request the guard runs INSIDE the current step (a leak
     * retry, a wrap-up) minus its StreamStart. laravel/ai 1.0 treats every
     * StreamStart as a step boundary — TextDelta::combine() joins the text
     * on either side with a blank line, and the Vercel protocol closes the
     * step — so passing it through would split one step in two and make the
     * persisted text diverge from the wire and from the merged StepResponse.
     *
     * @param  Generator<int, StreamEvent, mixed, StepResponse|null>  $stream
     * @return Generator<int, StreamEvent, mixed, StepResponse|null>
     */
    protected function withinSameStep(Generator $stream): Generator
    {
        foreach ($stream as $event) {
            if (! $event instanceof StreamStart) {
                yield $event;
            }
        }

        return $stream->getReturn();
    }

    /**
     * Whether the model could have called a tool on this step: tools exist
     * and were not withheld by the final-step rule.
     *
     * @param  array<int, mixed>  $tools
     */
    protected function offeredTools(array $tools, StepContext $stepContext): bool
    {
        if ($tools === []) {
            return false;
        }

        $withhold = (bool) ($this->config['final_step']['withhold_tools'] ?? true);

        return ! ($withhold && $stepContext->isFinalStep);
    }

    protected function leakedWithoutToolCalls(StepResponse $step): bool
    {
        return $step instanceof InspectedStepResponse
            && $step->markupLeaked
            && $step->toolCalls === []
            && ($this->config['markup_leak']['enabled'] ?? true) !== false;
    }

    protected function shouldRetryLeak(): bool
    {
        return (bool) ($this->config['markup_leak']['retry'] ?? true);
    }

    /**
     * Turn an intact DSML invoke block into the step's tool calls, keeping
     * only calls that name a tool the step actually offered — a name the
     * loop cannot resolve would throw NoSuchToolException mid-turn.
     *
     * @param  array<int, mixed>  $tools
     */
    protected function salvage(StepResponse $step, array $tools, bool $offeredTools): ?StepResponse
    {
        if (! $offeredTools || ! ($this->config['markup_leak']['salvage'] ?? true) || ! $step instanceof InspectedStepResponse) {
            return null;
        }

        $calls = DsmlToolCallParser::parse($step->leakedMarkup);

        if ($calls === null) {
            return null;
        }

        $offered = [];

        foreach ($tools as $tool) {
            if ($tool instanceof Tool) {
                $offered[] = ToolNameResolver::resolve($tool);
            }
        }

        $calls = array_values(array_filter($calls, fn (ToolCall $call): bool => in_array($call->name, $offered, true)));

        if ($calls === []) {
            return null;
        }

        TurnContext::flag('markup_salvaged', true);

        $salvaged = InspectedStepResponse::from($step);
        $salvaged->toolCalls = $calls;
        $salvaged->finishReason = FinishReason::ToolCalls;

        return $salvaged->inspected(true, $step->leakedMarkup, $step->providerName);
    }

    /**
     * Arm the next request body to exclude the upstream that leaked, when
     * the response named one and the config allows it.
     */
    protected function excludeLeakingProviderOnce(StepResponse $step): void
    {
        TurnContext::flag('markup_retried', true);

        if (! ($this->config['markup_leak']['ignore_provider'] ?? true)) {
            return;
        }

        if ($step instanceof InspectedStepResponse && $step->providerName !== null) {
            $this->ignoreProvidersOnce = [$step->providerName];
        }
    }

    /**
     * @param  array<int, mixed>  $messages
     */
    protected function wrapUpReason(StepResponse $step, array $messages, StepContext $stepContext, bool $offeredTools): ?string
    {
        return StepGuard::wrapUpReason(
            $step,
            $messages,
            $stepContext,
            $offeredTools,
            $this->chat['wrap_up'] ?? [],
            leaked: $step instanceof InspectedStepResponse && $step->markupLeaked,
        );
    }

    /**
     * The turn's reply checks for a step that would end it — the first
     * nudge, with the turn's one retry claimed — or null.
     *
     * @param  array<int, mixed>  $messages
     * @param  array<int, mixed>  $tools
     * @return array{check: string, nudge: string}|null
     */
    protected function replyNudge(StepResponse $step, array $messages, array $tools, bool $offeredTools, StepContext $stepContext, ?TextGenerationOptions $options = null): ?array
    {
        if (($step instanceof InspectedStepResponse && $step->markupLeaked) || ! StepGuard::endsTurn($step)) {
            return null;
        }

        $offered = [];

        if ($offeredTools) {
            foreach ($tools as $tool) {
                if ($tool instanceof Tool) {
                    $offered[] = ToolNameResolver::resolve($tool);
                }
            }
        }

        return ReplyChecks::claimNudge($step->text, TurnSoFar::fromMessages($messages, $offered, $stepContext->isFinalStep, $options?->agent));
    }

    /**
     * Run a reply-check retry to completion without yielding: its events and
     * its step, or `[null, []]` when it errored, threw (control flow aside)
     * or came back blank — the caller then keeps the original step.
     *
     * @return array{0: ?StepResponse, 1: list<StreamEvent>}
     */
    protected function bufferedReplyRetry(Generator $stream): array
    {
        $events = [];

        try {
            foreach ($stream as $event) {
                if ($event instanceof Error) {
                    $this->keptOriginal(null, $event->message);

                    return [null, []];
                }

                if (! $event instanceof StreamStart) {
                    $events[] = $event;
                }
            }

            $retry = $stream->getReturn();
        } catch (Throwable $e) {
            $this->keptOriginal($e);

            return [null, []];
        }

        if (! $retry instanceof StepResponse || StepGuard::isBlank($retry)) {
            $this->keptOriginal(null);

            return [null, []];
        }

        return [$retry, $events];
    }

    /**
     * Log a dropped reply-check retry (rethrowing turn control flow) and
     * return null — the original step stands.
     */
    protected function keptOriginal(?Throwable $e, ?string $error = null): null
    {
        if ($e !== null) {
            foreach (ToolCallGuardLoop::PROPAGATE as $class) {
                if ($e instanceof $class) {
                    throw $e;
                }
            }
        }

        TurnContext::flag('reply_retry_dropped', $e !== null ? class_basename($e) : ($error !== null ? 'stream_error' : 'blank'));

        Log::info('ai-kit: a reply-check retry failed or came back blank; the original answer stands', [
            'exception' => $e !== null ? $e::class.': '.$e->getMessage() : null,
            'error' => $error,
        ]);

        return null;
    }

    protected function flagReplyRetry(string $check, StepResponse $step, TextProvider $provider, string $model, StepContext $stepContext): void
    {
        TurnContext::flag('reply_retried', $check);

        Log::info('ai-kit: a reply check sent the step back once', [
            'check' => $check,
            'provider' => $provider->name(),
            'model' => $model,
            'step' => $stepContext->stepNumber,
            'reply' => PromiseDetector::closingSentence($step->text),
        ]);
    }

    protected function wrapUpInstruction(string $reason): string
    {
        return WrapUpInstruction::resolve($reason, $this->chat, $this->config);
    }

    protected function flagLeak(StepResponse $step, TextProvider $provider, string $model, StepContext $stepContext): void
    {
        TurnContext::flag('markup_leak', true);

        Log::warning('ai-kit: provider tool-call markup leaked into the text channel', [
            'provider' => $provider->name(),
            'upstream' => $step instanceof InspectedStepResponse ? $step->providerName : null,
            'model' => $model,
            'step' => $stepContext->stepNumber,
            'final_step' => $stepContext->isFinalStep,
            'markup_bytes' => $step instanceof InspectedStepResponse ? strlen($step->leakedMarkup) : 0,
        ]);
    }

    protected function flagWrapUp(string $reason, TextProvider $provider, string $model, StepContext $stepContext): void
    {
        TurnContext::flag('wrap_up', $reason);

        Log::info('ai-kit: step guard appended a wrap-up completion', [
            'reason' => $reason,
            'provider' => $provider->name(),
            'model' => $model,
            'step' => $stepContext->stepNumber,
            'final_step' => $stepContext->isFinalStep,
        ]);
    }

    /**
     * Delegate a step's stream while reporting its outcome to the breaker:
     * a provider-health throw (initial connection or mid-stream) counts as a
     * failure, and so does a step that ended on an in-stream `Error` the kit
     * reads as the provider being down or rate-limited (OpenRouter's usual
     * mid-stream 502) — stock returns null for that step instead of
     * throwing. Only a step that returned a response counts as a success;
     * one that ended short on any other error moves nothing.
     *
     * Iterated rather than `yield from`, to see the Error on its way past;
     * a throw into this generator (a stop, the mapper refusing to follow a
     * stream past its error) still lands here and propagates.
     */
    /**
     * Rename a tool call the model spelled differently (`ReadAttachment`
     * for `read_attachment`, a pre-0.17 name) to the offered tool's real
     * name BEFORE its `tool` (running) frame goes out. The event carries
     * the same ToolCall object the step returns, so the loop, the result,
     * the `done` frame and the stored step all see the one spelling
     * ({@see ToolCallGuardLoop::resolveToolCalls()} does the same for the
     * non-streamed path).
     *
     * @param  array<int, mixed>  $tools
     */
    protected function withResolvedToolNames(Generator $stream, array $tools): Generator
    {
        foreach ($stream as $key => $event) {
            // laravel/ai ≥ 1.4.2 announces a call's input before the call:
            // same spelling as the call it becomes (cosmetic — the loop
            // matches the two by id).
            if ($event instanceof ToolInputStart && ($tool = ToolName::find($event->toolName, $tools)) !== null) {
                $event->toolName = ToolNameResolver::resolve($tool);
            }

            if ($event instanceof ToolCallEvent) {
                $tool = ToolName::find($event->toolCall->name, $tools);

                if ($tool !== null && ($name = ToolNameResolver::resolve($tool)) !== $event->toolCall->name) {
                    TurnContext::flag('tool_name_repaired', $event->toolCall->name.' → '.$name);

                    $event->toolCall->name = $name;
                }
            }

            yield $key => $event;
        }

        return $stream->getReturn();
    }

    protected function recordingStream(string $providerName, string $model, Generator $stream): Generator
    {
        $lastError = null;

        try {
            foreach ($stream as $event) {
                if ($event instanceof Error) {
                    $lastError = $event;
                }

                yield $event;
            }
        } catch (Throwable $exception) {
            $this->recordStepFailure($providerName, $model, $exception);

            throw $exception;
        }

        $step = $stream->getReturn();

        if ($step !== null) {
            $this->breaker?->recordSuccess($providerName, $model);
        } elseif ($lastError !== null && in_array(ErrorCode::forError($lastError), [ErrorCode::PROVIDER_UNAVAILABLE, ErrorCode::RATE_LIMITED], true)) {
            $this->breaker?->recordFailure($providerName, $model);
        }

        return $step;
    }

    /**
     * Only provider-health failures move the breaker: failoverable errors
     * (stock wraps connection failures, 429/402 and the overloaded statuses
     * into those) and any other 5xx. Client errors (bad request, auth) say
     * nothing about the model being down.
     */
    protected function recordStepFailure(string $providerName, string $model, Throwable $exception): void
    {
        if ($this->breaker === null) {
            return;
        }

        $unhealthy = $exception instanceof FailoverableException
            || ($exception instanceof RequestException && $exception->response?->status() >= 500);

        if ($unhealthy) {
            $this->breaker->recordFailure($providerName, $model);
        }
    }

    /**
     * Statuses that convert into ProviderOverloadedException — and therefore
     * fail over to the next model in a declared chain — once the client's
     * own retries are exhausted: stock 1.0's list (502/503/504/520/522/524)
     * plus the configured additions (default 500 and 529).
     *
     * @return list<int>
     */
    protected function overloadedStatusCodes(): array
    {
        return array_values(array_unique([
            ...parent::overloadedStatusCodes(),
            ...($this->config['failover']['overloaded_statuses'] ?? [500, 529]),
        ]));
    }

    /**
     * laravel/ai 1.2 retries the whole request once more inside
     * withErrorHandling() after a short (≤ 10 s) Retry-After on a 429 or an
     * overloaded status. With the kit's own client retry on, that replays
     * the ENTIRE retry cycle (3 requests become 6) before the failover the
     * chain exists for — so there is one retry policy, the kit's. With the
     * kit's retry off (`retry.attempts` ≤ 1), stock's Retry-After retry is
     * left to do its job.
     */
    protected function retryAfterSeconds(Throwable $exception): ?int
    {
        if ((int) ($this->config['retry']['attempts'] ?? 3) > 1) {
            return null;
        }

        return parent::retryAfterSeconds($exception);
    }

    /**
     * Retry transient upstream failures with linear backoff. Connection
     * exceptions are deliberately not retried: a call that already burned
     * its full timeout budget would only multiply latency.
     */
    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        $request = parent::client($provider, $timeout);

        $attempts = (int) ($this->config['retry']['attempts'] ?? 3);

        if ($attempts <= 1) {
            return $request;
        }

        $backoffMs = (int) ($this->config['retry']['backoff_ms'] ?? 500);
        $statuses = $this->config['retry']['statuses'] ?? [408, 409, 429, 500, 502, 503, 504];

        return $request->retry(
            $attempts,
            sleepMilliseconds: fn (int $attempt): int => $attempt * $backoffMs,
            when: fn (Throwable $exception): bool => $exception instanceof RequestException
                && in_array($exception->response?->status(), $statuses, true),
            throw: true,
        );
    }

    /**
     * Stock declares array, but OpenRouter occasionally returns a 2xx whose
     * body decodes to null; that must surface as an AiException, not a
     * TypeError before stock's own emptiness guard can run. An `error` body
     * goes to stock, which (≥ 1.6) classifies an in-body 429 / overload code
     * as RateLimitedException / ProviderOverloadedException — failover-able
     * — against this gateway's {@see overloadedStatusCodes()}.
     *
     * @param  array<string, mixed>|null  $data
     */
    protected function validateTextResponse(?array $data): void
    {
        if (! $data) {
            throw new AiException('OpenRouter Error: [unknown] Empty or invalid OpenRouter response.');
        }

        parent::validateTextResponse($data);
    }

    /**
     * {@inheritdoc}
     */
    protected function buildStepBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        StepContext $stepContext,
    ): array {
        $withholdTools = (bool) ($this->config['final_step']['withhold_tools'] ?? true);

        if ($withholdTools && $stepContext->isFinalStep && $tools !== []) {
            $tools = [];

            $nudge = $this->config['final_step']['message'] ?? null;

            if (is_string($nudge) && $nudge !== '') {
                $messages[] = new UserMessage($nudge);
            }
        }

        $body = parent::buildStepBody($provider, $model, $instructions, $messages, $tools, $schema, $options, $stepContext);

        if ($withholdTools && $stepContext->isFinalStep) {
            unset($body['tools'], $body['tool_choice']);
        }

        // Only upstreams that support every requested parameter may serve a
        // tool step — an upstream without the model's tool-call parser is
        // where the markup leak comes from. Tool-less steps stay unrestricted.
        if (isset($body['tools']) && ($this->config['require_parameters'] ?? false)) {
            $body['provider'] = array_merge($body['provider'] ?? [], ['require_parameters' => true]);
        }

        // Benchmark seam: drop reasoning on the steps that follow tool results.
        if (($this->chat['reasoning_on_tool_steps'] ?? true) === false && StepGuard::followsToolActivity($messages)) {
            unset($body['reasoning']);
        }

        return $this->withServerSideRouting($body, $model);
    }

    /**
     * Hand the model's declared chain and price cap to OpenRouter to enforce.
     *
     * Anything the caller put on the body wins: an agent that passed its own
     * `models` list or provider preferences has said something more specific
     * than the catalog's default, and `provider` is merged key-wise so a
     * caller's `order`/`sort` survives alongside our `max_price`.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function withServerSideRouting(array $body, string $model): array
    {
        $fields = $this->routing?->requestFields($model) ?? [];

        if (isset($fields['models']) && ! isset($body['models'])) {
            $body['models'] = $fields['models'];
        }

        if (isset($fields['provider'])) {
            $body['provider'] = array_merge($fields['provider'], $body['provider'] ?? []);
        }

        // Consumed by exactly one body: the markup-leak retry armed it for
        // the request being built right now and for nothing after it.
        $ignore = $this->ignoreProvidersOnce;
        $this->ignoreProvidersOnce = [];

        if ($ignore !== []) {
            $body['provider'] = array_merge($body['provider'] ?? [], [
                'ignore' => array_values(array_unique([...($body['provider']['ignore'] ?? []), ...$ignore])),
            ]);
        }

        return $body;
    }

    /**
     * OpenRouter's `input_audio.format` — a bare container token ("mp3",
     * "webm"), never a mime type. Stock 1.0 maps every audio attachment to
     * `input_audio` itself but matches exact mimes and throws on anything
     * else, which rejects what browsers and finfo really produce:
     * `audio/webm;codecs=opus` (MediaRecorder), `video/webm` (finfo on the
     * same recording), `audio/mpga`. Parameters are dropped, audio/* and
     * video/* subtypes map through the alias list or pass through as their
     * own token for the provider to judge, and a mime that names no
     * container falls back to mp3 — stock's own default for a missing mime.
     */
    protected function audioFormat(?string $mimeType): string
    {
        $mime = strtolower(trim(explode(';', (string) $mimeType)[0]));

        [$type, $subtype] = array_pad(explode('/', $mime, 2), 2, '');

        if (! in_array($type, ['audio', 'video'], true) || $subtype === '') {
            return 'mp3';
        }

        return [
            'mpeg' => 'mp3',
            'mpga' => 'mp3',
            'mp4' => 'm4a',
            'x-m4a' => 'm4a',
            'wave' => 'wav',
            'vnd.wave' => 'wav',
            'x-wav' => 'wav',
            'x-pn-wav' => 'wav',
            'x-flac' => 'flac',
            'x-aac' => 'aac',
            'x-aiff' => 'aiff',
            'oga' => 'ogg',
        ][$subtype] ?? $subtype;
    }

    /**
     * Capture the generation id and exact cost off non-streamed responses,
     * then delegate. Non-streamed calls are helper/pre-pass calls and are
     * recorded in the collector's non-streamed bucket.
     */
    protected function parseTextResponse(array $data, Provider $provider, bool $structured): StepResponse
    {
        if (isset($data['id']) && is_string($data['id']) && $data['id'] !== '') {
            $this->spend->recordGenerationId($data['id'], streamed: false);
        }

        $cost = $this->extractOpenRouterCost($data);

        if ($cost !== null) {
            $this->spend->recordCost($cost, streamed: false);
        }

        $step = parent::parseTextResponse($data, $provider, $structured);

        // Same leak treatment as the streamed path: markup never reaches the
        // caller's text, and what was stripped rides along for salvage.
        $filter = $this->markupLeakFilter();
        $text = $filter->push($step->text).$filter->flush();

        $inspected = InspectedStepResponse::from($step);
        $inspected->text = $text;

        return $inspected->inspected(
            $filter->leaked(),
            $filter->removed(),
            is_string($data['provider'] ?? null) ? $data['provider'] : null,
        );
    }

    /**
     * A fresh sanitizer per step: it holds text between deltas, so it can
     * never be shared across steps or turns.
     */
    protected function markupLeakFilter(): MarkupLeakFilter
    {
        return MarkupLeakFilter::fromConfig($this->config['markup_leak'] ?? []);
    }

    /**
     * Stock 1.0's stream loop, run over a tapped body ({@see tapChunk()}),
     * then the step's spend is recorded and the response re-wrapped with
     * what the tap saw.
     *
     * A step that does NOT complete — an error frame ends stock's loop with
     * null, a stop throws {@see TurnCancelledException} in at the yield, a
     * dropped connection throws out of the parse, a consumer abandons the
     * generator — is still billed by OpenRouter for what it generated, so
     * the finally records it too ({@see recordInterruptedStep()}).
     *
     * @return Generator<int, StreamEvent, mixed, StepResponse|null>
     */
    protected function processTextStream(
        string $invocationId,
        Provider $provider,
        string $model,
        $streamBody,
    ): Generator {
        $tap = new StreamTap($streamBody, $this->markupLeakFilter());

        $step = null;
        $error = null;

        try {
            // Iterated by hand (as recordingStream() already does further
            // out) to keep the step's in-stream Error in hand.
            $events = parent::processTextStream($invocationId, $provider, $model, $tap);

            foreach ($events as $key => $event) {
                if ($event instanceof Error) {
                    $error = $event;
                }

                yield $key => $event;
            }

            $step = $events->getReturn();
        } finally {
            if (! $step instanceof StepResponse) {
                $this->recordInterruptedStep($tap);
            }
        }

        if (! $step instanceof StepResponse) {
            // Stock's OpenRouter Error carries no usage; a usage frame the
            // tap saw before the cut goes on it, so laravel/ai's StepFailed
            // (≥ 1.4.3) reports the interrupted step's tokens.
            if ($error !== null && $error->usage === null && $tap->usageChunk !== null) {
                $error->usage = $this->extractUsage($tap->usageChunk);
            }

            return $step;
        }

        // One push per step; the loop's tool rounds stream again and push their own.
        if ($tap->generationId !== null) {
            $this->spend->recordGenerationId($tap->generationId, streamed: true);
        }

        if ($tap->cost !== null) {
            $this->spend->recordCost($tap->cost, streamed: true);
        }

        return InspectedStepResponse::from($step)->inspected($tap->filter->leaked(), $tap->filter->removed(), $tap->upstream);
    }

    /**
     * The spend of a step that never completed. Its generation id is already
     * PENDING (recorded on its first chunk, {@see tapChunk()}), for
     * {@see InterruptedSpend} to price once OpenRouter's generation stats
     * exist; a cost that already arrived (a usage frame ahead of the error
     * frame) prices it here instead, like any other step's. A step cut off
     * before its first chunk has no id and billed nothing.
     */
    protected function recordInterruptedStep(StreamTap $tap): void
    {
        if ($tap->generationId !== null && $tap->cost !== null) {
            $this->spend->recordGenerationId($tap->generationId, streamed: true);
            $this->spend->recordCost($tap->cost, streamed: true);
        }
    }

    /**
     * Stock SSE parsing; a tapped body additionally has every chunk passed
     * through {@see tapChunk()}, and the tail the leak filter still held
     * when the stream ended (a `<` that never became a marker) is released
     * as one final content chunk, so stock emits it ahead of its TextEnd.
     */
    protected function parseServerSentEvents($streamBody): Generator
    {
        if (! $streamBody instanceof StreamTap) {
            return yield from parent::parseServerSentEvents($streamBody);
        }

        foreach (parent::parseServerSentEvents($streamBody->body) as $data) {
            yield $this->tapChunk($streamBody, $data);
        }

        $tail = $streamBody->filter->flush();

        if ($tail !== '') {
            yield ['choices' => [['delta' => ['content' => $tail]]]];
        }
    }

    /**
     * Read one decoded chunk and rewrite its delta before stock's loop sees
     * it: generation id, upstream provider and exact cost are captured;
     * DeepSeek-style `reasoning_content` becomes `reasoning` (stock reads
     * only `reasoning` and `reasoning_details`); the first reasoning or
     * visible text token stamps time-to-first-token; and `content` runs
     * through the markup-leak filter — a marker and everything after it is
     * swallowed (kept for salvage), a tail that might begin one is held,
     * so a step that is nothing but markup never opens a text block.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function tapChunk(StreamTap $tap, array $data): array
    {
        if (is_string($data['id'] ?? null) && $data['id'] !== '') {
            // Pending from the first chunk that names it — OpenRouter bills
            // the generation from here on — until the step completes
            // (recordGenerationId() retires it). Eager, not in a finally: a
            // stop unwinds these generators by destruction, which a reference
            // cycle can defer into the next turn.
            if ($tap->generationId !== $data['id']) {
                $this->spend->recordPendingGeneration($data['id']);
            }

            $tap->generationId = $data['id'];
        }

        if (is_string($data['provider'] ?? null) && $data['provider'] !== '') {
            $tap->upstream = $data['provider'];
        }

        if (isset($data['usage'])) {
            $tap->cost = $this->extractOpenRouterCost($data) ?? $tap->cost;
            $tap->usageChunk = ['usage' => $data['usage']];
        }

        if (! is_array($data['choices'][0]['delta'] ?? null)) {
            return $data;
        }

        $delta = $data['choices'][0]['delta'];

        $reasoning = $delta['reasoning'] ?? null;

        if ((! is_string($reasoning) || $reasoning === '') && is_string($delta['reasoning_content'] ?? null)) {
            $delta['reasoning'] = $reasoning = $delta['reasoning_content'];
        }

        if ((is_string($reasoning) && $reasoning !== '') || $this->reasoningTextIn($delta['reasoning_details'] ?? []) !== '') {
            TurnContext::stampTtftOnce();
        }

        if (is_string($delta['content'] ?? null) && $delta['content'] !== '') {
            $delta['content'] = $tap->filter->push($delta['content']);

            if ($delta['content'] !== '') {
                TurnContext::stampTtftOnce();
            } elseif (! isset($delta['tool_calls'])) {
                // Content arrived even though none of it is visible yet, so
                // the reasoning block still ends here, as it always has.
                // Stock closes it on non-empty content OR a `tool_calls`
                // key; an empty list closes it without adding a call.
                $delta['tool_calls'] = [];
            }
        }

        $data['choices'][0]['delta'] = $delta;

        return $data;
    }

    /**
     * OpenRouter reports the exact charge as usage.cost when usage
     * accounting is requested. Zero/absent/non-numeric all return null —
     * the signal for callers to fall back to token-based estimation.
     */
    public function extractOpenRouterCost(array $data): ?float
    {
        $cost = $data['usage']['cost'] ?? null;

        if (! is_numeric($cost)) {
            return null;
        }

        $cost = (float) $cost;

        return $cost > 0 ? $cost : null;
    }
}
