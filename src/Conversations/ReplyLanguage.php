<?php

namespace Saad\AiKit\Conversations;

/**
 * The language the user's message is written in, judged by script — and the
 * one-line context hint that tells the model to answer in it.
 *
 * Small chat models drift toward the language of the tool results (an English
 * message about an Arabic-named course comes back in Arabic, and vice versa)
 * even when the system prompt says to follow the user. A per-turn hint in the
 * user envelope ({@see UserPromptEnvelope}) fixes that deterministically while
 * leaving the system prompt byte-identical for the provider's prompt cache.
 * Mixed-script messages and one-letter keystrokes get no hint from
 * {@see detect()} — {@see forTurn()} then falls back to the account locale.
 */
final class ReplyLanguage
{
    /** Below this many letters a message says nothing about its language. */
    public const MIN_LETTERS = 3;

    /** The share of letters one script needs to count as the message's language. */
    public const DOMINANCE = 0.55;

    /**
     * Arabic words a line (or a mixed message) needs before it decides the
     * language: «اشرح هذا السؤال» does, a two-word name or «شكرا» does not.
     */
    public const EDGE_WORDS = 3;

    /**
     * 'ar' or 'en' for the language of the user's OWN words, else null.
     *
     * What is not the user's words is removed first: URLs, fenced and inline
     * code, quoted lines (`> …`) and «quoted» / "quoted" spans, and a line
     * that follows one ending in ':' (a value the user gives). Then:
     *  1. Arabic letters dominate the rest → 'ar';
     *  2. an Arabic sentence with English terms: at least {@see EDGE_WORDS}
     *     Arabic words and no fewer Arabic words than Latin ones → 'ar';
     *  3. an Arabic instruction wrapped around pasted Latin text — the FIRST
     *     or LAST line is Arabic-dominant with at least {@see EDGE_WORDS}
     *     Arabic words → 'ar' («اشرح هذا السؤال» + an English question pasted
     *     below it, the S Grade / catodemy failure). Greeting/thanks lines
     *     do not count as edges;
     *  4. Latin letters dominate → 'en';
     *  5. otherwise (mixed, a keystroke, nothing of their own) → null.
     */
    public static function detect(string $text): ?string
    {
        $text = self::withoutValues(self::ownWords($text));

        $share = self::shares($text);

        if ($share === null) {
            return null;
        }

        if ($share['ar'] >= self::DOMINANCE) {
            return 'ar';
        }

        // An Arabic sentence carrying English terms («ما الفرق بين int و
        // Integer … في Java») loses on letters but not on words.
        [$arabicWords, $latinWords] = self::words($text);

        if ($arabicWords >= self::EDGE_WORDS && $arabicWords >= $latinWords) {
            return 'ar';
        }

        $lines = array_values(array_filter(
            preg_split('/\R+/u', $text) ?: [],
            fn (string $line): bool => ! self::isPleasantry($line) && self::shares($line) !== null,
        ));

        if (count($lines) > 1) {
            foreach ([$lines[0], $lines[count($lines) - 1]] as $line) {
                if ((self::shares($line)['ar'] ?? 0) >= self::DOMINANCE && self::words($line)[0] >= self::EDGE_WORDS) {
                    return 'ar';
                }
            }
        }

        return $share['en'] >= self::DOMINANCE ? 'en' : null;
    }

    /**
     * The language to answer a turn in: the user's own words decide
     * ({@see detect()}; a kit envelope is reduced to the words first, so
     * attachment inventories and extractions never vote); when they cannot
     * — an attachment-only turn, a mixed or one-letter message — the
     * account's locale (`ar`, `ar_SA`, `en-US` …) does. Null when neither
     * says anything.
     *
     * @param  list<string>  $legacyHeaders  the app's pre-kit envelope headers ({@see UserPromptEnvelope::displayText()})
     */
    public static function forTurn(string $prompt, ?string $accountLocale = null, array $legacyHeaders = []): ?string
    {
        $detected = self::detect(UserPromptEnvelope::displayText($prompt, $legacyHeaders));

        if ($detected !== null) {
            return $detected;
        }

        $locale = strtolower(substr(trim((string) $accountLocale), 0, 2));

        return in_array($locale, ['ar', 'en'], true) ? $locale : null;
    }

    /**
     * The user's words with what they pasted or quoted removed.
     */
    public static function ownWords(string $text): string
    {
        $patterns = [
            '~```.*?(```|$)~su',          // fenced code (an unclosed fence runs to the end)
            '~`[^`\n]*`~u',               // inline code
            '~https?://\S+~u',            // URLs
            '~^\h*>.*$~mu',               // quoted lines
            '~«[^»]*»|“[^”]*”|"[^"\n]*"~u', // quoted spans
        ];

        foreach ($patterns as $pattern) {
            $text = (string) preg_replace($pattern, ' ', $text);
        }

        return $text;
    }

    /**
     * @return array{0: int, 1: int} Arabic words, Latin words
     */
    private static function words(string $text): array
    {
        return [
            (int) preg_match_all('/\p{Arabic}+/u', $text),
            (int) preg_match_all('/\p{Latin}+/u', $text),
        ];
    }

    /**
     * Drop each line that follows one ending in ':' — the value the user
     * gives (`Rename the course to:` + an Arabic name), not their ask —
     * unless nothing would be left.
     */
    private static function withoutValues(string $text): string
    {
        $kept = [];
        $previous = '';

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (! str_ends_with(rtrim($previous), ':')) {
                $kept[] = $line;
            }

            if (trim($line) !== '') {
                $previous = $line;
            }
        }

        $rest = implode("\n", $kept);

        return self::shares($rest) === null ? $text : $rest;
    }

    /** A greeting or thanks on a line of its own says nothing about the ask. */
    private static function isPleasantry(string $line): bool
    {
        return (bool) preg_match(
            '/^\W*(?:(?:ال)?سلام(?:\s+عليكم)?(?:\s+ورحمة\s+الله(?:\s+وبركاته)?)?|مرحب[اًا]?|(?:أ|ا)هلا|هلا|صباح\s+الخير|مساء\s+الخير|شكر[اًا]?(?:\s+لك(?:م)?)?|(?:الله\s+)?يعطيك\s+العافية|جزاك(?:م)?\s+الله\s+خير[اًا]?|hi|hello|hey|thanks?(?:\s+you)?|thx)\W*$/iu',
            trim($line),
        );
    }

    /**
     * @return array{ar: float, en: float}|null null below {@see MIN_LETTERS}
     */
    private static function shares(string $text): ?array
    {
        $arabic = (int) preg_match_all('/\p{Arabic}/u', $text);
        $latin = (int) preg_match_all('/\p{Latin}/u', $text);
        $total = $arabic + $latin;

        return $total < self::MIN_LETTERS ? null : ['ar' => $arabic / $total, 'en' => $latin / $total];
    }

    /**
     * The context line to put in the envelope, or null when no hint applies.
     */
    public static function hint(string $text): ?string
    {
        return self::hintFor(self::detect($text));
    }

    /**
     * The hint line for a language {@see forTurn()} decided, or null.
     */
    public static function hintFor(?string $language): ?string
    {
        return match ($language) {
            'ar' => 'The user wrote in Arabic — reply in Arabic (names, codes and identifiers may stay in Latin script).',
            'en' => 'The user wrote in English — reply in English (Arabic record names may be quoted as they are).',
            default => null,
        };
    }
}
