<?php

namespace Saad\AiKit\Replies;

use Closure;
use Illuminate\Support\Facades\Log;
use Saad\AiKit\Support\TurnContext;
use Throwable;

/**
 * The turn's reply checks — the kit's ONE retry seam for "this reply must
 * not end the turn as written" ({@see ReplyCheck}).
 *
 * WHO RUNS THEM: the gateway, on every step that would end the turn (no
 * tool calls, finished `stop`, nothing paused, not structured). The first
 * check to return a nudge wins; the step is then re-requested ONCE with the
 * nudge appended as a user message that is never persisted, and the retry
 * REPLACES the step's text. ONE retry per turn (per agent invocation — the
 * kit's step loop scopes it, {@see enterInvocation()}), shared across every
 * check — after it, no check is consulted again in that invocation.
 *
 * WHICH CHECKS: the `ai-kit.chat.reply_checks.defaults` classes (shipped:
 * {@see AnnouncedActionCheck}) — or, for an agent implementing
 * {@see ConfiguresReplyChecks}, the classes it returns (`[]` turns the
 * defaults off for that agent) — then whatever the app registered for this
 * turn with {@see register()}. Registrations are per turn: cleared by
 * {@see TurnContext::beginTurn()} and `endTurn()`, so
 * register AFTER the turn began (inside TurnRunner's stream closure; after
 * `beginTurn()` in a hand-driven fold). A check that throws is logged and
 * skipped — a guard must never fail the turn it guards.
 *
 * Off: `ai-kit.chat.reply_checks.enabled` = false.
 */
final class ReplyChecks
{
    /** @var list<ReplyCheck|Closure(string, TurnSoFar): ?string> */
    private static array $registered = [];

    private static bool $retried = false;

    /**
     * The spent-retry flag of each open agent invocation (innermost last).
     *
     * @var list<bool>
     */
    private static array $invocations = [];

    /**
     * Open an invocation scope with its own unspent retry (the kit's step
     * loop does this around every generate()/stream()).
     */
    public static function enterInvocation(): void
    {
        self::$invocations[] = false;
    }

    public static function leaveInvocation(): void
    {
        array_pop(self::$invocations);
    }

    public static function register(ReplyCheck|Closure ...$checks): void
    {
        array_push(self::$registered, ...$checks);
    }

    /**
     * Forget the turn's registrations and its spent retry.
     */
    public static function reset(): void
    {
        self::$registered = [];
        self::$retried = false;
    }

    public static function enabled(): bool
    {
        return (bool) config('ai-kit.chat.reply_checks.enabled', true);
    }

    /**
     * The first nudge for this reply, with the name of the check that gave
     * it — and the turn's one retry claimed by it — or null when every
     * check passes, the checks are off, or the turn already retried.
     *
     * @return array{check: string, nudge: string}|null
     */
    public static function claimNudge(string $reply, TurnSoFar $turn): ?array
    {
        if (! self::enabled() || self::spent()) {
            return null;
        }

        foreach (self::checks($turn) as $check) {
            try {
                $nudge = $check instanceof ReplyCheck ? $check->check($reply, $turn) : $check($reply, $turn);
            } catch (Throwable $exception) {
                Log::warning('ai-kit: a reply check threw; skipped', [
                    'check' => self::nameOf($check),
                    'exception' => $exception::class.': '.$exception->getMessage(),
                ]);

                continue;
            }

            if (is_string($nudge) && trim($nudge) !== '') {
                self::spend();

                return ['check' => self::nameOf($check), 'nudge' => $nudge];
            }
        }

        return null;
    }

    private static function spent(): bool
    {
        return self::$invocations === [] ? self::$retried : self::$invocations[array_key_last(self::$invocations)];
    }

    private static function spend(): void
    {
        if (self::$invocations === []) {
            self::$retried = true;
        } else {
            self::$invocations[array_key_last(self::$invocations)] = true;
        }
    }

    /**
     * @return list<ReplyCheck|Closure>
     */
    private static function checks(TurnSoFar $turn): array
    {
        $defaults = [];

        $classes = $turn->agent instanceof ConfiguresReplyChecks
            ? $turn->agent->replyChecks()
            : (array) config('ai-kit.chat.reply_checks.defaults', []);

        foreach ($classes as $class) {
            if (is_string($class) && class_exists($class)) {
                $defaults[] = app($class);
            }
        }

        return [...$defaults, ...self::$registered];
    }

    private static function nameOf(ReplyCheck|Closure $check): string
    {
        return $check instanceof Closure ? 'closure' : class_basename($check);
    }
}
