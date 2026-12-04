<?php

namespace Saad\AiKit\Usage;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * One row per completed agent turn (plus one per failover attempt when
 * enabled) — the canonical usage-event record. Append-only: rows are never
 * updated, so only created_at is maintained.
 */
class UsageEvent extends Model
{
    const UPDATED_AT = null;

    protected $guarded = [];

    public function getTable(): string
    {
        return config('ai-kit.usage.table', 'ai_usage_events');
    }

    protected function casts(): array
    {
        return [
            'streamed' => 'boolean',
            'cost_usd' => 'float',
            'generation_ids' => 'array',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Record ONE usage row for a model call that is not an agent turn — an
     * embedding batch, a transcription, an engine call, a conversation
     * title — through the same table and shape the turn rows use, so every
     * AI spend is metered in one place. It is a plain row: it does NOT fire
     * {@see Events\TurnUsageRecorded} (that event means "an agent turn
     * completed", and apps bill turns off it), and it never touches the
     * turn's spend collector.
     *
     * Never throws (metering must not break the call it meters) and is a
     * no-op with the usage module off; returns the row, or null.
     *
     * `feature` defaults to the current `ai-kit.usage.feature_context_key`
     * context value; `cost_source` to `provider` when a cost is given.
     * `$attributes` sets any other column (participant, conversation,
     * invocation id, error, generation ids…).
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $attributes
     */
    public static function record(
        string $source,
        string $provider,
        string $model,
        ?float $costUsd = null,
        string $status = 'ok',
        ?int $durationMs = null,
        int $promptTokens = 0,
        int $completionTokens = 0,
        array $context = [],
        ?string $feature = null,
        array $attributes = [],
    ): ?self {
        if (config('ai-kit.modules.usage', true) !== true) {
            return null;
        }

        return rescue(fn () => static::create([
            'invocation_id' => (string) Str::uuid(),
            'agent' => $source,
            'feature' => $feature ?? Context::get((string) config('ai-kit.usage.feature_context_key', 'ai-kit.feature')),
            'provider' => $provider,
            'model' => $model,
            'streamed' => false,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'cost_usd' => $costUsd,
            'cost_source' => $costUsd !== null ? 'provider' : null,
            'duration_ms' => $durationMs,
            'status' => $status,
            'context' => $context !== [] ? $context : null,
            'created_at' => now(),
            ...$attributes,
        ]), report: true);
    }

    public function scopeStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function scopeForModel(Builder $query, string $model): Builder
    {
        return $query->where('model', $model);
    }

    public function scopeFeature(Builder $query, string $feature): Builder
    {
        return $query->where('feature', $feature);
    }
}
