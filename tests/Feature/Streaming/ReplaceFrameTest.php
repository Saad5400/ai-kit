<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\ConversationStore;
use Saad\AiKit\Conversations\ConversationContent;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Streaming\RestartsOnRetry;
use Saad\AiKit\Streaming\StreamEventMapper;
use Saad\AiKit\Streaming\StreamResult;
use Saad\AiKit\Streaming\TextTransformer;
use Saad\AiKit\Tests\Support\FragileToolsAgent;
use Saad\AiKit\Tests\Support\OpenRouterSse;
use Saad\AiKit\Tests\Support\RememberingApprovalAgent;

/**
 * The `replace {text}` frame (0.17.0): the reply is not what streamed — a
 * retried final step, or an app rewrite. One frame, before `done`; `done`
 * carries the text as `reply`; the stored content is the replaced text.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.conversations.generate_title', false);
    config()->set('ai-kit.gateway.retry.attempts', 1);
    config()->set('ai-kit.gateway.circuit_breaker.enabled', false);

    app()->instance(ConversationStore::class, new EncryptedConversationStore);

    $GLOBALS['replaceReplies'] = [];
    Http::fake(fn () => array_shift($GLOBALS['replaceReplies']) ?? throw new OutOfBoundsException('No reply queued.'));
});

function replaceQueue(string ...$texts): void
{
    foreach ($texts as $text) {
        $GLOBALS['replaceReplies'][] = Http::response(OpenRouterSse::body([
            OpenRouterSse::chunk(['content' => $text], finishReason: 'stop'),
            OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3]),
        ]));
    }
}

/**
 * @return array{0: StreamResult, 1: list<array{string, array<string, mixed>}>}
 */
function replaceRun(StreamEventMapper $mapper, ?Closure $wrap = null): array
{
    $stream = (new FragileToolsAgent)->forUser((object) ['id' => 7])
        ->stream('ترجم لي هذا الملف', provider: 'openrouter', model: 'test/model');

    if ($wrap !== null) {
        $mapper->rememberedBy($stream);
    }

    $frames = [];
    $result = $mapper->doneUsing(fn ($r) => ['ok' => true])->run(
        $wrap !== null ? $wrap($stream) : $stream,
        function (string $event, array $data) use (&$frames) {
            $frames[] = [$event, $data];
        },
    );

    return [$result, $frames];
}

function replaceStored(): array
{
    $row = DB::table('agent_conversation_messages')->where('role', 'assistant')->sole();

    return [
        ConversationContent::reveal($row->content),
        json_decode((string) ConversationContent::reveal($row->steps), true),
    ];
}

it('replaces a retried final step on the wire, in done and in the store', function () {
    replaceQueue('سأبدأ الترجمة الآن.', 'أرفق الملف أولًا.');

    [$result, $frames] = replaceRun(new StreamEventMapper);

    $events = array_column($frames, 0);
    $replace = array_search('replace', $events, true);

    expect($events)->toContain('replace')
        ->and($frames[$replace][1])->toBe(['text' => 'أرفق الملف أولًا.'])
        ->and($events[array_key_last($events)])->toBe('done')
        ->and($replace)->toBe(count($events) - 2)
        ->and(end($frames)[1])->toBe(['ok' => true, 'reply' => 'أرفق الملف أولًا.'])
        ->and($result->answer())->toBe('أرفق الملف أولًا.')
        // the wire still carried the superseded text — that is what replace corrects
        ->and($result->text)->toContain('سأبدأ الترجمة الآن.')
        ->and(replaceStored()[0])->toBe('أرفق الملف أولًا.');
});

it('sends no replace and no done reply for an ordinary turn', function () {
    replaceQueue('The answer is 42.');

    [$result, $frames] = replaceRun(new StreamEventMapper);

    expect(array_column($frames, 0))->not->toContain('replace')
        ->and(end($frames)[1])->toBe(['ok' => true])
        ->and($result->reply)->toBeNull();
});

