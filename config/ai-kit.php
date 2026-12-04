<?php

use Saad\AiKit\Gateway\MarkupLeakFilter;
use Saad\AiKit\Replies\AnnouncedActionCheck;

return [

    /*
    |--------------------------------------------------------------------------
    | Modules
    |--------------------------------------------------------------------------
    |
    | Each module registers its own service provider when enabled. Apps opt
    | out of what they don't use (uqucc never enables credits; config-only
    | catalogs skip the sync command, etc.).
    |
    */

    'modules' => [
        'gateway' => true,
        'agents' => true,
        'conversations' => true,
        'streaming' => true,
        'approvals' => true,
        'attachments' => true,
        'usage' => true,
        'catalog' => true,
        'safety' => true,
        'rag' => false,
        'credits' => false,
        'bench' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateway
    |--------------------------------------------------------------------------
    |
    | The canonical ReasoningOpenRouterGateway replaces the stock openrouter
    | driver's text gateway. Retries cover transient statuses only —
    | connection timeouts are deliberately not retried. The final-step nudge
    | is sent to the model when tools are withheld on the last step; it is
    | model-facing text, so it ships bilingual rather than localized.
    |
    | `markup_leak` guards the text channel against a provider that failed to
    | parse the model's own tool-call grammar and streamed it as content
    | (DeepSeek's `<｜DSML｜invoke …>` blocks on some OpenRouter upstreams).
    | Text from the first `patterns` marker to the end of the step never
    | reaches the client or the stored message. When the step parsed no
    | structured tool call either, the gateway first tries to `salvage` the
    | call out of the stripped block (intact DSML `invoke` blocks naming an
    | offered tool run as if the provider had parsed them), else it
    | re-requests the step ONCE (`retry`), excluding the upstream that
    | leaked via OpenRouter's `provider.ignore` when the response named it
    | (`ignore_provider`). What still comes back blank falls through to the
    | `chat.wrap_up` guard. `require_parameters` sends OpenRouter's
    | `provider.require_parameters` on steps that carry tools, so only
    | upstreams that actually support tool calling serve them — the cheapest
    | way to avoid the leak in the first place.
    |
    */

    'gateway' => [
        'register_openrouter_driver' => true,
        'spend_context_prefix' => 'ai',
        'retry' => [
            'attempts' => 3,
            'backoff_ms' => 500,
            'statuses' => [408, 409, 429, 500, 502, 503, 504],
        ],
        'final_step' => [
            'withhold_tools' => true,
            'message' => 'انتهت خطوات استخدام الأدوات. قدّم الآن إجابتك النهائية للمستخدم نصاً بناءً على ما توصلت إليه، وإن لم تجد المعلومة فقل ذلك صراحةً. '
                .'Tool steps are over — write your complete final answer as plain text now; if the information was not found, say so plainly.',
        ],
        'markup_leak' => [
            'enabled' => true,
            'salvage' => true,
            'retry' => true,
            'ignore_provider' => true,
            'patterns' => MarkupLeakFilter::DEFAULT_PATTERNS,
        ],
        'require_parameters' => true,

        // Statuses that convert to ProviderOverloadedException after retries
        // are exhausted — the trigger for laravel/ai's own provider failover.
        // Model-level fallbacks no longer run here: a catalog entry's
        // `fallbacks` ride into the request as OpenRouter's `models` array
        // and fail over upstream. These are ADDED to stock laravel/ai 1.0's
        // list (502/503/504 + Cloudflare's 520/522/524), which always applies.
        'failover' => [
            'overloaded_statuses' => [500, 529],

            // When the step's request itself is refused (429, overloaded,
            // connection, an open breaker), re-send it AS the catalog
            // fallback model, under that model's own routing — up to
            // `max_hops` fallbacks, sleeping hop × backoff_ms first. Needed
            // because the request's `provider.max_price` caps every model in
            // the `models` array, so a cheap primary's cap prices its own
            // fallbacks out (DECISIONS #32).
            'client_side' => [
                'enabled' => true,
                'max_hops' => 2,
                'backoff_ms' => 500,
            ],
        ],

        // Enough step failures inside the window open the circuit for the
        // cooldown; while open, requests to that model fail over immediately
        // without touching the network. Uses the default cache store unless
        // one is named — it must be shared across workers in production.
        'circuit_breaker' => [
            'enabled' => true,
            'cache_store' => env('AI_KIT_BREAKER_CACHE_STORE'),
            'failure_threshold' => 5,
            'window_seconds' => 120,
            'cooldown_seconds' => 60,
            'half_open_seconds' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Streaming
    |--------------------------------------------------------------------------
    |
    | The resumable TurnBuffer keeps each turn's event log in this cache
    | store for `ttl_seconds` — generous enough that a user can close the
    | tab mid-reply and still resume after a break. Use a store shared
    | across web and queue workers in production. The tail loop stops after
    | `max_stream_seconds` (the client's EventSource reconnects with its
    | last id), emits a keepalive comment after `keepalive_seconds` of
    | silence so proxies don't buffer the stream shut, and polls the buffer
    | every `poll_interval_ms`.
    |
    | The log is stored as a header plus pages of `page_size` events, so an
    | append costs the same on the ten-thousandth token as on the first.
    | The producer heartbeats the header on every append (and with
    | `touch()` while silent inside a long tool call); a tail that finds a
    | running turn with no heartbeat for `stale_after_seconds` fails it
    | with the `ai-kit::streaming.stale` message instead of spinning until
    | the TTL — the liveness signal for a worker killed mid-turn. Keep the
    | producer's touch interval well under it. `stale_trailing_done`
    | appends an empty `done` after that stale `error`, for clients that
    | only tear down on `done` (see TurnBuffer::fail()). 0 disables the
    | stale check.
    |
    | `remember_interrupted_turns` (owner ruling 2026-09-28: a failed turn is
    | stored and shown as a failed message) tops up what laravel/ai stores
    | for a turn that died or was stopped: the interrupted step's partial
    | text, and — for a turn that died in its very first step, which stock
    | stores nothing for — the user's message plus a `failed` assistant row.
    | See Streaming\InterruptedTurns.
    |
    */

    'streaming' => [
        'cache_store' => env('AI_KIT_STREAMING_CACHE_STORE'),
        'ttl_seconds' => (int) env('AI_KIT_STREAMING_TTL_SECONDS', 7200),
        'max_stream_seconds' => (int) env('AI_KIT_STREAMING_MAX_SECONDS', 180),
        'keepalive_seconds' => (int) env('AI_KIT_STREAMING_KEEPALIVE_SECONDS', 15),
        'poll_interval_ms' => (int) env('AI_KIT_STREAMING_POLL_INTERVAL_MS', 150),
        'page_size' => 64,
        'stale_after_seconds' => 300,
        'stale_trailing_done' => false,
        'remember_interrupted_turns' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversations
    |--------------------------------------------------------------------------
    |
    | `encrypt` binds the kit's EncryptedConversationStore over laravel/ai's
    | ConversationStore contract: message content is encrypted with the app
    | key before it touches the database, and pre-encryption plaintext rows
    | still read back. It is ON BY DEFAULT (owner decision, DECISIONS.md #8)
    | with per-app opt-out, and every row written while it is on passes a
    | one-way door: those rows are readable only through this store and only
    | with the app key that wrote them. Keep the key, and do not flip the
    | toggle back and forth. Opting out leaves the vendor store bound (or
    | bind your own). Table names and the connection follow the vendor keys
    | (`ai.conversations.tables.*`, `ai.conversations.connection`).
    |
    | `persist_tool_traces` keeps attachments / the full `steps` (tool calls
    | with their results, reasoning, the pending-approval markers) / meta on
    | message rows — ENCRYPTED by the store above (usage and status stay
    | plaintext: aggregate numbers and a state, no user content). Off, an
    | assistant row keeps only a content-only step. ON by default per owner decision DECISIONS.md #7 (traces
    | persist encrypted with short retention); laravel/ai's Approvable
    | pause/resume — the kit's classified approval seam — reconstructs
    | paused turns from these traces, so turning this off also disables
    | resumable approvals. `trace_retention_days` is the SEPARATE window
    | beyond which `ai-kit:prune-conversations` strips traces from old rows
    | while the conversation itself lives on. 90 days since 0.17.0 (was 14;
    | DECISIONS.md #39 — a 14-day window left audits of last month's turns
    | with no tool calls to read). Apps that pin their own value keep it.
    |
    | `replay_user_envelopes` (0.17.0) is the default for agents using the
    | kit's ReplaysUserWords trait: true replays prior user turns exactly as
    | stored (whole prompt envelopes — today's behaviour); false replays the
    | user's words plus the blocks the envelope marked to keep (attachment
    | extractions), dropping per-turn context. Agents on laravel/ai's plain
    | RemembersConversations are never affected; an agent may override
    | `replayUserEnvelopes()`.
    |
    | `retention_days` is the idle window `ai-kit:prune-conversations`
    | deletes beyond (the --days option overrides per run). Retention is
    | FOREVER by default (owner decision, DECISIONS.md #9): null makes the
    | delete pass a warning no-op, so only apps that set a window (e.g.
    | uqucc's ~90 days for anonymous threads) ever delete anything. The
    | command fires a ConversationsPruning event with the doomed ids first,
    | so apps can cascade their own per-conversation resources.
    |
    */

    'conversations' => [
        'encrypt' => true,
        'persist_tool_traces' => true,
        'trace_retention_days' => 90,
        'replay_user_envelopes' => true,
        // laravel/ai's conversation-title call (0.17.0): null = the provider's
        // configured cheapest model, else the chat lane — never the vendor's
        // hard-coded default. Metered as its own `conversation_title` row.
        'title_model' => env('AI_KIT_TITLE_MODEL'),
        'retention_days' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Usage
    |--------------------------------------------------------------------------
    |
    | Every completed agent turn writes one canonical row to `table`,
    | recorded from laravel/ai's AgentPrompted / AgentStreamed events — no
    | app code involved. `drain_spend` clears the spend collector after each
    | turn; set it to false while an app still drains the collector itself
    | (dual-write transition). Apps label turns by setting the
    | `feature_context_key` Context value before prompting.
    | `record_interrupted` also writes one `stopped` / `failed` row for a
    | turn that did not complete (laravel/ai's AgentFailed) — see `spend`.
    |
    */

    'usage' => [
        'table' => 'ai_usage_events',
        'drain_spend' => true,
        'feature_context_key' => 'ai-kit.feature',
        'record_failovers' => true,
        'record_interrupted' => true,

        // One structured log record per turn / failover attempt, with OTel
        // GenAI attribute names. null channel = the default log channel.
        'trace' => [
            'enabled' => env('AI_KIT_TURN_TRACES', true),
            'channel' => env('AI_KIT_TRACE_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog
    |--------------------------------------------------------------------------
    |
    | The FLEET's shared model registry (DECISIONS.md #26), keyed by
    | provider-facing model id — OpenRouter's `id` (the stable alias), never
    | its `canonical_slug` (the dated pin), which entries record separately so
    | ops can see which build the alias resolved to. This list ships in the
    | KIT so a model decision lands in one place instead of once per app; an
    | app that needs a different menu overrides `ai-kit.catalog.models` in its
    | own published config, but the intent is that none has to.
    |
    | Prices are USD per million tokens and are DISPLAY METADATA ONLY — they
    | tell a user what a model costs, they never price a turn. Billing reads
    | OpenRouter's reported `usage.cost` and nothing else (DECISIONS.md #26c),
    | so a stale row here can misinform but can never mischarge. Every rate
    | below was read from the live models API on 2026-09-13, except the rows
    | DECISIONS.md #31 touched (V4.1 Flash 1017, V4 Flash 0731, V4 Pro 0813,
    | Muse Ember), re-read on 2026-12-03.
    |
    | RE-READ THEM. `z-ai/glm-5.3-flash` doubled — $0.075/$0.25 to $0.15/$0.50 —
    | inside the few hours between the first draft of this list and its review.
    | A price here is a snapshot, not a constant; check the live API before
    | trusting one, and re-check `sort_order` when you do, because the menu's
    | order and its ×-multipliers are read against these numbers.
    |
    | `label` is the model's REAL NAME as the provider publishes it ("DeepSeek
    | V4 Flash 0731", "Gemini 3.5 Flash Lite") and it is what every picker in
    | the fleet renders (DECISIONS.md #28b). The older "{company} · {variant}"
    | composition — "DeepSeek · سريع" — is retired: it invented a label the
    | user could not look up, could not compare against anything they had read
    | elsewhere, and could not tell apart from the next DeepSeek row. `company`
    | and `variant` survive as METADATA (the brand mark beside the name, the
    | tier grouping), never as the name itself.
    |
    | ORDER is by price, cheapest first, and `sort_order` encodes it: a picker
    | renders the list in this order and shows each row's cost as a MULTIPLE OF
    | THE DEFAULT (×1, ×3, ×26 …), never a raw $/Mtok a student cannot act on.
    | Keep `sort_order` in step with the rates when you touch a row.
    |
    | `fallbacks` declares the failover chain for a model: the gateway sends
    | it as OpenRouter's `models` request array, so the failover happens
    | upstream — on downtime, rate limits, moderation AND context-length
    | overflow — and the turn is priced by whichever model actually answered.
    | `cheapest`/`smartest` feed the SDK's UseCheapestModel /
    | UseSmartestModel attributes.
    |
    | `source` picks where models() reads from: 'config' serves this file
    | live; 'database' serves the `table` rows that `ai-kit:sync-models`
    | materializes from this same file (the reviewed config stays the source
    | of truth — the table adds enable/disable ops control and app metadata).
    | Entries may also declare `tasks` (routing labels like chat/vision/mcq),
    | `tags` (of which `recommended` is enforced: exactly one recommended
    | model per declared task), `provider_max_price` ({prompt, completion}
    | caps, sent as OpenRouter's `provider.max_price` so the ceiling binds
    | the model that answers rather than the one we asked for),
    | `canonical_slug`, `provider`/`provider_model_id`, `enabled`,
    | `sort_order` and a `meta` bag the kit never reads.
    |
    | Entries also carry APP-FACING fields the kit itself never interprets —
    | `key`, `company`, `variant`, `tier`, `effort`,
    | `cache_read_usd_per_million`. They ride through to `ModelDefinition::
    | $extra` so a consuming app (catodemy's model picker, s-grade's registry)
    | can build its own rows from the shared list. `key` in particular is a
    | STABLE app-side identifier: user model selections and
    | `assistant.default_model_key` reference it, so renaming one is a data
    | migration, not an edit.
    |
    | CAPABILITY WARNING: the chat default and the V4 entries are TEXT-ONLY
    | here — they declare no `vision` capability (V4.1 Flash 1017 takes images
    | on paper, but its cheap hosts refuse them), which is precisely why the
    | chat default and the vision default are two different models below.
    | Never route an image at `chat.model`; route it at `vision.model`, a PDF
    | at `documents.model`, and an audio file at `documents.audio_model` (or
    | the `transcription` lane for lecture recordings).
    |
    | DATED IDS: most entries route on an undated alias, but DeepSeek, Qwen and
    | Google publish some builds only under a dated id
    | (`deepseek-v4.1-flash-1017`, `qwen3.8-max-0902`). Those are the vendor's
    | own product ids on OpenRouter — a DIFFERENT model from the undated
    | `deepseek/deepseek-v4.1-flash`, which still resolves to the September
    | build at a higher price —
    | not the `canonical_slug` pin this file warns against elsewhere. Pin them
    | deliberately; the `~vendor/...-latest` auto-redirect aliases are NOT used,
    | because the fleet's default must never change build, quality or price
    | without a review.
    |
    */

    'catalog' => [
        'provider' => 'openrouter',
        'source' => 'config',
        'table' => 'ai_models',

        // The kit's config is DEEP merged into the app's, so `models` merges
        // BY KEY: an app declaring one extra model keeps the fleet's, which is
        // the point. That also means it cannot REMOVE a shipped model, since a
        // recursive merge has no way to express a deletion. Set this to true
        // to own the whole menu — the app's `models` then replace the shipped
        // ones outright instead of merging with them.
        'replace_shipped_models' => false,
        'cheapest' => 'deepseek/deepseek-v4.1-flash-1017',
        'smartest' => 'openai/gpt-5.6-terra',
        'models' => [

            // The fleet's chat AND authoring default (DECISIONS.md #31). The
            // `deepseek-fast` key MOVED here from the 0731 row below, exactly as
            // it moved from the undated V4 Flash to 0731 under #28: the key is
            // "the fast DeepSeek the fleet defaults to", so stored selections and
            // `assistant.default_model_key` follow the default instead of being
            // stranded on the build it replaced.
            //
            // `provider_max_price` is LOAD-BEARING, not hygiene: 50+ upstreams
            // serve this id from $0.02/$0.20 to $0.60/$2.40, and unpinned
            // OpenRouter routed the benchmark to a $0.10/$0.50 host — the saving
            // vanished. 0.05/0.30 admits the $0.02/$0.20 and $0.045/$0.25 hosts.
            // The cap rides the WHOLE request, fallbacks included (ModelRouting);
            // both fallbacks keep hosts under it (0731 at $0.046/$0.27 and
            // $0.048/$0.14, GLM 5.3 Flash at $0.036-0.042), read 2026-12-03.
            //
            // The model takes image input, but its cheap hosts do NOT accept
            // images, so the kit declares it TEXT-ONLY like every V4 row: an
            // image still goes to `vision.model`.
            'deepseek/deepseek-v4.1-flash-1017' => [
                'key' => 'deepseek-fast',
                'canonical_slug' => 'deepseek/deepseek-v4.1-flash-20261017',
                'label' => 'DeepSeek V4.1 Flash 1017',
                'company' => 'DeepSeek',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'medium',
                'input_usd_per_million' => 0.02,
                'output_usd_per_million' => 0.20,
                'cache_read_usd_per_million' => 0.001,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => ['recommended', 'cheapest'],
                'fallbacks' => ['deepseek/deepseek-v4-flash-0731', 'z-ai/glm-5.3-flash'],
                'provider_max_price' => ['prompt' => 0.05, 'completion' => 0.30],
                'sort_order' => 10,
            ],

            // The previous default (#28), kept as a pickable model and as the
            // new default's first fallback. New key — `deepseek-fast` moved to
            // 1017 above. Its list price rose from $0.04/$0.08 (2026-09-13) to
            // $0.13/$0.23 (re-read 2026-12-03); the cap still admits its
            // cheapest hosts ($0.046-0.07 in, $0.14-0.18 out).
            'deepseek/deepseek-v4-flash-0731' => [
                'key' => 'deepseek-fast-0731',
                'canonical_slug' => 'deepseek/deepseek-v4-flash-20260731',
                'label' => 'DeepSeek V4 Flash 0731',
                'company' => 'DeepSeek',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'medium',
                'input_usd_per_million' => 0.13,
                'output_usd_per_million' => 0.23,
                'cache_read_usd_per_million' => 0.125,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => ['z-ai/glm-5.3-flash', 'deepseek/deepseek-v4-pro-0813'],
                'provider_max_price' => ['prompt' => 0.10, 'completion' => 0.20],
                'sort_order' => 15,
            ],

            'qwen/qwen3.8-flash' => [
                'key' => 'qwen-fast',
                'canonical_slug' => 'qwen/qwen3.8-flash-20260826',
                'label' => 'Qwen3.8 Flash',
                'company' => 'Qwen',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'medium',
                'input_usd_per_million' => 0.15,
                'output_usd_per_million' => 0.47,
                'cache_read_usd_per_million' => 0.016,
                'context_length' => 1000000,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 20,
            ],

            'z-ai/glm-5.3-flash' => [
                'key' => 'glm-fast',
                'canonical_slug' => 'z-ai/glm-5.3-flash-20260826',
                'label' => 'GLM 5.3 Flash',
                'company' => 'Z.ai',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'medium',
                // Re-read 2026-09-13 PM: this row DOUBLED from $0.075/$0.25
                // within the same day it was first written. Re-read the live
                // rates before trusting any price in this file.
                'input_usd_per_million' => 0.15,
                'output_usd_per_million' => 0.5,
                'cache_read_usd_per_million' => 0.03,
                'context_length' => 1310720,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => ['deepseek/deepseek-v4-flash-0731'],
                'provider_max_price' => null,
                'sort_order' => 30,
            ],

            'deepseek/deepseek-v4.1-flash' => [
                'key' => 'deepseek-balanced',
                'canonical_slug' => 'deepseek/deepseek-v4.1-flash-20260910',
                'label' => 'DeepSeek V4.1 Flash',
                'company' => 'DeepSeek',
                'variant' => 'balanced',
                'tier' => 'fast',
                'effort' => 'medium',
                'input_usd_per_million' => 0.15,
                'output_usd_per_million' => 0.6,
                'cache_read_usd_per_million' => 0.003,
                'context_length' => 1048576,
                // The ONLY DeepSeek row that can see: V4.1 Flash is the first
                // built on the company's Causal Encoder-Decoder architecture and
                // takes image input, which neither the V4 Flash default nor V4
                // Pro does. That is the reason it earns a slot beside them
                // rather than replacing one.
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => ['deepseek/deepseek-v4-flash-0731'],
                'provider_max_price' => null,
                'sort_order' => 40,
            ],

            'openai/gpt-5.6-luna' => [
                'key' => 'gpt-fast',
                'canonical_slug' => 'openai/gpt-5.6-luna-20260709',
                'label' => 'GPT-5.6 Luna',
                'company' => 'OpenAI',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'medium',
                'input_usd_per_million' => 0.2,
                'output_usd_per_million' => 1.2,
                'cache_read_usd_per_million' => 0.02,
                'context_length' => 1050000,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 50,
            ],

            'minimax/minimax-m3' => [
                'key' => 'minimax-fast',
                'canonical_slug' => 'minimax/minimax-m3-20260531',
                'label' => 'MiniMax M3',
                'company' => 'MiniMax',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'medium',
                'input_usd_per_million' => 0.3,
                'output_usd_per_million' => 1.2,
                'cache_read_usd_per_million' => 0.06,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 60,
            ],

            'google/gemini-3.5-flash-lite' => [
                'key' => 'gemini-lite',
                'canonical_slug' => 'google/gemini-3.5-flash-lite-20260721',
                'label' => 'Gemini 3.5 Flash Lite',
                'company' => 'Google',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'low',
                'input_usd_per_million' => 0.3,
                'output_usd_per_million' => 2.5,
                'cache_read_usd_per_million' => 0.03,
                'context_length' => 1048576,
                // `audio`/`file` read from the live API 2026-12-03 (it is the
                // documents lane's audio fallback, so it must declare them).
                'capabilities' => ['tools', 'vision', 'audio', 'file', 'reasoning', 'structured_outputs'],
                // Also carries `vision`/`document`: it is the fallback of
                // `google/gemini-3.1-flash-lite` below and the documents lane's
                // AUDIO fallback, so it must be a catalog entry those tasks can
                // resolve.
                'tasks' => ['chat', 'mcq', 'summary', 'vision', 'document'],
                'tags' => [],
                'fallbacks' => ['google/gemini-3.1-flash-lite'],
                'provider_max_price' => null,
                'sort_order' => 70,
            ],

            'deepseek/deepseek-v4-pro-0813' => [
                'key' => 'deepseek-pro',
                'canonical_slug' => 'deepseek/deepseek-v4-pro-20260813',
                'label' => 'DeepSeek V4 Pro 0813',
                'company' => 'DeepSeek',
                'variant' => 'pro',
                'tier' => 'smart',
                'effort' => 'medium',
                // Re-read 2026-12-03: was $0.579/$1.738 on 2026-09-13.
                'input_usd_per_million' => 0.2741,
                'output_usd_per_million' => 4.4,
                'cache_read_usd_per_million' => 0.27,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'reasoning', 'structured_outputs'],
                // The `authoring` default until DECISIONS.md #31 moved that lane
                // to V4.1 Flash 1017; stays in the menu as a pickable model and
                // as an app's explicit AI_KIT_AUTHORING_MODEL if it wants depth.
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => ['deepseek/deepseek-v4-flash-0731'],
                'provider_max_price' => null,
                'sort_order' => 80,
            ],

            'google/gemini-3.8-flash' => [
                'key' => 'gemini-fast',
                'canonical_slug' => 'google/gemini-3.8-flash-20260902',
                'label' => 'Gemini 3.8 Flash',
                'company' => 'Google',
                'variant' => 'balanced',
                'tier' => 'balanced',
                'effort' => 'medium',
                'input_usd_per_million' => 0.75,
                'output_usd_per_million' => 3.75,
                'cache_read_usd_per_million' => 0.075,
                'context_length' => 1048576,
                // `audio` verified 2026-10-15: it is the transcription lane's
                // words model (DECISIONS.md #30).
                'capabilities' => ['tools', 'vision', 'audio', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 90,
            ],

            'z-ai/glm-5.3' => [
                'key' => 'glm-balanced',
                'canonical_slug' => 'z-ai/glm-5.3-20260816',
                'label' => 'GLM 5.3',
                'company' => 'Z.ai',
                'variant' => 'balanced',
                'tier' => 'balanced',
                'effort' => 'medium',
                'input_usd_per_million' => 1.092,
                'output_usd_per_million' => 3.432,
                'cache_read_usd_per_million' => 0.2028,
                'context_length' => 1310720,
                'capabilities' => ['tools', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 100,
            ],

            'x-ai/grok-4.6' => [
                'key' => 'grok-balanced',
                'canonical_slug' => 'x-ai/grok-4.6-20260810',
                'label' => 'Grok 4.6',
                'company' => 'xAI',
                'variant' => 'balanced',
                'tier' => 'balanced',
                'effort' => 'medium',
                'input_usd_per_million' => 2.0,
                'output_usd_per_million' => 6.0,
                'cache_read_usd_per_million' => 0.5,
                'context_length' => 500000,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 110,
            ],

            'qwen/qwen3.8-max-0902' => [
                'key' => 'qwen-pro',
                'canonical_slug' => 'qwen/qwen3.8-max-20260902',
                'label' => 'Qwen3.8 Max',
                'company' => 'Qwen',
                'variant' => 'pro',
                'tier' => 'smart',
                'effort' => 'medium',
                'input_usd_per_million' => 2.0,
                'output_usd_per_million' => 6.0,
                'cache_read_usd_per_million' => 0.25,
                'context_length' => 1000000,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 120,
            ],

            'anthropic/claude-sonnet-5' => [
                'key' => 'claude-balanced',
                'canonical_slug' => 'anthropic/claude-sonnet-5-20260630',
                'label' => 'Claude Sonnet 5',
                'company' => 'Anthropic',
                'variant' => 'balanced',
                'tier' => 'balanced',
                'effort' => 'medium',
                'input_usd_per_million' => 2.0,
                'output_usd_per_million' => 10.0,
                'cache_read_usd_per_million' => 0.2,
                'context_length' => 1000000,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 130,
            ],

            'google/gemini-3.1-pro-preview' => [
                'key' => 'gemini-pro',
                'canonical_slug' => 'google/gemini-3.1-pro-preview-20260219',
                'label' => 'Gemini 3.1 Pro',
                'company' => 'Google',
                'variant' => 'pro',
                'tier' => 'smart',
                'effort' => 'medium',
                'input_usd_per_million' => 2.0,
                'output_usd_per_million' => 12.0,
                'cache_read_usd_per_million' => 0.2,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => [],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 140,
            ],

            'openai/gpt-5.6-terra' => [
                'key' => 'gpt-pro',
                'canonical_slug' => 'openai/gpt-5.6-terra-20260709',
                'label' => 'GPT-5.6 Terra',
                'company' => 'OpenAI',
                'variant' => 'pro',
                'tier' => 'smart',
                'effort' => 'medium',
                'input_usd_per_million' => 2.0,
                'output_usd_per_million' => 12.0,
                'cache_read_usd_per_million' => 0.2,
                'context_length' => 1050000,
                'capabilities' => ['tools', 'vision', 'reasoning', 'structured_outputs'],
                'tasks' => ['chat', 'mcq', 'summary'],
                'tags' => ['smartest'],
                'fallbacks' => [],
                'provider_max_price' => null,
                'sort_order' => 150,
            ],

            'google/gemini-3.1-flash-lite' => [
                'key' => 'gemini-vision',
                'canonical_slug' => 'google/gemini-3.1-flash-lite-20260507',
                'label' => 'Gemini 3.1 Flash Lite',
                'company' => 'Google',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'low',
                'input_usd_per_million' => 0.25,
                'output_usd_per_million' => 1.5,
                'cache_read_usd_per_million' => 0.025,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'vision', 'audio', 'file', 'reasoning', 'structured_outputs'],
                // NOT offered for `chat`: this is the eyes/ears lane, chosen on
                // transcription fidelity rather than conversation quality, and
                // it must not appear in the user-facing picker. Since #31 it is
                // the vision + documents FALLBACK and the documents lane's AUDIO
                // model (Muse Ember, the new eyes, is worse at Arabic speech).
                'tasks' => ['vision', 'document'],
                'tags' => [],
                'fallbacks' => ['google/gemini-3.5-flash-lite'],
                'provider_max_price' => null,
                'sort_order' => 200,
            ],

            // The fleet's eyes since DECISIONS.md #31: the `vision` and
            // `documents` default (images, scanned/native PDFs). NOT audio — the
            // documents lane routes audio to `documents.audio_model` (Gemini),
            // because Muse measured clearly worse at Arabic speech. It does
            // accept audio input, so `audio` stays a truthful capability.
            //
            // No catalog `fallbacks` ON PURPOSE: the price cap rides the whole
            // request (ModelRouting), and at $0.10/$0.50 it would price out
            // every Gemini host anyway. The fallback is the lane's caller-side
            // retry onto `vision.fallback_model` / `documents.fallback_model`
            // (gemini-3.1-flash-lite), a separate request under Gemini's own
            // routing. The cap equals the list price: two hosts serve it
            // (Meta, Google Vertex), both at list, so it only guards against a
            // future pricier upstream.
            'meta/muse-ember' => [
                'key' => 'muse-vision',
                'canonical_slug' => 'meta/muse-ember-20261109',
                'label' => 'Muse Ember',
                'company' => 'Meta',
                'variant' => 'fast',
                'tier' => 'fast',
                'effort' => 'low',
                'input_usd_per_million' => 0.10,
                'output_usd_per_million' => 0.50,
                'cache_read_usd_per_million' => 0.004,
                'context_length' => 1048576,
                'capabilities' => ['tools', 'vision', 'audio', 'file', 'reasoning', 'structured_outputs'],
                // Eyes lane only, like the Gemini row above: never in the chat picker.
                'tasks' => ['vision', 'document'],
                'tags' => ['recommended', 'cheapest_vision'],
                'fallbacks' => [],
                'provider_max_price' => ['prompt' => 0.10, 'completion' => 0.50],
                'sort_order' => 190,
            ],
        ],

        /*
        | Retrieval models (DECISIONS.md #29) — the slugs the
        | `embeddings` and `rerank` lanes may point at. A SEPARATE registry
        | from `models` above on purpose: that list is the user-facing chat
        | menu (synced into apps' `ai_models`, priced as ×N of the default,
        | one `recommended` per task) and nobody picks a reranker in a chat.
        | Merges by slug like `models`, so an app may add an entry.
        |
        |   kind                  embeddings | rerank
        |   dimensions            native vector length (embeddings)
        |   matryoshka            a prefix of the vector is itself an embedding,
        |                         so the driver may truncate + re-normalise
        |   dimensions_parameter  the provider honours a `dimensions` request
        |                         field for this slug (otherwise the driver
        |                         truncates locally when `matryoshka`)
        |   query_instruction     prefix for QUERIES only (instruction-tuned
        |                         embedders); the lane's own key overrides it
        |   max_input_tokens      per input text (embeddings) / per document +
        |                         query (rerank)
        |   *_usd_*               never a price (#26c — spend is what the
        |                         provider reports per call); the rerank
        |                         rates feed only the per-search ceiling
        |
        | Prices: the public OpenRouter listing on 2026-10-15 (embeddings,
        | MEASURED); rerank per-1k-search figures are the vendors' published
        | rates (the listing exposes none). `dimensions_parameter` is set only
        | where the upstream API is known to honour it (OpenAI); the rest fall
        | back to local Matryoshka truncation, which is valid for all four.
        */
        'retrieval_models' => [
            'openai/text-embedding-3-small' => [
                'kind' => 'embeddings',
                'label' => 'OpenAI text-embedding-3-small',
                'dimensions' => 1536,
                'matryoshka' => true,
                'dimensions_parameter' => true,
                'max_input_tokens' => 8192,
                'input_usd_per_million' => 0.02,
            ],
            'openai/text-embedding-3-large' => [
                'kind' => 'embeddings',
                'label' => 'OpenAI text-embedding-3-large',
                'dimensions' => 3072,
                'matryoshka' => true,
                'dimensions_parameter' => true,
                'max_input_tokens' => 8192,
                'input_usd_per_million' => 0.13,
            ],
            'qwen/qwen3-embedding-8b' => [
                'kind' => 'embeddings',
                'label' => 'Qwen3 Embedding 8B',
                'dimensions' => 4096,
                'matryoshka' => true,
                'dimensions_parameter' => false,
                'query_instruction' => "Instruct: Given a web search query, retrieve relevant passages that answer the query\nQuery: ",
                'max_input_tokens' => 32768,
                'input_usd_per_million' => 0.01,
            ],
            'google/gemini-embedding-001' => [
                'kind' => 'embeddings',
                'label' => 'Gemini Embedding 001',
                'dimensions' => 3072,
                'matryoshka' => true,
                'dimensions_parameter' => false,
                'max_input_tokens' => 2048,
                'input_usd_per_million' => 0.15,
            ],
            'cohere/rerank-v3.5' => [
                'kind' => 'rerank',
                'label' => 'Cohere Rerank 3.5',
                'max_input_tokens' => 4096,
                'usd_per_thousand_searches' => 1.0,
            ],
            'cohere/rerank-4-fast' => [
                'kind' => 'rerank',
                'label' => 'Cohere Rerank 4 Fast',
                'max_input_tokens' => 32768,
                'usd_per_thousand_searches' => 2.0,
            ],
            'cohere/rerank-4-pro' => [
                'kind' => 'rerank',
                'label' => 'Cohere Rerank 4 Pro',
                'max_input_tokens' => 32768,
                'usd_per_thousand_searches' => 2.5,
            ],
            // Candidates for the reranker eval (#29a), listed on OpenRouter
            // 2026-10-15. Voyage bills tokens (query × documents + documents)
            // at the vendor's published rate; Qwen's price is not published
            // there, so the per-search ceiling cannot cap it.
            'voyageai/rerank-2.5-lite' => [
                'kind' => 'rerank',
                'label' => 'Voyage rerank-2.5-lite',
                'max_input_tokens' => 32000,
                'usd_per_million_tokens' => 0.02,
            ],
            'qwen/qwen3-reranker-8b' => [
                'kind' => 'rerank',
                'label' => 'Qwen3 Reranker 8B',
                'max_input_tokens' => 40960,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat
    |--------------------------------------------------------------------------
    |
    | The shared DEFAULT chat model for the fleet (DECISIONS.md #26, which
    | supersedes #21). Every app inherits this slug and this effort; an app
    | overrides only through AI_KIT_CHAT_MODEL or its own published config —
    | NOT through a database row. uqucc's `AiSettings->chat_model` row was the
    | reason a config change could look applied and change nothing, and #26
    | deletes it.
    |
    | The slug is PINNED by owner ruling: `deepseek/deepseek-v4.1-flash-1017`
    | (DECISIONS.md #31, 2026-12-03), DeepSeek's dated Oct-17 V4.1 Flash
    | snapshot. It is the fleet's main chat brain — reasoning + tools +
    | structured outputs, 1.05M context — at $0.02/$0.20 per M ($0.001 cached
    | read), on the catalog entry's `provider_max_price` of 0.05/0.30. That cap
    | is part of the decision: unpinned, OpenRouter routed the benchmark to a
    | $0.10/$0.50 host and the saving vanished.
    |
    | Lineage of this pin:
    |
    |                          $/M in   $/M out   ctx
    |   v4-flash (0423)         0.0476   0.0952   1.05M   #26
    |   v4-flash-0731           0.04     0.08     1.31M   #28 (2026-09-13 rates;
    |                           0.13     0.23     1.05M        2026-12-03 rates)
    |   v4.1-flash-1017         0.02     0.20     1.05M   #31  <- now
    |
    | The 0731 build's list rate tripled on input after #28 measured it. #31
    | benchmarked real prod cases (2026-12-03, owner-approved); the same model
    | also took the `authoring` lane — see there. Fallbacks: 0731, then GLM
    | 5.3 Flash; both keep hosts under the cap. Ruling #20's objection (no
    | usable "low" effort, "high" crawls) was re-measured on 2026-08-24 and no
    | longer holds.
    |
    | `reasoning_effort` is 'medium' — the owner's "mid reasoning" call. It
    | is shared because thinking quality is what makes the assistant usable
    | for real students, not a per-app taste. Effort barely moves latency on
    | this model, so there is no speed argument for dropping to 'low'.
    |
    | This model is TEXT-ONLY in the kit (its cheap hosts refuse images).
    | Anything with an image goes to `vision.model`.
    |
    | `max_steps` is the recommended step budget for a chat agent — read it
    | through `Saad\AiKit\Agents\StepBudget::default()` from the agent's
    | `maxSteps()`. A step is one model invocation; the LAST step is always
    | sent without tools plus the answer-now nudge (`gateway.final_step`), so
    | the budget is "tool rounds + 1" and a turn can never end on an
    | unexecuted tool call. 12 leaves ~11 tool rounds, above what any
    | observed teacher request needed while still bounding a runaway loop.
    |
    | `wrap_up` is the step guard's guaranteed final answer (StepGuard):
    | `on_exhaustion` appends a tool-less answer-now completion when the
    | final step STILL ended in tool calls (withholding off); `on_blank_final`
    | does the same when a step that followed tool results (or a stripped
    | markup leak) came back with empty text — the "it narrated, then went
    | silent" thread. Either runs INSIDE the same step, so the persisted
    | assistant message carries the answer and the wrap-up's cost is recorded
    | like any other invocation. `instruction` is the nudge sent to the model
    | — null uses `gateway.final_step.message`; a literal string or a lang
    | key overrides it; `WrapUpInstruction::using()` is the closure seam.
    |
    | `reasoning_on_tool_steps` — when false, the `reasoning` request field
    | is dropped on steps that follow tool results, for benchmarking the
    | "reasoning off for agentic turns" advice on the DeepSeek card. The
    | default keeps today's behaviour (ruling #26a: effort is not dialled
    | down by the kit).
    |
    */

    /*
    | Tool names: ClassifiedTool and AskUser are called by the snake_case of
    | their class basename (`Saad\\AiKit\\Agents\\ToolName`), the name every
    | app's prompts use. false keeps the PascalCase basename. Either way the
    | step loop resolves a name written in the other case when exactly one
    | offered tool folds onto it (DECISIONS #33).
    */
    'tools' => [
        'canonical_names' => true,
    ],

    'chat' => [
        'model' => env('AI_KIT_CHAT_MODEL', 'deepseek/deepseek-v4.1-flash-1017'),
        'reasoning_effort' => env('AI_KIT_CHAT_REASONING_EFFORT', 'medium'),
        'max_steps' => (int) env('AI_KIT_CHAT_MAX_STEPS', 12),
        'reasoning_on_tool_steps' => true,
        'wrap_up' => [
            'on_exhaustion' => true,
            'on_blank_final' => true,
            'instruction' => null,
        ],
        'reply' => [
            'final_step_only' => true,
        ],
        'tool_errors' => [
            'enabled' => true,
            'unknown_tools' => true,
            'handler_exceptions' => true,
            'expose' => [
                InvalidArgumentException::class,
                DomainException::class,
                UnexpectedValueException::class,
            ],
            'propagate' => [],
        ],
        'reply_checks' => [
            'enabled' => true,
            'defaults' => [
                AnnouncedActionCheck::class,
            ],
            'announced_action' => [
                'max_chars' => 600,
                'instruction' => 'قلتَ إنك ستقوم بإجراء الآن لكنك لم تستدعِ أي أداة، فلم يحدث شيء. إمّا أن تستدعي الأداة المناسبة الآن، أو أن تجيب مباشرةً دون أن تَعِد بشيء لم تفعله. '
                    .'You said you would do something now but called no tool, so nothing happened. Either call the right tool now, or answer directly without promising an action you have not taken.',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Vision
    |--------------------------------------------------------------------------
    |
    | The shared DEFAULT vision model for the fleet (DECISIONS.md #26b) — the
    | "eyes only" pass that turns an image (a poster, a screenshot, a scanned
    | transcript) into text or structured JSON. It is a SEPARATE decision from
    | chat on purpose: the chat default is text-only, and vision work is
    | bursty, cheap-per-call and quality-sensitive in Arabic.
    |
    | Pinned to `meta/muse-ember` (DECISIONS.md #31, 2026-12-03), which is
    | ALSO the `documents` model below — one pair of eyes for the whole fleet.
    | It supersedes #28's `google/gemini-3.1-flash-lite`, which becomes the
    | fallback for both lanes.
    |
    | Measured 2026-12-03 on real prod inputs — 5 student photos and 5 Arabic
    | PDF pages, each clean AND synthetically degraded (rotated, blurred,
    | noisy, JPEG q45), two reps — Arabic-word agreement against ground truth:
    |
    |   meta/muse-ember          0.94-0.99   $0.10/$0.50   <- now
    |   gemini-3.1-flash-lite    0.89-0.99   $0.25/$1.50   <- was, now fallback
    |
    | Muse is ~25-35% cheaper per image (it spends more tokens than its rate
    | suggests, so not the full 60%). On native PDF input it also read text
    | INSIDE images — logos, a book cover — that Gemini skipped. Its one loss
    | is EARS: Arabic speech transcription was clearly worse, so it is not the
    | audio model (see Documents).
    |
    | The #28 measurement that put Gemini here (2026-09-13, one degraded Arabic
    | lecture scan, three reps — character similarity / facts recovered /
    | latency) still explains the rest of the field:
    |
    |   gemini-3.1-flash-lite   98.0 98.3 98.1 %   10/10 every rep   2.3-3.2 s  <- #28
    |   gemini-2.5-flash        92.1 93.7 94.6 %    9-10/10          3.9-4.4 s
    |   qwen3.8-flash           93.8 87.8 90.1 %   10/10             4.8-8.3 s
    |   gemini-2.5-flash-lite   83.0 83.0 83.2 %    9/10             3.2-4.5 s  <- was
    |   gemini-3.5-flash-lite   98.2 71.8 74.8 %    9-10/10          5.1-7.1 s
    |   gemini-3.8-flash        70.1 %  (ran away to the token cap)  19.3 s
    |   glm-5.3-flash            0.0 %  (looped to the token cap)    29.1 s
    |
    | `fallback_model` is `google/gemini-3.1-flash-lite` — the previous pin,
    | retried when the primary errors or returns unusable output twice in a
    | row. A caller-side retry, not a catalog `fallbacks` chain: Muse's price
    | cap rides its whole request and would price every Gemini host out.
    |
    */

    'vision' => [
        'model' => env('AI_KIT_VISION_MODEL', 'meta/muse-ember'),
        'fallback_model' => env('AI_KIT_VISION_FALLBACK_MODEL', 'google/gemini-3.1-flash-lite'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Documents (native file + audio)
    |--------------------------------------------------------------------------
    |
    | The fleet's lane for work the provider reads FROM A FILE rather than from
    | text we extracted first: a scanned PDF read natively (no per-page OCR
    | fee), a voice note heard, a long document summarized or translated
    | whole. It is a THIRD decision beside chat and vision because it has a
    | hard capability floor the other two do not — the model must accept
    | `file` input (and the audio pair, `audio`).
    |
    | `model` / `fallback_model` are the same pair as `vision`, for the same
    | measured reason (DECISIONS.md #31): `meta/muse-ember`, falling back to
    | `google/gemini-3.1-flash-lite`. On native PDF input Muse also read the
    | text inside embedded images that Gemini skipped.
    |
    | AUDIO is split off into `audio_model` / `audio_fallback_model`, because
    | the eyes and the ears stopped being one model: Muse measured clearly
    | worse at Arabic speech, so audio stays on the pair #28 chose
    | (`google/gemini-3.1-flash-lite`, then `google/gemini-3.5-flash-lite`).
    | Read them through `Catalog::documentsAudioModel()` /
    | `documentsAudioFallbackModel()` for anything the provider must HEAR — a
    | voice note, an audio attachment. Lecture transcripts have their own
    | lane (`transcription`, #30). Never send audio at `documents.model`.
    |
    | A fallback is what a caller retries onto when the primary errors OR
    | returns unusable output twice in a row — so a transient miss costs a
    | retry, not the job.
    |
    */

    'documents' => [
        'model' => env('AI_KIT_DOCUMENTS_MODEL', 'meta/muse-ember'),
        'fallback_model' => env('AI_KIT_DOCUMENTS_FALLBACK_MODEL', 'google/gemini-3.1-flash-lite'),
        'audio_model' => env('AI_KIT_DOCUMENTS_AUDIO_MODEL', 'google/gemini-3.1-flash-lite'),
        'audio_fallback_model' => env('AI_KIT_DOCUMENTS_AUDIO_FALLBACK_MODEL', 'google/gemini-3.5-flash-lite'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Transcription (speech → timestamped text)
    |--------------------------------------------------------------------------
    |
    | Lecture recordings turned into searchable, timestamped transcripts
    | (DECISIONS.md #30). It is its OWN lane, split out of `documents`, because
    | one audio-input model asked for text AND timestamps does both badly, and
    | because the measured best ears are not the measured best eyes:
    |
    |  - `model` / `fallback_model` write the WORDS: a free-text verbatim
    |    transcript (dialect kept, English terms in Latin script). No JSON, no
    |    timestamps — asking a Gemini for segment times is what made them drift.
    |  - `timing_model` / `timing_fallback_model` supply only the CLOCK: a
    |    speech-to-text model on OpenRouter's /audio/transcriptions endpoint
    |    with word-level timestamps (`verbose_json`). The caller aligns the
    |    words onto those times; the ASR's own wording is a last resort.
    |
    | Measured 2026-10-15 on six 5-minute Saudi-dialect programming-lecture
    | clips (Java + Python, 2025 and 2026 recordings, one noisy), a listening
    | judge (gemini-4-argon, three shuffled runs) scoring 0-10, timing against
    | local Whisper word times:
    |
    |   words                      overall  english-terms   $/audio-hour
    |   gemini-3.1-pro-preview       9.4        9.8            0.69
    |   gemini-3.5-flash             9.1        9.2            0.42
    |   gemini-3.8-flash             8.8        8.8            0.13   <- model
    |   gemini-3.1-flash-lite        7.8        6.4            0.07   <- fallback
    |   (old JSON-segment prompt)    5.6        1.8            0.12
    |
    |   clock (aligned)    median |start err|  >2 s   $/audio-hour
    |   scribe-v2               0.33 s          3.5%      0.11   <- timing
    |   nova-3                  0.29 s          2.6%      0.26   <- timing fallback
    |   whisper-large-v3-turbo  0.34 s         10.3%      0.01   (hallucinates on noise)
    |   Gemini's own segment times (600 s window)  45 s  86%
    |
    */

    'transcription' => [
        'model' => env('AI_KIT_TRANSCRIPTION_MODEL', 'google/gemini-3.8-flash'),
        'fallback_model' => env('AI_KIT_TRANSCRIPTION_FALLBACK_MODEL', 'google/gemini-3.1-flash-lite'),
        'timing_model' => env('AI_KIT_TRANSCRIPTION_TIMING_MODEL', 'elevenlabs/scribe-v2'),
        'timing_fallback_model' => env('AI_KIT_TRANSCRIPTION_TIMING_FALLBACK_MODEL', 'deepgram/nova-3'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authoring
    |--------------------------------------------------------------------------
    |
    | The heavyweight lane for admin-triggered, review-gated drafting: writing
    | a page from a source document, proposing revisions, drafting a course
    | report's prose from real grade data. Rare, high-value, never on a
    | student's latency budget.
    |
    | Pinned to `deepseek/deepseek-v4.1-flash-1017` (DECISIONS.md #31,
    | 2026-12-03) — the same model as the chat default, but still its own
    | lane so the two can diverge again without touching callers. It
    | supersedes #28's `deepseek/deepseek-v4-pro-0813` on measured output, not
    | on the assumption that a "pro" model drafts better: on 3/3 real uqucc
    | daily-quiz prompts it produced correct, well-formed questions at ~$0.001
    | per draft against ~$0.048 with V4 Pro 0813 (~50x). GLM 5.3 Flash was
    | also clean; MiniMax M3.1 Flash and Qwen3.8 Flash leaked garbage tokens.
    | V4 Pro 0813 stays in the catalog as a pickable model, and an app that
    | wants the depth back sets AI_KIT_AUTHORING_MODEL to it.
    |
    */

    'authoring' => [
        'model' => env('AI_KIT_AUTHORING_MODEL', 'deepseek/deepseek-v4.1-flash-1017'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Embeddings (retrieval)
    |--------------------------------------------------------------------------
    |
    | DECISIONS.md #29. The fleet's embedding
    | model, bound to `Saad\AiKit\Rag\Embeddings\Embedder` by the `rag`
    | module. The default is catodemy's model at the time of the move —
    | `openai/text-embedding-3-small` @ 1536 — so adopting the lane changes
    | nothing; a different default ships only after an eval clears #28b's bar.
    |
    | `dimensions` is index DDL in every consuming app (a `vector(N)` column):
    | changing it, or the model, means re-embedding the corpus. Below the
    | model's native size the driver asks the provider for that size or
    | truncates a Matryoshka vector itself (see `catalog.retrieval_models`);
    | otherwise a size mismatch throws rather than corrupt an index.
    | `query_instruction` (null = the registry entry's) prefixes QUERIES only.
    | `driver`: `openrouter` | `fake` (deterministic, offline).
    |
    */

    'embeddings' => [
        'model' => env('AI_KIT_EMBEDDINGS_MODEL', 'openai/text-embedding-3-small'),
        'dimensions' => (int) env('AI_KIT_EMBEDDINGS_DIMENSIONS', 1536),
        'query_instruction' => env('AI_KIT_EMBEDDINGS_QUERY_INSTRUCTION'),
        'driver' => env('AI_KIT_EMBEDDINGS_DRIVER', 'openrouter'),
        'batch_size' => 100,
        'timeout_seconds' => 60,
        'attempts' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rerank (retrieval)
    |--------------------------------------------------------------------------
    |
    | DECISIONS.md #29. The cross-encoder that re-scores a search's top
    | candidates, bound to `Saad\AiKit\Rag\Rerank\Reranker`. `enabled` is
    | OFF: an app turns it on (AI_KIT_RERANK_ENABLED, or its own published
    | config) only once its eval shows a gain (#29a); while off, every request
    | comes back failed with reason `disabled`. Default model
    | `cohere/rerank-v3.5`: the cheaper of the two models MEASURED working on
    | OpenRouter's `/rerank` (2026-10-15, Arabic/English), Arabic among its
    | officially supported languages.
    |
    | `timeout_ms` is the TOTAL budget per request (one attempt, no retries —
    | it sits on a user's latency path). `max_usd_per_search` caps one
    | request (one query and its candidates) by its ESTIMATED cost from the
    | registry price (#29c); an exhausted daily BudgetGuard stops reranking
    | too. Past any of them the request comes back failed (`timeout`,
    | `budget`, …) and the caller keeps its own order. `top_n` null = score
    | every document. `driver`: `openrouter` | `fake` | `null` (keeps order).
    |
    */

    'rerank' => [
        'enabled' => (bool) env('AI_KIT_RERANK_ENABLED', false),
        'model' => env('AI_KIT_RERANK_MODEL', 'cohere/rerank-v3.5'),
        'driver' => env('AI_KIT_RERANK_DRIVER', 'openrouter'),
        'top_n' => null,
        'timeout_ms' => (int) env('AI_KIT_RERANK_TIMEOUT_MS', 800),
        'max_usd_per_search' => (float) env('AI_KIT_RERANK_MAX_USD_PER_SEARCH', 0.01),
    ],

    /*
    |--------------------------------------------------------------------------
    | RAG module
    |--------------------------------------------------------------------------
    |
    | `provider` is the laravel/ai provider whose `ai.providers.{name}.key`
    | and `.url` both retrieval drivers call (an app configures nothing new).
    | `record_budget` adds each call's provider-reported cost to the daily
    | BudgetGuard (needs the safety module) — retrieval spends the same key
    | the chat turns do.
    |
    */

    'rag' => [
        'provider' => 'openrouter',
        'record_budget' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Approvals
    |--------------------------------------------------------------------------
    |
    | One seam lives here — the DECIDED contract (DECISIONS.md #3), the
    | classified pause on laravel/ai's native `Approvable`: tools extend
    | `Classified\ClassifiedTool`, declare a server-derived Capability
    | (read / write+undoable / destructive), reads run free, undoable
    | writes execute immediately into the undo ledger, destructive calls
    | pause the turn and resume via `Classified\ResumeDecisions`;
    | `Classified\ApprovalCards` renders the cards and `Classified\AskUser`
    | rides the same pause for mid-turn questions.
    |
    | Executed writes claim exactly-once rows in `write_executions_table`,
    | so a resumed or replayed turn never runs the same write twice.
    |
    | The transitional propose → confirm → execute machinery was RETIRED in
    | v0.8.0; its `proposals_table`, `plan_cache_store`, `plan_ttl_seconds`
    | and `auto_approve` keys are gone with it.
    |
    */

    'approvals' => [
        'write_executions_table' => 'ai_write_executions',

        // Turn undo (opt-in): executed writes ledger their compensations in
        // `undo_table` and UndoTurn replays a whole turn in reverse. Keep
        // the undo endpoint OUTSIDE any credit gate — undo spends nothing.
        'undo' => false,
        'undo_table' => 'ai_undo_actions',
    ],

    /*
    |--------------------------------------------------------------------------
    | Attachments
    |--------------------------------------------------------------------------
    |
    | The extraction split: images route to the app's vision agent, PDFs
    | take the born-digital decision (a real text layer parses for free via
    | poppler; a scanned or garbled one routes to vision), OOXML/HTML/plain
    | formats parse locally. Text results are cached content-addressed
    | (sha-256 of the bytes + `version` — bump it when the extraction
    | strategy changes). Poppler is best-effort: a missing binary just
    | routes PDFs to vision.
    |
    */

    'attachments' => [
        'cache' => [
            'store' => env('AI_KIT_EXTRACTION_CACHE_STORE'),
            'version' => 'v1',
            'ttl_days' => (int) env('AI_KIT_EXTRACTION_CACHE_TTL_DAYS', 14),
        ],
        'pdf' => [
            'min_chars_per_page' => 80,
            'max_junk_ratio' => 0.10,
            'timeout' => 60,
            'pdftotext_binary' => env('AI_KIT_PDFTOTEXT_BINARY', 'pdftotext'),
            'pdfinfo_binary' => env('AI_KIT_PDFINFO_BINARY', 'pdfinfo'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Credits
    |--------------------------------------------------------------------------
    |
    | The cost → credits math and the turn-metering waivers. Margin applies
    | AT CONSUMPTION (never at sale) and conversion always rounds up, so a
    | charge can never fall below cost. `free_turn_max_cost_usd` is the
    | chit-chat waiver ceiling on RESOLVED USD cost (0 disables it). Wallet
    | policy — which wallets pay, resets, caps — stays in the app: bind the
    | CreditDebitor contract to use the CreditMeter.
    |
    */

    'credits' => [
        'margin' => (float) env('AI_KIT_CREDITS_MARGIN', 0.10),
        'credit_unit_usd' => (float) env('AI_KIT_CREDIT_UNIT_USD', 0.0004),
        'usd_to_sar' => 3.75,
        'free_turn_max_cost_usd' => (float) env('AI_KIT_FREE_TURN_MAX_COST_USD', 0.0006),
        'credits_per_message_estimate' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Interrupted spend
    |--------------------------------------------------------------------------
    |
    | A turn the user stops, or that fails, gets ONE usage row (status
    | `stopped` / `failed`, `usage.record_interrupted`) with the exact cost of
    | the steps it completed, and TurnUsageRecorded names the interruption.
    | A step the interruption cut off never received its `usage.cost`, yet
    | OpenRouter bills it: its generation is priced afterwards from
    | `GET /generation?id=` (the key of the laravel/ai provider named by
    | `provider`, whose driver must be `openrouter`) by the queued
    | ResolveInterruptedSpend — one attempt per `retry_delays_seconds`
    | entry, then it gives up with a warning — each priced generation
    | recorded on the daily budget (`record_budget`, keyed per generation
    | id), and the total reported ONCE as a `resolved` delta row +
    | InterruptedSpendResolved. A worker must drain `connection` / `queue`
    | (a `sync` connection is detected and skipped). `sync_window_seconds`
    | > 0 first tries inline at the end of a stopped turn (never a failed
    | one; each request capped by the time left) — off, because the stats
    | are rarely ready that soon and it holds the user's worker.
    | `resolve_interrupted` false skips the pricing entirely. The once-guard
    | lives in `cache_store` (null = the safety cache store).
    |
    */

    'spend' => [
        'resolve_interrupted' => true,
        'provider' => 'openrouter',
        'record_budget' => true,
        'retry_delays_seconds' => [5, 20, 60, 180, 300],
        'sync_window_seconds' => 0,
        'sync_backoff_ms' => [500, 1000, 1500, 3000],
        'request_timeout_seconds' => 3,
        'connection' => null,
        'queue' => null,
        'cache_store' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Safety
    |--------------------------------------------------------------------------
    |
    | Kill switch, daily budget and concurrency state live in this cache
    | store. Use a persistent shared store (redis, database) in production —
    | an engaged kill switch must survive restarts. The daily budget resets
    | at midnight in the given timezone (null = app timezone). A null
    | daily_usd_limit or max_concurrent_turns disables that gate; a
    | daily_usd_limit <= 0 reads as exhausted (an operator kill switch for
    | budget-gated surfaces). `enabled` and `features` back the default
    | config-driven SafetySettings — a feature missing from `features`
    | counts as enabled. Apps with an operator-editable settings store
    | rebind the SafetySettings contract instead of using these keys.
    | `record_spend_from_usage` feeds each metered turn's cost from the
    | usage module into the budget counter (requires the usage module).
    |
    */

    'safety' => [
        'cache_store' => env('AI_KIT_SAFETY_CACHE_STORE'),
        'enabled' => env('AI_KIT_AI_ENABLED', true),
        'features' => [
            // 'chat' => true,
        ],
        'daily_usd_limit' => env('AI_KIT_DAILY_USD_LIMIT') !== null
            ? (float) env('AI_KIT_DAILY_USD_LIMIT')
            : null,
        'timezone' => env('AI_KIT_BUDGET_TIMEZONE'),
        'record_spend_from_usage' => true,
        'max_concurrent_turns' => env('AI_KIT_MAX_CONCURRENT_TURNS') !== null
            ? (int) env('AI_KIT_MAX_CONCURRENT_TURNS')
            : 3,
        'turn_ttl_seconds' => (int) env('AI_KIT_TURN_TTL_SECONDS', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bench
    |--------------------------------------------------------------------------
    |
    | The scenario benchmark harness (`ai-kit:bench`). The app binds its own
    | `Saad\AiKit\Bench\TurnDriver` and lists its ScenarioProvider classes
    | here. Cost in reports is whatever the app's usage rows reported for
    | the turn — never a static-table estimate (DECISIONS.md #26c). The
    | narration patterns feed the NoNarration grader (apps extend the
    | lists); `tool_error_markers` feed ToolErrorsAtMost. The LLM judge is
    | off unless enabled — it spends real money.
    |
    */

    'bench' => [
        'providers' => [
            // App\Ai\Bench\StructureScenarios::class,
        ],
        'output_dir' => env('AI_KIT_BENCH_OUTPUT_DIR', 'ai-kit/bench'),
        'default_attempts' => 1,
        'narration_patterns' => [
            'ar' => ['دعني', 'دعوني', 'سأقوم', 'سأبدأ', 'لنبدأ', 'أولاً، دعني', 'أولا، دعني', 'خليني', 'سوف أقوم', 'سأتحقق أولاً'],
            'en' => ['Let me', 'I\'ll start by', 'I will start by', 'First, I', 'I will now', 'I\'m going to', 'I am going to', 'Now I\'ll', 'Now I will'],
        ],
        'narration_fails' => false,
        'tool_error_markers' => ['error', 'not permitted', 'failed', 'unauthorized', 'forbidden', 'exception', 'خطأ', 'غير مسموح', 'فشل'],
        'placeholder_patterns' => [
            '/\{[a-z_]*(url|link|id|name|href)[a-z_]*\}/iu',
            '/\[(link|url|رابط)\]/iu',
            '/https?:\/\/host\//i',
            '/https?:\/\/(www\.)?example\.(com|org|net)/i',
            '/<(id|url|link|name|activity_id|course_id)>/i',
            '/\{\{[^}]+\}\}/u',
        ],
        'provider_markup_patterns' => [
            '<｜DSML｜', '<|DSML|>', '<｜tool▁calls▁begin｜>', '<｜tool▁call▁begin｜>', '<｜tool▁sep｜>',
            '<｜begin▁of▁sentence｜>', '<｜end▁of▁sentence｜>', '<｜User｜>', '<｜Assistant｜>',
            '<tool_call>', '</tool_call>', '<|im_start|>', '<|im_end|>', '<think>', '</think>',
            '<|start_header_id|>', '<|eot_id|>', '[TOOL_CALLS]', '<function_calls>', '</function_calls>',
        ],
        'step_exhaustion_markers' => ['maximum number of steps'],
        'judge' => [
            'enabled' => env('AI_KIT_BENCH_JUDGE_ENABLED', false),
            'model' => env('AI_KIT_BENCH_JUDGE_MODEL'),
            'provider' => env('AI_KIT_BENCH_JUDGE_PROVIDER', 'openrouter'),
            'pass_at' => 4,
        ],
    ],

];
