<?php

namespace Saad\AiKit\Conversations;

/**
 * The ONE prompt envelope for user turns that carry app context — and the ONE
 * rule for showing such a stored turn back as just the user's own words.
 *
 * Apps wrap per-turn context around the user's message before handing it to
 * the agent: an attachment inventory, extraction evidence, surface hints. The
 * SDK stores whatever was streamed, so that whole envelope becomes the stored
 * user message — and every reader downstream (the chat panel rehydrating a
 * thread, an admin ledger, an export) then shows the user a wall of machine
 * context above the two lines they actually typed. Catodemy shipped exactly
 * that bug; the next app would have shipped it again, each with its own strip
 * regex. Hence one kit seam (ruling #25's companion: attachments are durable
 * history, but CONTEXT is not the user's words).
 *
 * The contract has two halves that must never drift apart, which is why they
 * live in one class:
 *
 *  - {@see wrap()} builds the envelope: a kit-owned HEADER line, the app's
 *    context blocks, then the SENTINEL and the user's message — always last,
 *    where the model expects it.
 *  - {@see displayText()} inverts it: content that starts with a recognized
 *    header is cut to what follows the LAST sentinel; anything else passes
 *    through untouched.
 *
 * The header is what makes the strip safe. The sentinel alone is ordinary
 * prose a user could legitimately type; stripping on it alone would mangle
 * their message. Only content that BEGINS with a header the envelope (or a
 * caller-named legacy wrapper) actually wrote is ever cut. Apps with envelopes
 * that predate this seam pass those headers via $legacyHeaders so their old
 * threads clean up through the same call.
 */
class UserPromptEnvelope
{
    /**
     * The first line of every kit-authored envelope. Addressed to the model
     * ("not written by the user") so it needs no other framing, and specific
     * enough that organic user text starting with it is vanishingly unlikely.
     */
    public const string HEADER = 'Context for this turn (not written by the user):';

    /** The line separating the app's context from the user's own words. */
    public const string SENTINEL = "User message:\n";

    /**
     * The line opening the blocks that stay in history when prior turns
     * replay as the user's words ({@see replayText()}): attachment
     * extractions, file contents — evidence a later «أكمل» still needs.
     */
    public const string KEEP = 'Kept for later turns:';

    /**
     * Wrap the user's message with the app's context blocks. No blocks — no
     * envelope: the bare prompt keeps its provider-cache-friendly shape, and
     * displayText() correctly leaves it untouched.
     *
     * @param  list<string>  $contextBlocks  already-rendered blocks (an
     *                                       attachment inventory, extraction text, …); empty/blank
     *                                       blocks are dropped
     * @param  list<string>|null  $keep  blocks that must stay in history even
     *                                   when prior turns replay as the user's
     *                                   words (attachment extractions); null
     *                                   (the default) writes the pre-0.17
     *                                   envelope, which replays whole
     */
    public static function wrap(array $contextBlocks, string $prompt, ?array $keep = null): string
    {
        $envelope = self::wrapped($contextBlocks, $prompt, $keep);

        if ($envelope !== $prompt) {
            self::$lastWrapped = [$envelope, $prompt];
        }

        return $envelope;
    }

    /**
     * The last envelope {@see wrap()} wrote in this process and the words
     * it wrapped — so {@see titleText()} can recover the words from a COPY
     * of the envelope that was truncated before the sentinel.
     *
     * @var array{0: string, 1: string}|null
     */
    private static ?array $lastWrapped = null;

    /**
     * The user's words for a conversation title. laravel/ai titles a
     * conversation from `Str::limit($prompt, 500)` (and falls back to
     * `Str::limit($prompt, 50|100)`), which for an envelope is mostly the
     * app's context — the sentinel and the words are often cut off. A
     * text that is not an envelope passes through; a whole envelope gives
     * its words; a truncated one gives the words of the envelope this
     * process last wrapped when it is a prefix of it. Otherwise the text
     * passes through unchanged (nothing better is known).
     */
    public static function titleText(string $text): string
    {
        if (! str_starts_with($text, self::HEADER)) {
            return $text;
        }

        if (strrpos($text, self::SENTINEL) !== false) {
            return self::displayText($text);
        }

        $prefix = str_ends_with($text, '...') ? substr($text, 0, -3) : $text;

        if (self::$lastWrapped !== null && str_starts_with(self::$lastWrapped[0], rtrim($prefix))) {
            return self::$lastWrapped[1];
        }

        return $text;
    }

