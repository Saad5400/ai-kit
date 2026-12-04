<?php

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Saad\AiKit\Replies\AnnouncedActionCheck;
use Saad\AiKit\Replies\ReplyCheck;
use Saad\AiKit\Replies\ReplyChecks;
use Saad\AiKit\Replies\TurnSoFar;
use Saad\AiKit\Support\TurnContext;

beforeEach(fn () => ReplyChecks::reset());
afterEach(fn () => ReplyChecks::reset());

function replyTurn(array $offered = ['find_file'], bool $used = false): TurnSoFar
{
    return new TurnSoFar($used ? [new ToolCall('c', 'find_file', [])] : [], [], $offered, false, 'ترجم');
}

it('gives the shipped default check\'s nudge for an announced action', function () {
    $claimed = ReplyChecks::claimNudge('تمام، سأبدأ الترجمة الآن.', replyTurn());

    expect($claimed['check'])->toBe('AnnouncedActionCheck')
        ->and($claimed['nudge'])->toContain('called no tool');
});

it('passes an announced action when no tool was offered, and judges the step, not the turn', function () {
    expect((new AnnouncedActionCheck)->check('سأبدأ الترجمة الآن.', replyTurn([])))->toBeNull()
        // QA M1: an earlier tool call does not excuse a promise on the final step
        ->and((new AnnouncedActionCheck)->check('سأبدأ ترجمة الملف.', replyTurn(used: true)))->not->toBeNull();
});

it('grants ONE retry per turn, shared across every check', function () {
    ReplyChecks::register(fn (string $reply) => str_contains($reply, 'TODO') ? 'Finish.' : null);

    expect(ReplyChecks::claimNudge('Answer: TODO', replyTurn()))->toBe(['check' => 'closure', 'nudge' => 'Finish.'])
        ->and(ReplyChecks::claimNudge('سأبدأ الترجمة الآن.', replyTurn()))->toBeNull()
        ->and(ReplyChecks::claimNudge('Answer: TODO', replyTurn()))->toBeNull();
});

it('runs class checks, and skips a check that throws', function () {
    Log::spy();

    ReplyChecks::register(
        fn () => throw new RuntimeException('boom'),
        new class implements ReplyCheck
        {
            public function check(string $reply, TurnSoFar $turn): ?string
            {
                return $reply === '' ? 'Say something.' : null;
            }
        },
    );

    expect(ReplyChecks::claimNudge('', replyTurn())['nudge'])->toBe('Say something.');

    Log::shouldHaveReceived('warning')->once();
});

it('clears registrations and the spent retry when a turn begins or ends', function () {
    ReplyChecks::register(fn () => 'Again.');
    expect(ReplyChecks::claimNudge('x', replyTurn()))->not->toBeNull();

    TurnContext::beginTurn('t-2');

    expect(ReplyChecks::claimNudge('x', replyTurn()))->toBeNull()
        ->and(ReplyChecks::claimNudge('سأبدأ الترجمة الآن.', replyTurn()))->not->toBeNull();

    TurnContext::endTurn();
});

it('is off with the switch', function () {
    config()->set('ai-kit.chat.reply_checks.enabled', false);

    expect(ReplyChecks::claimNudge('سأبدأ الترجمة الآن.', replyTurn()))->toBeNull();
});

it('reads the turn so far off the step\'s messages', function () {
    $turn = TurnSoFar::fromMessages([
        new UserMessage('old'),
        new AssistantMessage('', collect([new ToolCall('c0', 'old_tool', [])])),
        new UserMessage('translate this'),
        new AssistantMessage('', collect([new ToolCall('c1', 'find_file', [])])),
        new ToolResultMessage(collect([new ToolResult('c1', 'find_file', [], 'ok')])),
    ], ['find_file'], true);

    expect($turn->userMessage)->toBe('translate this')
        ->and($turn->toolCalls)->toHaveCount(1)
        ->and($turn->toolResults)->toHaveCount(1)
        ->and($turn->usedTools())->toBeTrue()
        ->and($turn->isFinalStep)->toBeTrue();
});
