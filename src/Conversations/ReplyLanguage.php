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
     * code, quoted lines (`> …`), «quoted» / "quoted" / 'quoted' spans, a
     * line that follows one ending in ':' (a value the user gives), and the
     * Latin text of a pasted multiple-choice question (a line with two or
     * more `a)` / `B.` options).
     *
     * Then the sentence FRAME decides, not the script: function words and
     * the words people frame a request with, per language
     * ({@see ENGLISH_FRAME}, {@see ARABIC_FRAME}). Every other word — a
     * course name, a record name, a technical term — is neutral, so
     * "Explain chapter 3 of البرمجة 1" is English and «اشرح loop» Arabic.
     *  1. a line the user framed in Arabic next to a line framed in English
     *     (greeting / thanks lines aside) → 'ar': Arabic the user wrote
     *     wins over English they pasted («اشرح هذا السؤال» + a question);
     *  2. otherwise the language with more frame words in the whole text;
     *  3. a tie → null; no frame words at all → 'ar' when the only words
     *     are Arabic («سؤال 3:» + a pasted question), else null — Latin
     *     text with no English frame (Arabizi: "ana mesh fahem el loop di")
     *     is left to the account locale ({@see forTurn()}).
     */
    public static function detect(string $text): ?string
    {
        $text = self::withoutPastedChoices(self::withoutValues(self::ownWords($text)));

        if (self::shares($text) === null) {
            return null;
        }

        $arabicLine = false;
        $englishLine = false;
        $totals = [0, 0];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            [$arabic, $english] = self::frame($line);
            $totals = [$totals[0] + $arabic, $totals[1] + $english];

            if (! self::isPleasantry($line)) {
                $arabicLine = $arabicLine || $arabic > $english;
                $englishLine = $englishLine || $english > $arabic;
            }
        }

        if ($arabicLine && $englishLine) {
            return 'ar';
        }

        if ($totals[0] !== $totals[1]) {
            return $totals[0] > $totals[1] ? 'ar' : 'en';
        }

        if ($totals[0] > 0) {
            return null;
        }

        [$arabicWords, $latinWords] = self::words($text);

        return $arabicWords > 0 && $latinWords === 0 ? 'ar' : null;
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
     * English words that frame a sentence: function words, question words,
     * pronouns and the verbs a request opens with. Names and terms are not
     * here — they say nothing about the language the user writes in.
     */
    private const ENGLISH_FRAME = [
        'the', 'a', 'an', 'of', 'in', 'on', 'at', 'to', 'for', 'with', 'from', 'about', 'by', 'into', 'as',
        'is', 'are', 'was', 'were', 'be', 'been', 'am', 'do', 'does', 'did', 'have', 'has', 'had',
        'what', "what's", 'whats', 'how', 'why', 'when', 'where', 'which', 'who', 'whom', 'whose',
        'can', 'could', 'would', 'should', 'will', 'shall', 'may', 'might', 'must',
        'please', 'pls', 'plz', 'explain', 'open', 'list', 'show', 'tell', 'give', 'help', 'need', 'want',
        'summarize', 'summarise', 'translate', 'solve', 'fix', 'mean', 'means',
        'i', "i'm", 'im', "i've", "i'd", "i'll", 'me', 'my', 'we', 'our', 'us', 'you', 'your', "you're",
        'he', 'she', 'they', 'them', 'their', 'it', "it's", 'its',
        'this', 'that', 'these', 'those', 'here', 'there', "there's",
        'and', 'or', 'but', 'not', 'no', 'yes', 'if', 'than', 'then', 'so', 'just', 'also', 'many', 'much',
        "don't", "doesn't", "can't", "isn't", "aren't", "won't", "didn't",
        'thanks', 'thank', 'hi', 'hello', 'hey',
    ];

    /**
     * Arabic (MSA and Gulf) words that frame a sentence. A leading و / ف /
     * ب / ل is tried off too; the request verbs in {@see ARABIC_FRAME_STEMS}
     * match with their suffixes («ترجمها», «اشرحيلي»).
     */
    private const ARABIC_FRAME = [
        'في', 'من', 'على', 'عن', 'إلى', 'الى', 'مع', 'بين', 'عند', 'عندي', 'عندك', 'لي', 'لك', 'له', 'لها',
        'هذا', 'هذه', 'هذي', 'ذا', 'ذي', 'ذلك', 'تلك', 'هنا', 'هناك', 'هو', 'هي', 'هم',
        'وش', 'ايش', 'إيش', 'شو', 'ليش', 'ليه', 'لماذا', 'كيف', 'كم', 'متى', 'وين', 'أين', 'فين', 'هل', 'ما', 'ماذا', 'مين', 'معنى', 'الفرق',
        'لو', 'إذا', 'اذا', 'إن', 'ان', 'أن', 'لا', 'لم', 'لن', 'بس', 'طيب', 'يعني', 'و', 'أو', 'او', 'ثم', 'يا',
        'ابي', 'أبي', 'ابغى', 'أبغى', 'ابغي', 'أبغي', 'ممكن', 'أريد', 'اريد', 'ودي', 'شرح', 'تشرح', 'حل', 'حلي',
        'أنا', 'انا', 'انت', 'أنت', 'انتي', 'أنتي', 'احنا', 'نحن',
        'يعطيك', 'شكرا', 'شكراً', 'شكرًا', 'السلام', 'مرحبا', 'اهلا', 'أهلا', 'هلا',
    ];

    /** Arabic request verbs matched with any suffix («اشرحيلي», «ترجمها»). */
    private const ARABIC_FRAME_STEMS = ['اشرح', 'ترجم', 'لخص', 'وضح', 'فسر'];

    /**
     * Arabic and English frame words in a text.
     *
     * @return array{0: int, 1: int}
     */
    private static function frame(string $text): array
    {
        preg_match_all("/[\\p{L}\\p{M}'’]+/u", mb_strtolower($text), $matches);

        $arabic = 0;
        $english = 0;

        foreach ($matches[0] as $token) {
            $token = str_replace('’', "'", $token);

            if (in_array($token, self::ENGLISH_FRAME, true)) {
                $english++;
            } elseif (self::isArabicFrame($token)) {
                $arabic++;
            }
        }

        return [$arabic, $english];
    }

    private static function isArabicFrame(string $token): bool
    {
        $candidates = [$token];

        if (mb_strlen($token) > 2 && in_array(mb_substr($token, 0, 1), ['و', 'ف', 'ب', 'ل'], true)) {
            $candidates[] = mb_substr($token, 1);
        }

        foreach ($candidates as $candidate) {
            if (in_array($candidate, self::ARABIC_FRAME, true)) {
                return true;
            }

            foreach (self::ARABIC_FRAME_STEMS as $stem) {
                if (str_starts_with($candidate, $stem)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Drop the Latin words of a pasted multiple-choice question — a line
     * with two or more `a)` / `B.` options — keeping any Arabic the user
     * wrote on it («سؤال 3: Which of the following … a) … b) …»).
     */
    private static function withoutPastedChoices(string $text): string
    {
        return implode("\n", array_map(
            fn (string $line): string => preg_match_all('/(?<![\p{L}\p{N}])[a-dA-D][).]\s/u', $line) >= 2
                ? (string) preg_replace('/[\p{Latin}\p{N}_][\p{Latin}\p{N}_\'’.,;:()?!-]*/u', ' ', $line)
                : $line,
            preg_split('/\R/u', $text) ?: [],
        ));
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
