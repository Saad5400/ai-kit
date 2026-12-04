<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Saad\AiKit\Conversations\ConversationContent;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Conversations\ReplyText;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Tests\Support\DeleteWidgetTool;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\RememberingApprovalAgent;
use Saad\AiKit\Tests\Support\RememberingNoteAgent;

/**
 * The narration leak (catodemy AI audit 2026-12, §2.2): text a model wrote
 * BEFORE its tool calls («خليني أدور…», "Let me check…") was glued onto the
 * delivered reply — the stored `content`, the vendor's combined text and the
 * mapper's `$text`. The reply is now the LAST step's text, on every seam.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);

    app()->instance(ConversationStore::class, new EncryptedConversationStore);

    RememberingNoteAgent::$saved = [];
    DeleteWidgetTool::$invocations = 0;

    $GLOBALS['replyTextReplies'] = [];
    Http::fake(fn () => array_shift($GLOBALS['replyTextReplies']) ?? throw new OutOfBoundsException('No reply queued.'));
});

function replyTextQueue(string ...$bodies): void
{
    foreach ($bodies as $body) {
        $GLOBALS['replyTextReplies'][] = Http::response($body);
    }
}

function replyNarratedToolStep(string $narration = 'خليني أدور لك… '): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => $narration]),
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_save', 'function' => ['name' => 'SaveNote', 'arguments' => '{"text":"buy milk"}']]]], finishReason: 'tool_calls'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
    ]);
}

function replyAnswerStep(string $answer): string
{
    return OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => $answer], finishReason: 'stop'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 2]),
    ]);
}

function replyTextAssistantRow(): object
{
    return DB::table('agent_conversation_messages')->where('role', 'assistant')->orderByDesc('id')->first();
}

function replyStepOf(string $text, bool $tools = false): Step
{
    return new Step(
        $text,
        $tools ? [new ToolCall('c1', 'Lookup', [])] : [],
        [],
        $tools ? FinishReason::ToolCalls : FinishReason::Stop,
        new TextUsage,
        new Meta,
        '',
        [],
    );
}

it('stores, folds and returns only the last step as the reply; the steps keep the narration', function () {
    replyTextQueue(replyNarratedToolStep(), replyAnswerStep('حفظت الملاحظة: buy milk.'));

    $stream = (new RememberingNoteAgent)->forUser((object) ['id' => 7])
        ->stream('remember to buy milk', provider: 'openrouter', model: 'test/model');

    $wire = [];
    $result = (new StreamEventMapper)->run($stream, function (string $event, array $data) use (&$wire) {
        $wire[] = [$event, $data['text'] ?? null];
    });

    $row = replyTextAssistantRow();
    $steps = json_decode((string) ConversationContent::reveal($row->steps), true);

    expect(ConversationContent::reveal($row->content))->toBe('حفظت الملاحظة: buy milk.')
        ->and($steps[0]['content'])->toBe('خليني أدور لك… ')
        // every step keeps its tool calls too (S Grade's thread reader)
        ->and($steps[0]['tool_calls'][0]['name'] ?? null)->toBe('SaveNote')
        ->and($steps[1]['content'])->toBe('حفظت الملاحظة: buy milk.')
        // The wire is unchanged — the narration still streams (a UI files it
        // as process) — and `$text` still records exactly what went out.
        ->and($wire[0])->toBe(['delta', 'خليني أدور لك… '])
        ->and($result->text)->toBe('خليني أدور لك… حفظت الملاحظة: buy milk.')
        ->and($result->answer())->toBe('حفظت الملاحظة: buy milk.')
        ->and(ReplyText::of($stream))->toBe('حفظت الملاحظة: buy milk.')
        // The vendor's own combined text is untouched (back-compat).
        ->and($stream->text)->toContain('خليني أدور لك');
});

it('restores the whole text everywhere when the switch is off', function () {
    config()->set('ai-kit.chat.reply.final_step_only', false);

    replyTextQueue(replyNarratedToolStep('Let me check. '), replyAnswerStep('Saved.'));

    $stream = (new RememberingNoteAgent)->forUser((object) ['id' => 7])
        ->stream('remember to buy milk', provider: 'openrouter', model: 'test/model');

    $result = (new StreamEventMapper)->run($stream, fn () => null);

    expect(ConversationContent::reveal(replyTextAssistantRow()->content))->toBe((string) $stream->text)
        ->and((string) $stream->text)->toContain('Let me check.')->toContain('Saved.')
        ->and($result->answer())->toBe('Let me check. Saved.')
        ->and(ReplyText::of($stream))->toBe((string) $stream->text);
});

it('keeps a paused row\'s lead-in, and a resumed row stores the resumed answer only', function () {
    replyTextQueue(
        OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => 'Let me look that up. ']),
            OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_look', 'type' => 'function', 'function' => ['name' => 'LookupWidget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
        ]),
        OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => 'I will delete widget 4. ']),
            OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_del', 'type' => 'function', 'function' => ['name' => 'DeleteWidget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 5]),
        ]),
    );

    $paused = (new RememberingApprovalAgent)->forUser((object) ['id' => 7])
        ->stream('please delete widget 4', provider: 'openrouter', model: 'test/model');

    $result = (new StreamEventMapper)->run($paused, fn () => null);

    $row = replyTextAssistantRow();

    expect($row->status)->toBe(MessageStatus::Paused->value)
        ->and(ConversationContent::reveal($row->content))->toBe('I will delete widget 4. ')
        ->and($result->answer())->toBe('I will delete widget 4. ');

    replyTextQueue(replyAnswerStep('Widget 4 is gone.'));

    $resumed = (new RememberingApprovalAgent)->continue($paused->conversationId, (object) ['id' => 7])
        ->stream(Decisions::from(['call_del' => true]), provider: 'openrouter', model: 'test/model');

    (new StreamEventMapper)->run($resumed, fn () => null);

    $row = replyTextAssistantRow();

    expect($row->status)->toBe(MessageStatus::Completed->value)
        ->and(ConversationContent::reveal($row->content))->toBe('Widget 4 is gone.')
        ->and(json_decode((string) ConversationContent::reveal($row->steps), true))->toHaveCount(3);
});

it('picks the last step, falling back to the whole text only when it is blank', function () {
    expect(ReplyText::fromSteps([replyStepOf('Let me check. ', tools: true), replyStepOf('The answer.')]))->toBe('The answer.')
        ->and(ReplyText::fromSteps([replyStepOf('Let me check.', tools: true), replyStepOf('  ')]))->toBe('Let me check.')
        ->and(ReplyText::fromSteps([replyStepOf('Let me check.', tools: true), replyStepOf('')], fallbackToWhole: false))->toBe('')
        ->and(ReplyText::fromSteps([['content' => 'a'], ['content' => 'b']]))->toBe('b')
        ->and(ReplyText::fromSteps(['a', '', 'c']))->toBe('c')
        ->and(ReplyText::fromSteps([]))->toBe('')
        ->and(ReplyText::whole(['a', ' ', 'c']))->toBe("a\n\nc");
});
