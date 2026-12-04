<?php

use Saad\AiKit\Conversations\ReplyLanguage;
use Saad\AiKit\Conversations\UserPromptEnvelope;

it('detects the dominant script of a message', function (string $text, ?string $expected): void {
    expect(ReplyLanguage::detect($text))->toBe($expected);
})->with([
    'arabic' => ['أنشئ مقرر رياضيات بثلاث شُعب', 'ar'],
    'arabic with a latin name' => ['سوي اختبار في مقرر Java Programming من ١٠ اسئلة', 'ar'],
    'english' => ['make a math quiz in the current course with 5 basic question', 'en'],
    'english with an arabic name' => ['add 10 questions to رياضيات ١٠١', 'en'],
    'mixed' => ['create اختبار', null],
    'one letter' => ['a', null],
    'url only' => ['https://example.com/app/courses/8', null],
    // 0.17.0 — the user's OWN words decide (S Grade + catodemy misses)
    'arabic instruction above a pasted english question' => ["اشرح لي هذا السؤال\nWhich of the following statements about inheritance in Java is true? A) A class can extend two classes B) Interfaces cannot have methods", 'ar'],
    'pasted english question then an arabic ask' => ["What is the output of the following program when x is five and y is ten?\nوش الجواب الصحيح؟", 'ar'],
    'arabic around fenced english code' => ["ليش يطلع لي خطأ هنا\n```java\npublic static void main(String[] args) { System.out.println(\"hello world\"); }\n```", 'ar'],
    'english around a quoted arabic name' => ['please summarise the chapter «الوراثة والتعددية الشكلية» for me', 'en'],
    'quoted lines do not vote' => ["> Explain the difference between an abstract class and an interface in detail\nترجم", 'ar'],
]);

it('falls back to the account locale when the words say nothing', function (): void {
    expect(ReplyLanguage::forTurn('', 'ar_SA'))->toBe('ar')
        ->and(ReplyLanguage::forTurn('📎', 'en-US'))->toBe('en')
        ->and(ReplyLanguage::forTurn('create اختبار', 'ar'))->toBe('ar')
        ->and(ReplyLanguage::forTurn('', 'fr'))->toBeNull()
        ->and(ReplyLanguage::forTurn('who are you?', 'ar'))->toBe('en');
});

it('judges an enveloped prompt by the words only, not the attachment context', function (): void {
    $prompt = UserPromptEnvelope::wrap(
        ["Extracted text of lecture3.pdf:\nObject-oriented programming organises software design around data, or objects, rather than functions and logic."],
        'لخص',
    );

    expect(ReplyLanguage::forTurn($prompt, 'en'))->toBe('ar')
        ->and(ReplyLanguage::forTurn(UserPromptEnvelope::wrap(['Files attached: a.pdf'], ''), 'ar'))->toBe('ar');
});

it('phrases the hint for the detected language and stays silent otherwise', function (): void {
    expect(ReplyLanguage::hint('who are you?'))->toContain('reply in English')
        ->and(ReplyLanguage::hint('مين انت؟'))->toContain('reply in Arabic')
        ->and(ReplyLanguage::hint('a'))->toBeNull();
});

it('QA: greetings, thanks, short Arabic values and colon values do not flip an English ask; Arabic with English terms stays Arabic', function (string $text, ?string $expected): void {
    expect(ReplyLanguage::detect($text))->toBe($expected);
})->with([
    'greeting first' => ["السلام عليكم\nI have a question about recursion, how does the base case work in Java when the method calls itself?", 'en'],
    'thanks last' => ["Can you explain how the base case works in recursion for factorial in Java please\nشكرا", 'en'],
    'value after colon' => ["Rename the course to:\nمقدمة في البرمجة", 'en'],
    'short Arabic value last' => ["Create a new chapter with the title below and add three lessons about loops and conditions\nأساسيات البرمجة", 'en'],
    'Arabic ask with English terms' => ['ما الفرق بين int و Integer و double و float و long في Java programming language', 'ar'],
    'Arabic instruction over a paste' => ["اشرح هذا السؤال\nWhat is the time complexity of binary search on a sorted array of n elements?", 'ar'],
]);