    /**
     * @param  list<string>  $contextBlocks
     * @param  list<string>|null  $keep
     */
    private static function wrapped(array $contextBlocks, string $prompt, ?array $keep): string
    {
        $blocks = self::nonBlank($contextBlocks);

        if ($keep === null) {
            // The pre-0.17 shape, byte for byte: replay keeps it whole.
            return $blocks === [] ? $prompt : self::HEADER."\n\n"
                .implode("\n\n", $blocks)
                ."\n\n".self::SENTINEL.$prompt;
        }

        $kept = self::nonBlank($keep);

        if ($blocks === [] && $kept === []) {
            return $prompt;
        }

        return self::HEADER."\n\n"
            .($blocks === [] ? '' : implode("\n\n", $blocks)."\n\n")
            .self::KEEP."\n\n"
            .($kept === [] ? '' : implode("\n\n", $kept)."\n\n")
            .self::SENTINEL.$prompt;
    }

    /**
     * A stored user turn as it replays to the model when the agent replays
     * user WORDS rather than whole envelopes ({@see UserTurnReplay}): an
     * envelope that marks what to keep (written by {@see wrap()} with
     * `$keep`) replays as the header, the kept blocks and the user's
     * message — the per-turn context (inventories, surface hints) dropped,
     * the evidence (attachment extractions) kept. An envelope that marks
     * nothing (pre-0.17 wraps, legacy headers) replays WHOLE: the kit cannot
     * tell its evidence from its context, and losing a file's contents on
     * «أكمل» is worse than a long history. Plain text passes through.
     */
    public static function replayText(string $stored): string
    {
        if (! str_starts_with($stored, self::HEADER)) {
            return $stored;
        }

        $sentinel = strrpos($stored, self::SENTINEL);
        $keep = strpos($stored, "\n".self::KEEP."\n");

        if ($sentinel === false || $keep === false || $keep > $sentinel) {
            return $stored;
        }

        $start = $keep + 1 + strlen(self::KEEP);
        $kept = trim(substr($stored, $start, $sentinel - $start));
        $prompt = substr($stored, $sentinel + strlen(self::SENTINEL));

        return $kept === ''
            ? $prompt
            : self::HEADER."\n\n".$kept."\n\n".self::SENTINEL.$prompt;
    }

    /**
     * @param  list<string>  $blocks
     * @return list<string>
     */
    private static function nonBlank(array $blocks): array
    {
        return array_values(array_filter($blocks, fn (string $block): bool => trim($block) !== ''));
    }

    /**
     * The user's own words out of a stored turn — the display seam every
     * reader of user-role rows shares (pair with
     * {@see ConversationContent::reveal()}, which owns the decrypt half).
     *
     * @param  list<string>  $legacyHeaders  additional envelope openers this
     *                                       app shipped BEFORE adopting the kit envelope; content starting
     *                                       with one of them strips by the same sentinel rule
     */
    public static function displayText(string $stored, array $legacyHeaders = []): string
    {
        $recognized = false;

        foreach ([self::HEADER, ...$legacyHeaders] as $header) {
            if ($header !== '' && str_starts_with($stored, $header)) {
                $recognized = true;

                break;
            }
        }

        if (! $recognized) {
            return $stored;
        }

        // The LAST sentinel: context blocks are app-rendered text and may
        // themselves quote the sentinel (an inventory listing a file named
        // "User message:.txt" is far-fetched but free to be robust against);
        // the envelope always writes the real one last.
        $at = strrpos($stored, self::SENTINEL);

        if ($at === false) {
            // A recognized header with no sentinel is a malformed envelope —
            // pass it through rather than guess at a cut point.
            return $stored;
        }

        return substr($stored, $at + strlen(self::SENTINEL));
    }
}
