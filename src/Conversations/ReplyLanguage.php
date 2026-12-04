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

    /**
     * The share of letters one script needed to count as the message's
     * language (pre-0.17 rule). Kept for callers; {@see detect()} now
     * decides by words.
     */
    public const DOMINANCE = 0.55;

    /**
     * 'ar' or 'en' for the language of the user's OWN words, else null.
     *
     * What is not the user's words is removed first: URLs, fenced and inline
     * code, quoted lines (`> …`), «quoted» / "quoted" / 'quoted' spans, and a
     * line that follows one ending in ':' (a value the user gives). The rest
     * splits into pleasantry lines (a greeting or thanks on its own line)
     * and content. Then:
     *  1. no content → the pleasantries' script («شكرا» → 'ar');
     *  2. content with no Latin words → 'ar';
     *  3. content with no Arabic words → 'en', unless the only Arabic is a
     *     pleasantry and the English is NOT addressed to the assistant —
     *     «يعطيك العافية» over a pasted question is an Arabic speaker → 'ar';
     *  4. both scripts, English not addressed to the assistant (a pasted
     *     question, technical terms) → 'ar': Arabic the user wrote wins over
     *     English they pasted («اشرح هذا» + a question, «ممكن تشرح
     *     polymorphism»);
     *  5. both scripts, English addressed to the assistant (I / my / please
     *     / can you / create / rename …) → 'en' when Latin words are at
     *     least twice the Arabic ones (an Arabic name in an English ask),
     *     'ar' when Arabic words outnumber Latin ones, otherwise null — when
     *     unsure the account locale decides ({@see forTurn()}), never a
     *     confident guess.
     * Below {@see MIN_LETTERS} letters → null.
     */
    public static function detect(string $text): ?string
    {
        $text = self::withoutValues(self::ownWords($text));

        if (self::shares($text) === null) {
            return null;
        }

        $content = '';
        $pleasantries = '';

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (self::isPleasantry($line)) {
                $pleasantries .= $line."\n";
            } else {
                $content .= $line."\n";
            }
        }

        [$arabic, $latin] = self::words($content);

        if ($arabic === 0 && $latin === 0) {
            [$arabic, $latin] = self::words($pleasantries);

            return $arabic === 0 && $latin === 0 ? null : ($arabic >= $latin ? 'ar' : 'en');
        }

        if ($latin === 0) {
            return 'ar';
        }

        $addressed = self::addressesAssistant($content);

        if ($arabic === 0) {
            return ! $addressed && self::words($pleasantries)[0] > 0 ? 'ar' : 'en';
        }

        if (! $addressed) {
            return 'ar';
        }

        if ($latin >= 2 * $arabic) {
            return 'en';
        }

        return $arabic > $latin ? 'ar' : null;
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
            "~(?<![\\p{L}\\p{N}])'[^'\\n]+'(?![\\p{L}\\p{N}])~u", // 'quoted' (not an apostrophe)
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
            (int) preg_match_all('/(?:(?!\p{N})\p{Arabic}\p{M}*)+/u', $text), // words, not ١٠١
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

    /**
     * Whether English text talks TO the assistant (first person, a request,
     * an app action) rather than being a pasted question or a term.
     */
    private static function addressesAssistant(string $text): bool
    {
        return (bool) preg_match(
            "/(?<![\\p{L}'])(?:i|i'm|im|i've|i'd|i'll|me|my|we|our|please|pls|plz|thanks|thank|can you|could you|would you|will you|help|add|create|rename|delete|remove|translate|summari[sz]e|update|give me|show me|tell me|send)(?![\\p{L}'])/iu",
            $text,
        );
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