it('re-QA: Arabic the user wrote wins over pasted English; unsure is null', function (string $text, ?string $expected): void {
    expect(ReplyLanguage::detect($text))->toBe($expected);
})->with(function (): array {
    $q = 'Which of the following is a valid Java identifier? a) 2var b) _var c) var-1 d) none';

    return [
        'short ask above' => ["اشرح هذا\n{$q}", 'ar'],
        'solve above' => ["حل السؤال\n{$q}", 'ar'],
        'one word above' => ["ترجمها\n{$q}", 'ar'],
        'ask below' => ["{$q}\nاشرح الحل", 'ar'],
        'dialect ask below' => ["{$q}\nوش الجواب", 'ar'],
        'pleasantry over a paste' => ["يعطيك العافية\n{$q}", 'ar'],
        'term in a short ask' => ['ممكن تشرح polymorphism', 'ar'],
        'dialect with a term' => ['ابي شرح Inheritance', 'ar'],
        'numbered question' => ["سؤال 3: {$q}", 'ar'],
        'question after a colon line' => ["عندي سؤال:\n{$q}", 'ar'],
        'colon inline' => ['طيب: كيف أسوي loop', 'ar'],
        'english greeting, arabic ask' => ["hi\nما هو الفرق بين int و Integer", 'ar'],
        'thanks only' => ['شكرا', 'ar'],
        'quoted arabic in english' => ['Explain the chapter «المتغيرات والثوابت في جافا»', 'en'],
        'single-quoted arabic in english' => ["in python 'اهلا' is a string? what is len of it", 'en'],
        'rename value' => ["Rename the course to:\nأساسيات البرمجة بلغة جافا", 'en'],
        'english ask with an arabic name' => ['please add الوحدة الأولى', 'en'],
        'even frame split' => ['please اشرح', null],
    ];
});

it('re-QA 3: the sentence frame decides; names and terms are neutral; Arabizi is left to the locale', function (string $text, ?string $expected): void {
    expect(ReplyLanguage::detect($text))->toBe($expected);
})->with(function (): array {
    $q = 'Which of the following is a valid Java identifier? a) 2var b) _var c) var-1 d) none';

    return [
        'chapter name' => ['Explain chapter 3 of البرمجة 1', 'en'],
        'deadline name' => ['What is the deadline for مشروع البرمجة?', 'en'],
        'lesson name' => ['Explain the lesson المتغيرات in detail with examples', 'en'],
        'course name' => ['How many students are enrolled in جافا 1 this term?', 'en'],
        'topic name' => ['Summarize the lecture about الوراثة', 'en'],
        'quiz name' => ['Why is my quiz score in هياكل متقطعة zero?', 'en'],
        'open a course' => ['Open the course أساسيات البرمجة and list its chapters', 'en'],
        'pure english' => ['Explain polymorphism with an example', 'en'],
        'english term question' => ['What does static mean in Java?', 'en'],
        'pure arabic' => ['اشرح لي الوراثة في جافا بمثال', 'ar'],
        'digits only' => ['١٠١', null],
        'arabic with digits' => ['كم درجة السؤال ٣؟', 'ar'],
        'english with an arabic digit' => ['What is question ٣ about?', 'en'],
        'arabic verb, english term' => ['اشرح loop', 'ar'],
        'english verb, arabic term' => ['explain الحلقات', 'en'],
        'what is + arabic term' => ['what is مصفوفة', 'en'],
        'dialect + english term' => ['وش معنى static', 'ar'],
        'ok thanks' => ['ok شكرا', 'ar'],
        'fenced code, arabic ask' => ["```java\npublic static void main(String[] args) {}\n```\nوش الغلط", 'ar'],
        'fenced code, english ask' => ["```java\npublic static void main(String[] args) {}\n```\nwhat's wrong", 'en'],
        'raw code, arabic ask' => ["وش الغلط هنا\npublic static void main(String[] args) { System.out.println(\"hi\") }", 'ar'],
        'english ask, arabic string' => ["what's wrong here\nint x = \"نص\";", 'en'],
        'arabizi' => ['ana mesh fahem el loop di', null],
        'arabizi with digits' => ['3ayez sharh el chapter 2', null],
        'arabizi request' => ['mumkin tshra7 el recursion', null],
        'arabizi greeting' => ['salam, kifak', null],
        'english greeting + ask' => ["hi\nexplain recursion", 'en'],
        'arabic greeting + english ask' => ["السلام عليكم\nexplain recursion please", 'en'],
        'arabic greeting + english question' => ["السلام عليكم\nwhat is recursion", 'en'],
        'arabic greeting + pasted mcq' => ["السلام عليكم\n{$q}", 'ar'],
        'english thanks' => ['thanks', 'en'],
    ];
});
