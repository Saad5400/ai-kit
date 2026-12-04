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
]);

it('ignores replies longer than the cap', function () {
    $long = str_repeat('شرح مفصل للدرس. ', 60).'سأبدأ الترجمة الآن.';

    expect(PromiseDetector::announces($long, maxChars: 600))->toBeFalse()
        ->and(PromiseDetector::announces($long, maxChars: 0))->toBeTrue();
});
