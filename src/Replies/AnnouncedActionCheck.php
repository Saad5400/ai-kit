<?php

namespace Saad\AiKit\Replies;

use Saad\AiKit\Gateway\PromiseDetector;

/**
 * The first {@see ReplyCheck}: a reply that announces an imminent action
 * («سأبدأ الترجمة الآن», "I'll translate it now") on a step that called no
 * tool — though tools were on offer — gets one retry with a nudge to
 * either act or answer without promising (catodemy AI audit 2026-12,
 * §2.5). Language-aware detection lives in {@see PromiseDetector}.
 *
 * Config: `ai-kit.chat.reply_checks.announced_action.{max_chars, instruction}`.
 */
class AnnouncedActionCheck implements ReplyCheck
{
    public const DEFAULT_INSTRUCTION = 'You said you would do something but called no tool, so nothing happened. '
        .'Either call the right tool now, or answer directly without promising an action you have not taken.';

    public function check(string $reply, TurnSoFar $turn): ?string
    {
        // Judged on the step that would end the turn — which called nothing
        // — not on the turn: «سأبدأ ترجمة الملف.» after a read_attachment
        // is still a promise of an action that never ran (QA M1, the
        // audit's own case).
        if ($turn->offeredTools === []) {
            return null;
        }

        $config = (array) config('ai-kit.chat.reply_checks.announced_action', []);

        if (! PromiseDetector::announces($reply, (int) ($config['max_chars'] ?? 600))) {
            return null;
        }

        $instruction = $config['instruction'] ?? null;

        return is_string($instruction) && $instruction !== '' ? $instruction : self::DEFAULT_INSTRUCTION;
    }
}
