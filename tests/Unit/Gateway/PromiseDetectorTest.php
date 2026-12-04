<?php

use Saad\AiKit\Gateway\PromiseDetector;

/**
 * Built from real replies in the catodemy AI audit transcripts
 * (2026-09 → 2026-12): the promises that shipped with zero tool calls, and
 * the look-alikes that must NOT be retried.
 */
it('recognises a closing promise of imminent action', function (string $reply) {
    expect(PromiseDetector::announces($reply))->toBeTrue();
})->with([
    'سأترجم الملف إلى العربية الآن.',
    'تمام، سأبدأ الترجمة الآن.',
    'سأبدأ الترجمة الآن — الترجمة ستأتي عربية فوق الإنجليزي.',
    'فهمت — هذا الملف لم يُترجم كاملًا، وتريدين الترجمة العربية فوق النص الإنجليزي. سأبدأ ترجمة الملف.',
    'بالتأكيد، سأترجم الملف المرفق إلى العربية.',
    'أترجم لك الملف الآن 👍',
    'حاضر، وسأرسل لك الملخص.',
    'دعني أبحث في مادة المقرر.',
    'خليني أشوف لك الملف',
    'جاري الترجمة…',
    "I'll translate it now.",
    'Let me look for that in the course material.',
    "Sure! I'm going to create the quiz for you now.",
    'One moment.',
]);

it('leaves answers, questions, conditions and offers alone', function (string $reply) {
    expect(PromiseDetector::announces($reply))->toBeFalse();
})->with([
    // narration followed by the actual answer — the closing sentence answers
    "Let me pull the current lecture's content to summarize it.\n\nThe lecture covers loops and arrays.",
    "خليني أشوف…\n\nالجواب الصحيح: A) The nearest unmatched if.",
    // waiting on the user
    'هل يمكنك إرفاق المستند الذي تريد ترجمته؟ عندها سأترجمه لك إلى العربية فورًا. 🚀',
    'ممتاز. أرسل الملف هنا في المحادثة وسأترجمه لك إلى العربية.',
    'بمجرد وصول الملف سأبدأ الترجمة.',
    "Let me know the attachment id. Once you pick, I'll confirm the price before running the translation.",
    'Let me know if you need anything else.',
    'هل تريد أن أبدأ الترجمة؟',
    // offers and "be" futures
    "I'll be happy to help with the next chapter.",
    'سأكون سعيدًا بمساعدتك.',
    'سألتني عن الحلقات، وهذا هو الشرح.',
    // a plain answer
    'تمت ترجمة ملف Unit1.pdf إلى العربية بنجاح ✅',
    'The answer is 42.',
    '',
    // QA M2 false positives — a colon ends the announcement, the answer follows
    'سأشرح لك الفكرة: المتغير هو اسم يشير إلى قيمة في الذاكرة',
    'سألخص لك النقاط: أولاً المتغيرات، ثانياً الحلقات',
    'خليني أوضح: الـ for loop تمشي على كل عنصر',
    'رح أعطيك مثال: x = 5',
    'Let me explain: a variable is a named reference to a value',
    "I'll explain with an example: x = 5 stores 5 in x",
    // «… الآن» without an action verb; negations
    'أنت الآن في الفصل الثالث',
    'أنا الآن متاح للمساعدة',
    'أعتذر، لا أستطيع فتح الملف الآن',
    'ما أقدر أساعدك الآن',
    "I can't open that file right now",
    // invitations to the user
    'اكتب سؤالك وسأجيبك',
    'تفضل اسأل وسأساعدك',
    'أهلًا بك، تفضل واذكر سؤالك، وسأجيبك بإذن الله.',
    'أهلًا 😊 موجود، جاهز. اكتب سؤالك عن مادة جافا أو أي ملف أو درس داخل الكورس وسأساعدك فورًا.',
    // hand-offs to a person
    'سأترك الأستاذ(ة) يردّ عليك شخصياً هنا في هذه المحادثة.',
    'استأذنك، خليني أسلم لك هذا للمدرس يرد عليك هنا بنفسه 🙏',
    'والاستفسار هذا يحتاج ردًا شخصيًا من المدرس، سأحول له الرسالة.',
    'The teacher will reply to you here.',
    // schedules, other people, non-action verbs
    'جاري العمل على تحسين الموقع من فريقنا',
    'سيتم إضافة الدرس القادم الأسبوع القادم',
    "That's correct. I'll leave the rest to you as practice",
    'The deadline is next week, so start working on it now',
    "I'm going to assume you meant Python 3",
    'One moment of attention: the index starts at 0',
    "I'll note that your loop never terminates because i never changes",
]);

