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
        // سأكون/سأبقى/سأظل "will be", not سأنتظر / سأترك / سأساعدك "I'll wait / leave / help" (offers)
        '(?<![\p{L}\p{M}])(?:و|ف)?سأ(?!ل(?:ت|تني|تك|تم|ني|ك|وا|ه)?(?![\p{L}\p{M}])|كون|بقى|ظل|نتظر|ترك|ساعد(?![\p{L}\p{M}]*\s+(?:الآن|الان|حال)))\p{Arabic}{2,}',
        // سوف أ…
        'سوف\s+أ\p{Arabic}+',
        // راح/رح/حـ أسوي (Gulf / Levantine future)
        '(?<![\p{L}\p{M}])(?:راح|رح|حا)\s+(?:أ|ا)\p{Arabic}+',
        // دعني / دعيني / دعوني / خليني / خلني / اسمح لي + verb
        '(?<![\p{L}\p{M}])(?:دعني|دعيني|دعوني|خليني|خلني|خلّيني|اسمحي?\s+لي)\s+\p{Arabic}+',
        // جاري / جارٍ + an action noun (not «جاري العمل على تحسين الموقع»)
        '(?<![\p{L}\p{M}])(?:جاري|جارٍ|جار)\s+(?:ال)?(?:ترجمة|تنفيذ|بحث|إنشاء|انشاء|تحضير|معالجة|رفع|إرسال|ارسال|تحويل|تجهيز|تحميل|تلخيص|توليد)',
        // سيتم … only with an immediacy word («سيتم إضافة الدرس الأسبوع القادم» is a schedule)
        '(?<![\p{L}\p{M}])سيتم\s+\p{Arabic}+.*(?:الآن|الان|حال(?:ًا|ا|اً)|فور(?:ًا|ا|اً)|خلال\s+لحظات|بعد\s+قليل)',
        // أترجمه لك الآن / الحين / فورًا / حالًا — action verbs only («أنت الآن…», «أنا الآن متاح» are not)
        '(?<![\p{L}\p{M}])(?:و|ف)?أ(?:بدأ|ترجم|نشئ|جهز|جهّز|حضر|حضّر|فتح|بحث|شغل|شغّل|طلق|عد|عدّ|سوي|حول|حوّل|رفع|نفذ|نفّذ|لخص|لخّص|راجع|تحقق|جرب|جرّب|شيك|طلع|ولد|ولّد|رسل|كمل|كمّل)\p{Arabic}*(?:\s+\p{Arabic}+){0,3}\s+(?:الآن|الان|الحين|فور(?:ًا|ا|اً)|حال(?:ًا|ا|اً)|دحين|هلأ)',
    ];

    /** First-person "about to act" openers, English. */
    private const ENGLISH = [
        "\\b(?:i'?ll|i\\s+will|i\\s+am\\s+going\\s+to|i'?m\\s+going\\s+to|i'?m\\s+about\\s+to|i\\s+shall)\\s+(?:now\\s+|go\\s+ahead\\s+and\\s+|first\\s+)?(?!be\\b|need\\b|wait\\b|have\\b|let\\b|leave\\b|note\\b|assume\\b|admit\\b|say\\b|mention\\b|remind\\b|keep\\b)[a-z]+",
        '\\blet\\s+me\\s+(?!know\\b)[a-z]+',
        '\\b(?:allow|give)\\s+me\\s+(?:a\\s+)?(?:moment|second|minute|sec)\\b',
        '\\b(?:one|just\\s+a)\\s+(?:moment|second|sec|minute)\\b(?!\\s+of\\b)',
        "\\b(?:i'?m|i\\s+am|we'?re|we\\s+are)\\s+(?:now\\s+)?(?:starting|working\\s+on\\s+it|on\\s+it|translating|generating|creating)\\b",
    ];

    /**
     * Words that make the closing sentence NOT a promise the assistant owes,
     * anywhere in it: it waits on the user (a condition, a request, an
     * invitation to ask), or it hands off to a person (the teacher will
     * reply — no tool does that). Whole tokens only.
     */
    private const WAITS = [
        // Arabic: if / when / once / after / as soon as; send / attach / tell me;
        // invitations: write / go ahead / mention / ask / upload
        '(?<![\p{L}\p{M}])(?:و|ف)?(?:إذا|اذا|إن|لو|عندما|عند|بمجرد|متى|بعد|بعدها|عندها|أرسل|ارسل|أرسلي|ارسلي|أرفق|ارفق|أرفقي|ارفقي|ابعث|ابعثي|قل|قولي|أخبرني|اخبرني|حدد|حددي|اكتب|اكتبي|أكتب|أكتبي|تفضل|تفضلي|تفضّل|تفضّلي|اذكر|اذكري|اسأل|اسألي|ارفع|ارفعي)(?![\p{L}\p{M}])',
        '\b(?:if|once|when|whenever|after|as\s+soon\s+as|unless|send|attach|upload|tell\s+me|let\s+me\s+know|confirm|would\s+you|do\s+you|should\s+i|shall\s+i|ask\s+me|feel\s+free|go\s+ahead\s+and\s+(?:ask|type|send))\b',
        // a scheduled or conditional future: when you send / once you / in
        // the next lecture («لما ترسل», «لين توصل», «المحاضرة القادمة»)
        '(?<![\p{L}\p{M}])(?:و|ف)?(?:لما|لمّا|لين|لاحق(?:ًا|ا|اً)|بكرة|بكره|غد(?:ًا|ا|اً)|القادم|القادمة|الجاي|الجاية)(?![\p{L}\p{M}])',
        '\b(?:later|tomorrow|next\s+(?:lecture|class|lesson|session|week|time|chapter))\b',
        // a person, not a tool, does it — any staff member in the sentence is
        // a hand-off («سأخبر المدرس الآن», "I'll ask the instructor"); "the
        // admin account" is a record, not a person
        '(?<![\p{L}\p{M}])(?:ال|لل|ل|بال|وال|فال)?(?:مدرس|مدرّس|مدرسة|أستاذ|استاذ|أستاذة|استاذة|معلم|معلّم|معلمة|دكتور|دكتورة|إدارة|ادارة|دعم)(?:\(ة\))?(?![\p{L}\p{M}])',
        '\b(?:teacher|teachers|instructor|tutor|professor|lecturer|support(?:\s+team)?)\b',
    ];

    /**
     * A refusal — only in the clause that carries the promise: «لن أحذف»,
     * "I can't", but NOT "Don't worry, I'll translate it now.".
     */
    private const NEGATIONS = [
        '(?<![\p{L}\p{M}])لن\s+(?:أ|ا)\p{Arabic}+',
        '(?<![\p{L}\p{M}])(?:لا\s+(?:أستطيع|استطيع|يمكن|يمكنني|أقدر|اقدر)|ما\s+(?:أقدر|اقدر|أستطيع)|ما\s+راح|مب\s+قادر)',
        "\\b(?:can'?t|cannot|can\\s+not|won'?t|will\\s+not|unable|not\\s+able|don'?t|do\\s+not)\\b",
    ];

    /**
     * Neutral tails that look like conditions or time words but are not:
     * «إن شاء الله», «بإذن الله», «بعد قليل» (shortly), "God willing",
     * "if you don't mind".
     */
    private const NEUTRAL = '/(?<![\p{L}\p{M}])(?:إن\s*شاء\s+الله|ان\s*شاء\s+الله|بإذن\s+الله|باذن\s+الله|بعد\s+(?:قليل|لحظات|شوي)|خلال\s+لحظات)(?![\p{L}\p{M}])|\b(?:in\s*sha\s*allah|inshallah|god\s+willing|if\s+you\s+don\x27?t\s+mind|if\s+that\x27?s\s+(?:ok|okay|alright))\b/iu';

    /**
     * Whether `$text` closes on a promise of imminent action.
     */
    public static function announces(string $text, int $maxChars = 600): bool
    {
        $text = trim($text);

        if ($text === '' || ($maxChars > 0 && mb_strlen($text) > $maxChars)) {
            return false;
        }

        $sentences = self::sentences($text);
        $sentence = array_pop($sentences) ?? '';

        if ($sentence === '' || preg_match('/[?؟]/u', $sentence) === 1) {
            return false;
        }

        // A question just before it: the promise answers the user's
        // unanswered choice («في أي فرع أنت؟ سأرسل لك رابط مسارك.») — the
        // model is waiting on the reply, not owing an action.
        if ($sentences !== [] && preg_match('/[?؟]\s*$/u', end($sentences)) === 1) {
            return false;
        }

        $lower = mb_strtolower($sentence);
        $neutral = preg_replace(self::NEUTRAL, ' ', $lower) ?? $lower;

        foreach (self::WAITS as $pattern) {
            if (preg_match('/'.$pattern.'/iu', $neutral) === 1) {
                return false;
            }
        }

        // The promise must sit in a clause that does not refuse it.
        foreach (preg_split('/\s*[,،]\s*|\s+[—–]\s+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $clause) {
            if (self::promises($clause) && ! self::refuses($clause)) {
                return true;
            }
        }

        return false;
    }

    private static function promises(string $clause): bool
    {
        foreach ([...self::ARABIC, ...self::ENGLISH] as $pattern) {
            if (preg_match('/'.$pattern.'/iu', $clause) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function refuses(string $clause): bool
    {
        foreach (self::NEGATIONS as $pattern) {
            if (preg_match('/'.$pattern.'/iu', $clause) === 1) {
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
        $sentences = self::sentences($text);

        return $sentences === [] ? '' : end($sentences);
    }

    /**
     * The text's sentences that carry words, cleaned as
     * {@see closingSentence()} describes, in order.
     *
     * @return list<string>
     */
    private static function sentences(string $text): array
    {
        $text = preg_replace('/[*_`>#]+/u', '', $text) ?? $text;

        // A colon ends a sentence too: «سأشرح لك الفكرة: المتغير هو…» closes
        // on the explanation, not on the announcement before it. So does a
        // question mark: a promise after a question is its own sentence.
        $parts = preg_split('/(?<=[.!。؛:?؟])\s+|\n+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sentences = [];

        foreach ($parts as $part) {
            // Keep the sentence's own question mark (it disqualifies it);
            // drop closing punctuation, emoji and symbols.
            $sentence = trim(preg_replace('/[^\p{L}\p{N}\p{M}?؟\'’\s,،—–-]+$/u', '', trim($part)) ?? '');

            if (preg_match('/[\p{L}\p{N}]/u', $sentence) === 1) {
                $sentences[] = $sentence;
            }
        }

        return $sentences;
    }
}
