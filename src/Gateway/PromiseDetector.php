<?php

namespace Saad\AiKit\Gateway;

/**
 * "I'll translate it now" — with nothing called. Recognises a reply whose
 * CLOSING sentence announces an action the assistant is about to take
 * (Arabic and English), so the gateway can give a model that promised and
 * stopped one more chance to act ({@see ReasoningOpenRouterGateway}).
 *
 * Real cases (catodemy AI audit 2026-12, §2.5 — a paying student got
 * «سأبدأ الترجمة الآن» three times and nothing ran):
 *   «سأترجم الملف إلى العربية الآن.» · «تمام، سأبدأ الترجمة الآن.» ·
 *   «سأبدأ الترجمة الآن — الترجمة ستأتي عربية فوق الإنجليزي.» ·
 *   «فهمت — … سأبدأ ترجمة الملف.» · "Let me look for that in the course material."
 *
 * Deliberately narrow — a false positive costs one extra cheap request and
 * a re-worded answer, a false negative is today's behaviour:
 *  - only the LAST sentence counts: "Let me check… <the full answer>" is
 *    narration followed by an answer, not a promise;
 *  - a question, a condition or a request to the user disqualifies it —
 *    «أرسل الملف وسأترجمه لك», «بمجرد وصول الملف سأبدأ», "Once you pick,
 *    I'll confirm the price", "Let me know…" all WAIT on the user;
 *  - "I'll be happy to…" / «سأكون سعيدًا» are offers, not actions.
 */
final class PromiseDetector
{
    /** First-person "about to act" openers, Arabic. */
    private const ARABIC = [
        // سأبدأ / سأترجم / سأقوم / سألخص … — not سأل(ت|ني…) "asked", not
        // سأكون/سأبقى/سأظل "will be"
        '(?<!\p{Arabic})(?:و|ف)?سأ(?!ل(?:ت|تني|تك|تم|ني|ك|وا|ه)?(?!\p{Arabic})|كون|بقى|ظل)\p{Arabic}{2,}',
        // سوف أ…
        'سوف\s+أ\p{Arabic}+',
        // راح/رح/حـ أسوي (Gulf / Levantine future)
        '(?<!\p{Arabic})(?:راح|رح|حا)\s+(?:أ|ا)\p{Arabic}+',
        // دعني / دعيني / دعوني / خليني / خلني / اسمح لي + verb
        '(?<!\p{Arabic})(?:دعني|دعيني|دعوني|خليني|خلني|خلّيني|اسمحي?\s+لي)\s+\p{Arabic}+',
        // جاري / جارٍ الترجمة, سيتم … الآن
        '(?<!\p{Arabic})(?:جاري|جارٍ|جار)\s+\p{Arabic}+',
        '(?<!\p{Arabic})سيتم\s+\p{Arabic}+',
        // أترجمه لك الآن / الحين / فورًا / حالًا
        '(?<!\p{Arabic})أ\p{Arabic}{2,}(?:\s+\p{Arabic}+){0,3}\s+(?:الآن|الان|الحين|فور(?:ًا|ا|اً)|حال(?:ًا|ا|اً)|دحين|هلأ)',
    ];

    /** First-person "about to act" openers, English. */
    private const ENGLISH = [
        "\\b(?:i'?ll|i\\s+will|i\\s+am\\s+going\\s+to|i'?m\\s+going\\s+to|i'?m\\s+about\\s+to|i\\s+shall)\\s+(?:now\\s+|go\\s+ahead\\s+and\\s+|first\\s+)?(?!be\\b|need\\b|wait\\b|have\\b|let\\b)[a-z]+",
        '\\blet\\s+me\\s+(?!know\\b)[a-z]+',
        '\\b(?:allow|give)\\s+me\\s+(?:a\\s+)?(?:moment|second|minute|sec)\\b',
        '\\b(?:one|just\\s+a)\\s+(?:moment|second|sec|minute)\\b',
        '\\b(?:starting|working\\s+on\\s+it|on\\s+it|translating|generating|creating)\\b.*\\bnow\\b',
    ];

    /** Words that make the closing sentence wait on the user. */
    private const DEFERRALS = [
        // Arabic: if / when / once / after / as soon as; send / attach / tell me
        '(?<!\p{Arabic})(?:إذا|اذا|إن|لو|عندما|عند|بمجرد|متى|بعد|بعدها|عندها|أرسل|ارسل|أرسلي|ارسلي|أرفق|ارفق|أرفقي|ارفقي|ابعث|ابعثي|قل|قولي|أخبرني|اخبرني|حدد|حددي)(?!\p{Arabic})',
        '\b(?:if|once|when|whenever|after|as\s+soon\s+as|unless|send|attach|upload|tell\s+me|let\s+me\s+know|confirm|which|would\s+you|do\s+you|should\s+i|shall\s+i)\b',
    ];

    /**
     * Whether `$text` closes on a promise of imminent action.
     */
    public static function announces(string $text, int $maxChars = 600): bool
    {
        $text = trim($text);

        if ($text === '' || ($maxChars > 0 && mb_strlen($text) > $maxChars)) {
            return false;
        }

        $sentence = self::closingSentence($text);

        if ($sentence === '' || preg_match('/[?؟]/u', $sentence) === 1) {
            return false;
        }

        $lower = mb_strtolower($sentence);

        foreach (self::DEFERRALS as $pattern) {
            if (preg_match('/'.$pattern.'/iu', $lower) === 1) {
                return false;
            }
        }

        foreach ([...self::ARABIC, ...self::ENGLISH] as $pattern) {
            if (preg_match('/'.$pattern.'/iu', $lower) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The last sentence (or line) of the text, markdown emphasis and
     * trailing emoji stripped. An em dash does not end a sentence: «سأبدأ
     * الترجمة الآن — الترجمة ستأتي…» is ONE closing sentence.
     */
    public static function closingSentence(string $text): string
    {
        $text = preg_replace('/[*_`>#]+/u', '', $text) ?? $text;

        $parts = preg_split('/(?<=[.!。؛])\s+|\n+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        for ($i = count($parts) - 1; $i >= 0; $i--) {
            // Keep the sentence's own question mark (it disqualifies it);
            // drop closing punctuation, emoji and symbols.
            $sentence = trim(preg_replace('/[^\p{L}\p{N}\p{M}?؟\'’\s,،—–-]+$/u', '', trim($parts[$i])) ?? '');

            if (preg_match('/[\p{L}\p{N}]/u', $sentence) === 1) {
                return $sentence;
            }
        }

        return '';
    }
}