it('ignores replies longer than the cap', function () {
    $long = str_repeat('شرح مفصل للدرس. ', 60).'سأبدأ الترجمة الآن.';

    expect(PromiseDetector::announces($long, maxChars: 600))->toBeFalse()
        ->and(PromiseDetector::announces($long, maxChars: 0))->toBeTrue();
});

it('re-QA: judges the promise clause, not the whole sentence', function (string $text, bool $expected) {
    expect(PromiseDetector::announces($text))->toBe($expected);
})->with([
    'neutral God-willing tail' => ['سأترجم الملف الآن إن شاء الله.', true],
    'neutral by-God tail' => ['سأبدأ الترجمة الآن بإذن الله.', true],
    'shortly is not a condition' => ['حاضر، سأبدأ الترجمة بعد قليل.', true],
    'question just before (ar) — waits on the answer' => ['هل تريد ملخصًا؟ سأبدأ الترجمة الآن.', false],
    'question just before (en) — waits on the answer' => ["Want a summary too? I'll translate it now.", false],
    'negation in another clause' => ["Don't worry, I'll translate it now.", true],
    'relative clause' => ["I'll translate the file, which has 12 pages, now.", true],
    'admin is a noun, not a hand-off' => ["I'll create the admin account now.", true],
    'arabic reassurance first' => ['لا تشيل هم، سأترجمه لك الآن.', true],
    'refusal' => ["I won't delete it.", false],
    'arabic refusal' => ['لن أحذف أي شيء.', false],
    'wait (ar)' => ['سأنتظر ردك.', false],
    'wait (en)' => ["I'll wait for your reply.", false],
    'hand-off to support' => ['سأرفع طلبك لفريق الدعم.', false],
    'hand-off to the teacher' => ['سأحوّل سؤالك للأستاذ وسيرد عليك.', false],
    'english hand-off' => ["I'll pass this to your teacher.", false],
    'condition in another clause' => ['إذا أردت، سأترجم الملف.', false],
    'invitation in another clause' => ["Feel free to ask if anything is unclear, I'll explain.", false],
    'write-in invitation with a tail' => ['أكتب استفسارك وسأجيبك إن شاء الله.', false],
    'offer to help' => ['وسأساعدك بأفضل صورة ممكنة.', false],
]);

it('re-QA 3: a question just before, a scheduled future and a staff hand-off are not promises', function (string $text, bool $expected) {
    expect(PromiseDetector::announces($text))->toBe($expected);
})->with([
    'clarifying question (ar)' => ['تقصد في مسار علم البيانات؟ خلني أعطيك روابطه بالضبط.', false],
    'choice question (ar)' => ['في أي فرع أنت؟ سأرسل لك رابط مسارك.', false],
    'choice question (en)' => ["Which branch are you in? I'll send you the link.", false],
    'polite tail' => ["I'll translate it now, if you don't mind.", true],
    'refusal in an earlier clause' => ["I can't open PDFs, so I'll convert it to text now.", true],
    'negated clause, then a promise clause' => ["I won't stop until it's done, I'll translate it now.", true],
    'condition after (en)' => ["I'll translate it now if you send the file.", false],
    'condition after (ar)' => ['سأترجمه لك الآن لو أرسلت الملف.', false],
    'arabic refusal then a promise' => ['ما أقدر أفتح الملف، بس سأحاول الآن مرة ثانية.', true],
    'when-you-send (ar)' => ['سأبدأ الترجمة إن شاء الله لما ترسل الملف.', false],
    'tell the teacher now' => ['سأخبر المدرس الآن.', false],
    'let the teacher know' => ["I'll let the teacher know now.", false],
    'ask the instructor' => ["I'll ask the instructor to review it.", false],
    'leave (ar)' => ['سأترك لك المجال.', false],
    'leave (en)' => ["I'll leave it here.", false],
    'help now (en)' => ["I'll help you with that now.", true],
    'help now (ar)' => ['سأساعدك الآن في ترجمة الملف.', true],
    'now generate' => ["Got it. I'll now generate the quiz.", true],
    'done. create now' => ['تم. سأنشئ الكويز الآن.', true],
    'right away emoji' => ["Okay! I'll do it right away 👍", true],
    'gulf right away' => ['حاضر، أبشر 👍 سأجهزه لك حالًا', true],
    'a list' => ["Here's the summary:\n- point 1\n- point 2", false],
    'good luck' => ["That's all. Good luck on your exam!", false],
    'explanation after a colon' => ['Let me explain: a variable is a named box.', false],
    'next lecture (en)' => ['I will explain the concept in the next lecture.', false],
    'next lecture (ar)' => ['سأشرح هذا في المحاضرة القادمة.', false],
]);
