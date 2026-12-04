<?php

namespace Saad\AiKit\Tests\Support\Qa;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Throwable;

/** An approval-gated tool whose handler throws {@see $throws} (QA H4). */
class ExplodingApprovalTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public static ?Throwable $throws = null;

    public static int $calls = 0;

    /** Runs instead of the purge when set (a nested agent run, re-QA 6). */
    public static ?\Closure $during = null;

    public function name(): string
    {
        return 'purge_widget';
    }

    public function description(): string
    {
        return 'Purges a widget.';
    }

    public function handle(Request $request): string
    {
        self::$calls++;

        if (self::$throws !== null) {
            throw self::$throws;
        }

        if (self::$during !== null) {
            return (string) (self::$during)();
        }

        return 'purged';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()];
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        return Approval::required('destructive');
    }
}
