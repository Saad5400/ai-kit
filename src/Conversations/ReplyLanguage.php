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
     * 'ar' or 'en' for the language of the user's OWN words, else null.
     *
     * What is not the user's words is removed first: URLs, fenced and inline
     * code, quoted lines (`> …`) and «quoted» / "quoted" spans. Then:
     *  1. Arabic letters dominate the rest → 'ar';
     *  2. an Arabic instruction wrapped around pasted Latin text — the FIRST
     *     or LAST line (of ≥3 letters) is Arabic-dominant → 'ar'
     *     («اشرح هذا السؤال» + an English question pasted below it, the
     *     S Grade / catodemy failure: such turns were answered in English);
     *  3. Latin letters dominate → 'en';
     *  4. otherwise (mixed, a keystroke, nothing of their own) → null.
     */
    public static function detect(string $text): ?string
    {
        $text = self::ownWords($text);

        $share = self::shares($text);

        if ($share === null) {
            return null;
        }

        if ($share['ar'] >= self::DOMINANCE) {
            return 'ar';
        }

        $lines = array_values(array_filter(
            preg_split('/\R+/u', $text) ?: [],
            fn (string $line): bool => self::shares($line) !== null,
        ));

        if (count($lines) > 1) {
            foreach ([$lines[0], $lines[count($lines) - 1]] as $line) {
                if ((self::shares($line)['ar'] ?? 0) >= self::DOMINANCE) {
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