it('runs a rewrite through copies of the text transformers and persists it, steps untouched', function () {
    replaceQueue('The answer is 42.');

    $guard = new class implements RestartsOnRetry, TextTransformer
    {
        public int $restarts = 0;

        public function push(string $delta): string
        {
            return str_replace('SECRET', '[hidden]', $delta);
        }

        public function flush(): string
        {
            return '';
        }

        public function restart(): void
        {
            $this->restarts++;
        }
    };

    $mapper = (new StreamEventMapper)
        ->transformText($guard)
        ->rewriteReply(fn (string $reply) => $reply.' SECRET')
        ->rewriteReply(fn (string $reply) => null);

    [$result, $frames] = replaceRun($mapper);

    [$content, $steps] = replaceStored();

    expect($frames[array_search('replace', array_column($frames, 0), true)][1]['text'])->toBe('The answer is 42. [hidden]')
        ->and($content)->toBe('The answer is 42. [hidden]')
        ->and($steps[0]['content'])->toBe('The answer is 42.')
        ->and($result->assistantMessageId)->not->toBeNull()
        // the live stage was never restarted — only its private copy
        ->and($guard->restarts)->toBe(0);
});

it('restarts stateful transformers when a step is retried', function () {
    replaceQueue('سأبدأ الترجمة الآن.', 'أرفق الملف أولًا.');

    $guard = new class implements RestartsOnRetry, TextTransformer
    {
        public int $restarts = 0;

        public string $held = '';

        public function push(string $delta): string
        {
            $this->held .= $delta;

            return '';
        }

        public function flush(): string
        {
            [$out, $this->held] = [$this->held, ''];

            return $out;
        }

        public function restart(): void
        {
            $this->restarts++;
        }
    };

    [$result, $frames] = replaceRun((new StreamEventMapper)->transformText($guard));

    $deltas = array_values(array_filter($frames, fn ($f) => $f[0] === 'delta'));

    // the held superseded text was released at the retry, then the retry's
    expect($guard->restarts)->toBe(1)
        ->and($deltas[0][1]['text'])->toBe("سأبدأ الترجمة الآن.\n\n")
        ->and($result->answer())->toBe('أرفق الملف أولًا.');
});

it('persists through a wrapped stream named with rememberedBy', function () {
    replaceQueue('The answer is 42.');

    $mapper = (new StreamEventMapper)->rewriteReply(fn () => 'Rewritten.');

    replaceRun($mapper, function (iterable $stream): Generator {
        foreach ($stream as $event) {
            yield $event;
        }
    });

    expect(replaceStored()[0])->toBe('Rewritten.');
});

it('QA LOW: a turn paused on an approval sends no replace after the card', function () {
    config()->set('ai-kit.chat.reply_checks.enabled', false);

    $GLOBALS['replaceReplies'][] = Http::response(OpenRouterSse::body([
        OpenRouterSse::chunk(['content' => 'I will delete widget 4. ']),
        OpenRouterSse::chunk(['tool_calls' => [['index' => 0, 'id' => 'call_del', 'type' => 'function', 'function' => ['name' => 'DeleteWidget', 'arguments' => '{"id":4}']]]], finishReason: 'tool_calls'),
        OpenRouterSse::usageFrame(['prompt_tokens' => 10, 'completion_tokens' => 3]),
    ]));

    $frames = [];
    $result = (new StreamEventMapper)
        ->rewriteReply(fn (string $reply) => $reply.'[cited]')
        ->run(
            (new RememberingApprovalAgent)->forUser((object) ['id' => 7])
                ->stream('delete widget 4', provider: 'openrouter', model: 'test/model'),
            function (string $event, array $data) use (&$frames) {
                $frames[] = $event;
            },
        );

    expect($result->paused)->toBeTrue()
        ->and($result->reply)->toBeNull()
        ->and($frames)->not->toContain('replace');
});
