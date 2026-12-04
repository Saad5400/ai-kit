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
