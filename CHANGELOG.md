# Changelog

Releases are git tags on `main`. Earlier history is recorded per milestone in
[`docs/PLAN.md`](docs/PLAN.md); this file starts at 0.11.0 and is the log from here on.

## 0.18.0 — 2026-12-12

laravel/ai `~1.2.2` → **`~1.6.0`** (1.3.0 … 1.6.0; pinned per minor because the kit extends internal classes). Every vendor source the kit hooks was re-read and
the drift guard re-pinned on v1.6.0. **README › Upgrading to v0.18.0** lists what apps see.

**Changed (kept guarantees under the new vendor behaviour)**
- `ToolCallGuardLoop`: laravel/ai 1.4 wraps a throwing handler in `ToolExecutionException` and
  recovers inside the loop (raw message to the model, `report()`, control flow swallowed). The guard
  now overrides `failedToolResult()` — on the step path and the agent-as-tool streaming path — and
  the resume path's `executeTool()`: it unwraps (`ToolCallGuardLoop::unwrap()`), re-throws the
  `PROPAGATE` list (also with `tool_errors.enabled` false), masks per `tool_errors.expose`, flags
  `tool_error` and logs a warning instead of reporting. On an approval resume, control flow now
  re-raises with the guard off too (before, `tool_errors.enabled` / `handler_exceptions` false sent
  the resume through stock's catch, which swallowed a stop / kill / budget throw).
- Conversation titles: `RememberConversation` now prompts `ConversationTitleAgent`. `StampTurnStart`,
  `RecordTurnUsage` and `RecordInterruptedUsage` skip that agent (`ConversationTitle::isTitleAgent()`),
  so the title is still exactly one `conversation_title` row and never drains the turn's spend
  collector or consumes its flags.
- `EncryptedConversationStore::contentFor()` keeps 0.17's row content (stock 1.4.1 joins every
  step's text); `resumePausedRow()` re-mirrored on the 1.6 body.
- `ErrorCode::forException()`: a `StreamErrorException` with no error event — laravel/ai 1.6's
  stream that ended without a finish reason — is `provider_unavailable` (was `stream_error`).
- `ReasoningOpenRouterGateway::validateTextResponse()` hands an `error` body to stock, which now
  throws `RateLimitedException` / `ProviderOverloadedException` for an in-body 429 / overload code
  (failover-able); an empty body is still an `AiException`.
- `ReasoningOpenRouterGateway::withResolvedToolNames()` also renames `ToolInputStart`.

**Added**
- The gateway puts the usage frame it saw before an in-stream error on the `Error` event, so
  laravel/ai's `StepFailed::$usage` carries it; `ActiveRuns` keeps it per run and
  `RecordInterruptedUsage` adds those tokens to the `failed` / `stopped` row.
- `StreamTap::$usageChunk`; `ActiveRuns::addFailedStepUsage()` / `failedStepUsage()`.

**Not mapped (deliberately)**: `ToolInputStart` / `ToolInputDelta` / `ToolInputError` produce no
wire frame — the kit's frame vocabulary is unchanged.

## 0.17.0 — 2026-12-04

Reply hygiene for every consumer (catodemy AI audit 2026-12 §2.2, §2.5, §6; UQUCC and S Grade
requests). DECISIONS.md #32–#41. **Behaviour changes for apps that do not opt in are listed in
README › Upgrading to v0.17.0.**

**New wire event (the only one):**
- **`replace {text}`** — non-terminal, at most once per turn, after the last `delta` and before
  any `beforeDone` frame and `done`. Means "the reply is this text, not what streamed". Sent when
  an app's `rewriteReply()` changed the reply or the gateway retried the final step. **Older clients
  ignore unknown events, so `replace` is safe for them**: `done` then carries the same text as
  `reply`, and the stored assistant `content` is the replaced text. Text transformers (an echo
  guard, a markup-leak filter, a link guard) run on the `replace` text (through copies) and on the
  retried step's text (the live pipeline, flushed at the retry; `RestartsOnRetry` resets state).
  The retried step is BUFFERED and arrives at once after `StepRetried`; a retry that fails (429,
  stream error) or comes back blank is dropped and the original answer stands — no `replace` is
  ever empty, and a turn paused on an approval card never gets one. A retry that only calls tools
  (no text) keeps the streamed text as its lead-in and emits no `StepRetried`.
- `done` gains an optional `reply` key (only when `replace` was sent and the app's payload did not
  set it). JS: `ReplaceEvent`, `ReplacePayload`, `DonePayload.reply`; the timeline folds `replace`.

**Added**
- `Conversations\ReplyText` — the reply is the last step's text; `StreamResult::answer()`,
  `$stepTexts`, `$reply`, `$finalStepRetried`, `$assistantMessageId`.
- `Gateway\ToolCallGuardLoop` + `GuardedOpenRouterProvider` — unknown tools and throwing handlers
  become failed tool results (`chat.tool_errors`); flags `unknown_tool`, `tool_error`,
  `tool_name_repaired`.
- `Agents\ToolName`, `CanonicalToolName` — snake_case tool names, fold alias for other-case and
  paused calls, ambiguous folds logged with the colliding names.
- `Replies\ReplyCheck`, `ReplyChecks`, `TurnSoFar`, `AnnouncedActionCheck`, `Gateway\PromiseDetector`
  — one retry per invocation (`chat.reply_checks`); `Streaming\Events\StepRetried`; flags
  `reply_retried`, `reply_retry_dropped`. `Replies\ConfiguresReplyChecks` — an agent's own check
  list (`[]` turns the checks off for that agent).
- `StreamEventMapper::rewriteReply()`, `rememberedBy()`; `Streaming\RestartsOnRetry`;
  `EncryptedConversationStore::rewriteReply()`.
- Client-side failover hop (`gateway.failover.client_side`: enabled, `max_hops` 2, `backoff_ms`
  500); `ModelRouting::fallbacksFor()`.
- `Conversations\ReplaysUserWords`, `UserTurnReplay`, `UserPromptEnvelope::wrap(..., keep:)`,
  `UserPromptEnvelope::replayText()`, `conversations.replay_user_envelopes` (default true).
- `UsageEvent::record()` for non-agent calls; `Gateway\ConversationTitle` (title row, feature
  `conversation_title`, `conversations.title_model`); `TurnUsageRecorded::EMPTY`, `MAX_STEPS`
  (values of the row's `context.outcome`).
- `ClassifiedTool::ledgerActionType()` — the ledger's action type (an app subclass's own
  `actionType()` is untouched; QA H1).
- `UserPromptEnvelope::titleText()` — conversation titles come from the user's words, not a kit
  envelope's context (the title call and the vendor's fallback titles in the kit store). The words
  of a truncated envelope are recovered only from the envelope this job / request wrapped (a scoped
  container instance, cleared by every `wrap()`), and only for laravel/ai's exact cuts.
- `ReplyLanguage::forTurn()`, `ownWords()`, `hintFor()`.

**Changed**
- Stored assistant `content` = the last step's text (`chat.reply.final_step_only`, default true);
  `steps` keep every step's content and tool calls.
- ClassifiedTool / AskUser default names are snake_case (`tools.canonical_names`, default true);
  an app-declared `name()` wins.
- Usage rows of completed turns keep `status` `ok` and add `context.outcome` `empty` / `max_steps`.
- A tool that throws while an approval resumes is a failed tool result through the same expose
  policy (it used to leak the raw message); control-flow exceptions propagate.
- The tool-name fold is always on (also with `chat.tool_errors.enabled` false), and a folded call
  carries the resolved tool's name in every `tool` frame (renamed before the running frame),
  results and stored `tool_calls`.
- An agent run nested inside a resumed tool (a sub-agent on the same provider) runs with its own
  resume state.
- A failover hop past a breaker-open model does not back off (no request was made).
- `GuardedOpenRouterProvider::cheapestTextModel()` falls back to `ai-kit.chat.model`, not
  `anthropic/claude-haiku-4.5`.
- `ReplyLanguage::detect()` decides by the sentence FRAME — function words and request words per
  language — on the user's own words (code, URLs, quoted lines, «»/""/'' spans, a value after a line
  ending in ':' and a pasted multiple-choice question's Latin text excluded). Names and terms are
  neutral: "Explain chapter 3 of البرمجة 1" is `en`, «اشرح loop» is `ar`. A line framed in Arabic
  next to one framed in English is `ar` (Arabic the user wrote beside a paste). A tie, or Latin text
  with no English frame (Arabizi), is null — the account locale decides.
- `PromiseDetector`: a negation counts only in the clause that carries the promise ("Don't worry,
  I'll translate it now." is a promise); «إن شاء الله» / «بإذن الله» / «بعد قليل» / "if you don't
  mind" are neutral; a question just before the promise, a conditional or scheduled future («لما
  ترسل», "once you", "in the next lecture", «المحاضرة القادمة») and any staff member in the sentence
  (a hand-off: «سأخبر المدرس الآن», "I'll ask the instructor") make it not a promise; «سأنتظر» /
  «سأترك» / «سأساعدك» (without «الآن») are offers.
- `conversations.trace_retention_days` default 14 → 90 (DECISIONS #39, approved by the owner).
- `WordTimingClient` meters through `UsageEvent::record()` (same row shape).

## 0.16.0 — 2026-12-03

Model refresh (DECISIONS.md #31, ruled 2026-12-03 on a benchmark of real prod cases).
Transcription and embeddings are unchanged.

- **`chat`** and **`authoring`** default to `deepseek/deepseek-v4.1-flash-1017` (was
  `deepseek-v4-flash-0731` / `deepseek-v4-pro-0813`). New catalog entry: $0.02/$0.20 per M,
  `provider_max_price` **0.05/0.30** (unpinned, OpenRouter served it from a $0.10/$0.50
  host), fallbacks `deepseek-v4-flash-0731` → `z-ai/glm-5.3-flash`, text-only in the kit
  (its cheap hosts refuse images), tags `recommended` + `cheapest`. `catalog.cheapest`
  follows it. Authoring: 3/3 real daily-quiz drafts correct at ~$0.001 vs ~$0.048 on V4 Pro.
- **`vision`** and **`documents`** default to `meta/muse-ember` (new entry: $0.10/$0.50, text
  / image / video / file / audio input, cap = list price, `recommended` + `cheapest_vision`
  for `vision`/`document`), with `google/gemini-3.1-flash-lite` as the fallback of both
  (was `gemini-3.5-flash-lite`). Arabic-word agreement 0.94–0.99 vs 0.89–0.99, ~25–35%
  cheaper per image.
- **Documents audio stays on Gemini**: new `documents.audio_model` /
  `documents.audio_fallback_model` (`gemini-3.1-flash-lite` → `gemini-3.5-flash-lite`, the
  old documents pair) and `Catalog::documentsAudioModel()` /
  `documentsAudioFallbackModel()`. Muse Ember is clearly worse at Arabic speech; audio must
  not be sent at `documents.model` any more.
- **App-facing keys**: `deepseek-fast` moves to the 1017 entry; the 0731 entry is now
  `deepseek-fast-0731`; Muse Ember is `muse-vision`. No shipped entry was removed.
- Prices re-read 2026-12-03 for the touched rows: V4 Flash 0731 is now $0.13/$0.23
  (sort order 15, after the new default), V4 Pro 0813 $0.2741/$4.40.
  `gemini-3.5-flash-lite` declares its `audio` + `file` input.
- Drift guard accepts laravel/ai 1.2.3's `Models/Conversation.php` (attribute →
  `$incrementing` property, same behaviour) beside 1.2.2's.

Upgrading: see the README, "Upgrading to v0.16.0".

## 0.15.2 — 2026-10-15

Transcription hardening from catodemy's second QA pass (2026-10-15).

- `WordTimingClient`: a reply the provider BILLED but the client cannot use (no `words`
  array) is now recorded — an `ai_usage_events` row with status `failed` and its cost —
  before it is rejected. `WordTimingFailed::$spentUsd` carries what the whole ladder spent,
  and a successful answer's `costUsd` is the whole ladder's, so no billed reply is lost from
  a caller's meter.
- `TranscriptAligner`: the 600-character cap now cuts BEFORE the token that would cross it
  (a segment is never over 600); a segment squeezed to nothing against the clip's end is
  folded into the previous one (within the caps) or given the 500 ms minimum ending at the
  clip's end — never a zero-length cue a player stretches past the window. Each half of
  0.15.1's loop fix (speaking-pace tail; 80-token / 600-character cap) is now pinned by its
  own test.

## 0.15.1 — 2026-10-15

The transcription lane's mechanics move into the kit (DECISIONS.md #30), so an app keeps only
its prompt and glue. New `Saad\AiKit\Transcription` namespace:

- `WordTimingClient::transcribe($audio, $format, $language, …)` — word-level timestamps from
  the lane's timing model on OpenRouter's `/audio/transcriptions` (`verbose_json`, word
  granularity) through `Rag\Support\OpenRouterEndpoint`; primary → primary → fallback, then
  `WordTimingFailed`. Each answered call writes an `ai_usage_events` row (agent = the client,
  feature = the ambient usage feature, provider-reported cost) when the usage module is on.
  Returns `WordTimings` (`words` as `TimedWord`s in ms, `text`, `costUsd`, `model`,
  `silent()` = no words AND no text).
- `TranscriptAligner::align($words, $text, $clipMs)` → `Alignment` (`segments` as
  `AlignedSegment`s, `anchorRate`): difflib-exact anchoring of a free-text transcript onto
  the word times, then 4-20 s sentence cuts. Hardened against catodemy QA's 2026-10-15
  repros: text after the last anchor runs on at speaking pace instead of piling onto one
  instant, every segment is capped at 80 tokens / 600 characters, and times are
  non-decreasing and clamped to `[0, $clipMs]`.

## 0.15.0 — 2026-10-15

Retrieval for the fleet — the `rag` module, written for catodemy's unified search v2 and
usable by any app. Opt-in (`modules.rag`), and with defaults chosen so adopting it changes
nothing: the `embeddings` lane IS catodemy's current model and size, and reranking ships
OFF. DECISIONS.md #29 ("Retrieval lanes", ruled 2026-10-15). See the README, "Retrieval".
The same release adds the `transcription` lane (DECISIONS.md #30, ruled 2026-10-15): the words
of a recording from an audio-input Gemini, its clock from a word-timestamp speech-to-text model.

**laravel/ai is now `~1.2.2`** (was `^1.0`): the drift guard is re-pinned on 1.2.2 after
reading every changed pinned file. One override was needed — 1.2's new Retry-After retry
inside `withErrorHandling()` stacked on the kit's client retry (6 requests instead of 3
before failover), so `retryAfterSeconds()` opts out while the kit's retry is on. OpenRouter
reasoning-details replay (new in 1.2) is carried through the tap and re-wrap. An app on
laravel/ai 1.0.x updates it together with the kit:
`composer update saad/ai-kit laravel/ai -W`.


- Lanes: `ai-kit.embeddings` (`openai/text-embedding-3-small` @ 1536, `query_instruction`,
  `driver` openrouter|fake, batching) and `ai-kit.rerank` (`enabled` false,
  `cohere/rerank-v3.5`, `timeout_ms` 800, `max_usd_per_search` 0.01, `driver`
  openrouter|fake|null); `ai-kit.rag` (`provider`, `record_budget`). `Catalog::embeddingsModel()` / `embeddingsDimensions()` /
  `rerankModel()`.
- `catalog.retrieval_models`: the embedding and rerank slugs (rerank candidates
  `voyageai/rerank-2.5-lite` and `qwen/qwen3-reranker-8b` included) with native dimensions,
  Matryoshka/`dimensions` support, query instructions and guard prices — a registry of its own, kept out
  of the chat menu. Embedding prices are the public OpenRouter listing of 2026-10-15.
- `Rag\Embeddings\Embedder` (`embedDocuments`, `embedQueries`, `dimensions`, `model`,
  `geometry`) with `OpenRouterEmbedder` (geometry enforced; Matryoshka sizing by request
  field or local truncate + re-normalise; no `dimensions` field at the native size, so the
  request is byte-identical to catodemy's driver) and `FakeEmbedder` (bit-identical to
  catodemy's). `Vectors` (normalize, truncate, cosine).
- `Rag\Rerank\Reranker` (`rerank`, `rerankMany`, `model`) with `OpenRouterReranker` (one
  attempt, hard timeout, concurrent `rerankMany` via `Http::pool`, per-request failures as
  `RerankResponse::$failure`, `RerankFailed`), `FakeReranker` (term overlap / custom scorer /
  `failing()`), `NullReranker` (keeps input order). The module wraps whichever driver is
  bound in `GuardedReranker`: `disabled` while `rerank.enabled` is off, `budget` past the
  per-search ceiling (estimated from the registry price) or an exhausted daily budget —
  always a failed response, never an exception out of `rerankMany()`.
- `Rag\Events\RetrievalSpend` per call with the provider-reported cost; fed into the daily
  `BudgetGuard` when the safety module is on and `rag.record_budget` is true.
- `Rag\Text\ArabicNormalizer` + its TypeScript twin `js/rag/normalize.ts` (new export
  `@saad5400/ai-kit/rag/normalize`): catodemy's match-side folding byte for byte, both sides
  tested against one fixture generated from catodemy's server code. `Rag\Text\KeyboardLayout`.
- `Rag\Fusion\{Rrf, MinMax, ConvexCombination, Scores}` — pure statics; RRF reproduces
  catodemy's own `Rrf` expectations bit for bit.
- `Rag\Glossary\*` — the expansion mechanism over app-supplied terms (+ `OrdinalExpander`).
- `Rag\Tools\BulkSearchTool` + `SearchResultsRenderer` and `Rag\Search\{RetrievedHit,
  HitGroup, Confidence}` — the base of an app's one multi-query assistant search tool.
- `Rag\Eval\{GoldenSet, GoldenItem, RunRecord, Metrics, EvalReport, Gate, GateResult}` —
  golden-set metrics held to catodemy's `eval_metrics.py` by a parity test, and the
  "don't regress" gate.
- Catalog: a `transcription` lane (DECISIONS.md #30, ruled 2026-10-15): `model` /
  `fallback_model` write a recording's words (`google/gemini-3.8-flash` /
  `google/gemini-3.1-flash-lite`), `timing_model` / `timing_fallback_model` supply word
  timestamps from OpenRouter's speech-to-text endpoint (`elevenlabs/scribe-v2` /
  `deepgram/nova-3`). `Catalog::transcriptionModel()`, `transcriptionFallbackModel()`,
  `transcriptionTimingModel()`, `transcriptionTimingFallbackModel()`. Env overrides
  `AI_KIT_TRANSCRIPTION_*`. `google/gemini-3.8-flash` now declares `audio`.

## 0.14.1 — 2026-09-28

Interrupted turns: usage rows for stopped and failed turns, and the cut-off step priced after the
fact (owner ruling 2026-09-28 — a stopped turn is debited up to the stop, a failed turn stays free
but counts toward the budget). See the README, "Stopped and failed turns"; it lists what catodemy
and s-grade delete from their own code.

- Usage: `RecordInterruptedUsage` writes ONE `stopped` / `failed` row per interrupted turn (from
  laravel/ai's `AgentFailed`, and from the new `Streaming\Events\TurnStopped` that `TurnRunner`
  fires after settling a stop — laravel/ai reports none for it) with the completed steps' exact
  cost, generation ids and tokens, then fires `TurnUsageRecorded` with the interruption named
  (`$interruption`, `interrupted()`/`stopped()`/`failed()`; the constructor stays BC). No second
  row when a run already has one (a stop that lost to completion). `usage.record_interrupted`.
- Gateway: a streamed step that does not complete (a stop, an error frame, a thrown failure, an
  abandoned stream) is recorded too — priced when its `usage.cost` already arrived (this changes
  the old "an error-frame step records nothing"), otherwise as a PENDING generation.
- `SpendCollector` gains `recordPendingGeneration()` and `pendingGenerationIds()` (an id that is
  also a completed generation is never pending); `flush()` clears them. `ContextSpendCollector`
  and `FakeSpendCollector` (+ `assertPending()`) implement them — a custom collector must too.
- `GenerationCostResolver` (`GET /generation?id=` → `data.total_cost`) and the queued
  `Usage\ResolveInterruptedSpend` (5/20/60/180/300 s, then a warning) price pending generations —
  of an interrupted turn, or of a completed turn whose failover attempt / sub-agent was cut off —
  budgeting each via `BudgetGuard::recordOnce()` per generation id, then write one `resolved`
  delta row and fire `Usage\Events\InterruptedSpendResolved` once per settled run (`billable()`,
  `debitKey()` = `debit:turn:{turnId}:interrupted:{invocationId}`, `turnId`, `meta`).
- Hardening: pending ids are recorded eagerly on a generation's first chunk; nothing in the
  pricing path throws into the turn (a refused queue settles with what priced); a missing key,
  a non-OpenRouter `spend.provider` or a 401/403 is one error log, not five retries; a zero cost
  with counted tokens is "not yet" until the last attempt; give-up logs the last HTTP status;
  the event's once-guard is a short lock + a "done" marker set after the listeners return (a
  killed worker's redelivery fires again); a `sync` queue connection is detected; the inline
  window is off by default, never runs for failed turns and caps each request by the time
  left; a turn's spend and turn id/meta never ride into a job hydrated by another Context (a
  worker), while an in-process job (dispatchSync / sync / deferred / background) leaves the
  live turn's intact; with `usage.drain_spend` off interrupted rows carry no spend; a nested
  run that fails leaves the shared collector to the outer run; an app listener throwing on
  `TurnUsageRecorded` no longer stops the pricing; `deferred` / `background` / `null` /
  failover-onto-sync connections are detected like `sync`; a reused delta row is updated to
  the retried sum; `TurnStopped` is announced for non-generator streams too.
- `CreditMeter::chargeResolved($payer, $event)` charges that delta under its own key (failed turns
  waived; no free-turn waiver).
- `TurnRunner::run(..., meta: [])` + `TurnContext::beginTurn()`/`endTurn()`: every turn starts
  with a flushed collector (sync-driver / inline turns share their caller's Context) and carries
  its turn id and app meta to the events above.
- Config: `ai-kit.spend` (`resolve_interrupted`, `retry_delays_seconds`, an opt-in inline window,
  queue and cache store).

## 0.14.0 — 2026-09-28

laravel/ai 1.0. Compatibility with `laravel/ai ^1.0` + `laravel/mcp ^1.0` (1.0 conflicts with
mcp < 1.0), in one release: the compatibility fixes, the conversation store (which the rest is
not usable without), failed and stopped turns stored through 1.0's own failure path, and the
gateway diet. See the README, "Upgrading to laravel/ai 1.0 (conversation store)".

### Compatibility

- Usage: `RecordTurnUsage` read the removed `promptTokens`/`completionTokens` inside
  `rescue()`, so under 1.0 every turn silently lost its usage row and `TurnUsageRecorded`.
  It now reads `inputTokens`/`outputTokens` into the SAME columns (`prompt_tokens`, ...), and
  the now-nullable cache/reasoning counts record as 0. For OpenRouter the numbers do not move:
  its `prompt_tokens`/`completion_tokens` were always inclusive, which is what 1.0 now means.
- `ModelDefinition::displayCostEstimateUsd()` prices the inclusive counts, one rate per side
  (cached input at the base rate — `cache_read_usd_per_million` stays app metadata, #26d).
- `RecordFailover` keys its row on `AgentFailedOver::$invocationId` (0.11+) instead of a
  context lookup.
- Gateway: `replayBlocks:` (was `providerContentBlocks:`), and `reasoning:` +
  `providerToolCalls:` carried through the inspected re-wrap, salvage, leak retry and wrap-up
  merge, so a non-streamed step no longer drops 1.0's reasoning. Streamed reasoning also falls
  back to `reasoning_details` text, as stock 1.0 does.
- Step guard: a leak retry / wrap-up no longer yields its own `StreamStart`. 1.0's
  `TextDelta::combine()` splits steps at `StreamStart`, so the wrap-up persisted
  `narration\n\n\n\nanswer` while the wire said `narration\n\nanswer`; wire, persisted text
  and the merged step now agree.
- Streaming: `StreamResult::$usage` is `?TextUsage`; `StreamEventMapper` skips a sub-agent's
  PRELIMINARY `ToolResult`s (no `tool done` frame, no hook, not collected).
- `failover.overloaded_statuses` default widened to include stock 1.0's 520/522/524.
- Drift guard re-pinned against v1.0.0.
- Tests: `WriteExecutionsTest`'s unique-violation case claims inside a transaction (as
  `claim()` is documented), so it also passes on Postgres.
- Tests: the usage suites' `promptedEvent()` moved to `Tests\Support\UsageTurns`, so
  `TurnFlagsTest` runs alone and under `--parallel`.

### Conversation store

The encrypted store on 1.0's `steps` / `status` schema, plus the migration that moves existing
rows onto it.

- **Migration** `2026_09_28_000000_move_agent_conversation_messages_onto_steps` (phase A): adds
  `steps` (nullable for now) + `status`, makes `tool_calls` / `tool_results` nullable, rebuilds
  `participant_index` with `agent`, and backfills in chunks — encryption-aware (decrypts the 0.10
  columns, re-seals `steps` / `meta` as the bound store writes them), idempotent (only NULL
  `steps`), and, unlike upstream, keeping still-pending approvals as `paused` rows. The 0.10
  columns stay for old workers mid-deploy; phase B drops them in a later release. Guarded;
  pgsql and sqlite.
- New `ai-kit:backfill-conversation-steps` re-runs the backfill for rows an old worker wrote
  after the migration, and folds results an old worker recorded onto converted pauses. The
  encrypted store does the same per conversation on first read (self-heal).
- Backfill safety: a row whose ciphertext does not decrypt (APP_KEY rotated without
  `APP_PREVIOUS_KEYS`) is left untouched with `steps` NULL and reported by id (migration: log +
  console; command: output, non-zero exit) instead of being overwritten; `steps` / `meta` stay
  sealed whenever the source was ciphertext; invalid UTF-8 is substituted, never written as an
  empty column; the UPDATE re-checks `steps IS NULL`; memory is bounded per conversation
  (id + results pre-pass, rows streamed). Phase B must refuse to drop the legacy columns while
  any row has `steps` NULL.
- `EncryptedConversationStore` rewritten onto 1.0: reads through the vendor's `decoded()` /
  `userMessageFrom()` seams; the three vendor methods that UPDATE rows (`resumePausedRow`,
  `forgetReplayBlocks`, `storeApprovalResults`) and `paginateConversationMessages` are mirrored
  with sealing. `content`, `attachments`, `steps`, `meta` (incl. a failed turn's `error`) are
  ciphertext at rest. The overrides 1.0 made redundant (`getLatestConversationMessages`,
  `existingToolResultIds`, `pausedCallIds`) and the protected `encrypt` / `encryptJson` /
  `decrypt` / `decryptRecord` helpers are gone. Traces off now writes a content-only step.
- `ConversationContent` gains `revealJson()`, `conceal()`, `concealJson()`, `encryptsAtRest()`;
  new `StoredSteps` (the steps shape + the content-only reduction) and `StepsBackfill`.
- `StoredApprovals::pending()` wraps the store's `pendingApprovalsFor()` — newest turn only;
  the constructor's `$connection` is ignored.
- `ConversationOwnership` deprecated in favour of the store's `conversationBelongsTo()`; it
  delegates there when a participant type is given. README now warns that 1.0's
  `storeApprovalResults()` no longer scopes to the participant — authorize before resuming —
  and that a mismatched resume fails the pause in place (stock 1.0, kept): apps guard stale
  decisions with the `ResumeDecisions` edit guard before the agent runs.
- Traces off keeps a failed turn's encrypted `meta.error` (DECISIONS.md deviation ledger, #7).
- `ai-kit:prune-conversations` strips traces per row out of the sealed `steps` (keeping the
  text as one step) and empties the legacy columns too. It skips only a `paused` row that is
  still its conversation's newest assistant row; abandoned pauses are stripped.
  Candidates now include rows whose traces live ONLY in `steps` (meta and attachments `'[]'`,
  e.g. converted from a 0.10 row with no meta), which the old `attachments` / `meta` / legacy
  filter never picked; already content-only rows are re-read and skipped, never rewritten. A
  row with `steps` still NULL keeps it NULL (the backfill converts it; phase B's guard still
  sees it), and a row whose `steps` does not decrypt is left untouched and counted in a warning
  instead of being overwritten with its own ciphertext as text.
- Drift guard: per-method pins on every vendor store method the kit mirrors or rides, plus a
  count of the vendor's UPDATE sites.
- Tests: full agent turns through the kit gateway (pause, resume folding into one row, failed
  turn, traces off, mismatched decisions) and the migration against 0.10-shaped encrypted rows.
  `AI_KIT_TEST_DB_URL` runs the suite on Postgres.

### Failed and stopped turns

- Streaming: failed and stopped turns are STORED (owner ruling 2026-09-28). The mapper no
  longer walks away at an in-stream provider `Error`: it emits `error` and pulls once more,
  so 1.0 throws `StreamErrorException` through RememberConversation's catch and a `failed`
  row with the completed steps (tools that ran included) and `meta.error` is written. Before,
  the vendor generator was left suspended and the turn left no row. A recoverable `on(Error)`
  hook meets the same throw and now ends failed with one default `error` frame.
- `TurnRunner`: a failed outcome keeps the partial `StreamResult` on a throw too (was
  `new StreamResult`); a stop throws `TurnCancelledException` into the stream so the stopped
  turn is stored (`status: failed`, `meta.error === TurnCancelledException::MESSAGE`) while
  the outcome stays `cancelled` + `done`. `run()` / `runBuffered()` take an optional `$into`.
- `InterruptedTurns` (`streaming.remember_interrupted_turns`, default on): the step that died
  mid-stream is stored with its partial text, and a turn that died in its first step — which
  stock stores nothing for — keeps the user row and a `failed` assistant row.
- Wire: `error {message, code?}` — an optional machine-readable `code` (`Streaming\ErrorCode`:
  `stream_error`, `provider_unavailable`, `rate_limited`, `killed`, `stale`, `internal_error`),
  in PHP and `js/core/events.ts` (`ErrorPayload.code?`). `TurnBuffer::fail(..., code:)`,
  `TurnOutcome::$failureCode`; the record meta gains `error_code`. Code-less frames stay valid.
- New `Conversations\TurnState` (enum: `completed` / `paused` / `failed` / `stopped`):
  `TurnState::of(MessageStatus|string $status, array|string|null $meta = null)` classifies a
  stored assistant row — `$meta` decoded, or the raw column sealed or plaintext —
  `TurnState::ofMessage(StoredMessage)`, and `->interrupted()` (failed or stopped). `stopped`
  is a `failed` row whose `meta.error` is `TurnCancelledException::MESSAGE`.
- Under the encrypted store a failed or stopped row is sealed like any other: `content`,
  `steps` and `meta` (with `error`) are ciphertext; a resume that dies folds into its paused row
  sealed; the self-heal converts an old worker's rows before a failed turn's history loads.
  With traces off the row keeps one content-only step and `meta = {error}` (sealed), so a stop
  stays recognisable.
- Drift guard: pins `Middleware/RememberConversation.php`, `Gateway/RunContext.php`,
  `Responses/StreamableAgentResponse.php`, `Events/StepFailed.php`, `Events/AgentFailed.php` —
  the failure path the failed / stopped turn storage rides.
- Step guard: a wrap-up (blank final step / step exhaustion) that ends on an in-stream error now
  fails the whole step (the guard returns null, so stock throws `StreamErrorException` and the
  turn is stored failed with the wrap-up's partial text). It used to return the pre-wrap-up step
  as a success after the wire said `error`: the fold stopped following the stream, the vendor
  generator was left suspended and NOTHING was stored — not the user message, not a write that
  had already run — and with `withhold_tools` off the exhausted step's tool calls ran.
- Mapper: a stream that yields past its settled error gets a `StreamErrorException` thrown into
  it (the interrupted step sealed first) instead of being walked away from; `TurnRunner`'s stop
  generator forwards a throw from the fold into the vendor stream.
- Circuit breaker: a step ending on an in-stream `Error` that `ErrorCode` reads as
  `provider_unavailable` / `rate_limited` counts as a failure; only a step that returned a
  response counts as a success. The extra pull after an error let the step complete with null
  and reset the breaker (half-open included), so mid-stream 502 storms never opened it.
- `TurnRunner`: no stop poll after the run's final `StreamEnd` or a `ToolApprovalRequest` — a
  stop landing there stored a finished turn as stopped with no usage row, or turned the pause
  the client already shows into a failed row.
- Conversation id on the failure path: `TurnOutcome::$conversationId` /
  `StreamResult::$conversationId` name the conversation a failed or stopped turn was stored in
  (new `Streaming\StoredConversation::idOf()`, only once the row exists);
  `TurnBuffer::fail(..., conversationId:)` adds `conversation_id` to the `error` frame and the
  record meta, and `runIntoBuffer()` passes it. `js/core/events.ts`:
  `ErrorPayload.conversation_id?`. Apps pass it through so a failed FIRST turn's next message
  or Retry continues the stored thread instead of starting a duplicate.
- Prune keeps a failed turn's sealed `meta.error` (a stopped turn stays `TurnState::Stopped`);
  an error-only meta counts as nothing to strip, so such rows are not rewritten every run.
- Tests: `FailedTurnPersistenceTest` runs on the kit's real migrations (0.10 create + phase A)
  and the real `EncryptedConversationStore`, sealing asserted, traces off, a failed resume and
  a failed turn on top of self-healed rows; also on Postgres via `AI_KIT_TEST_DB_URL`.

### Gateway diet

`ReasoningOpenRouterGateway` no longer carries any copied vendor logic: 1160 → 868 lines,
**−237 net in `src/Gateway`** (−423 / +186, including the new 30-line `StreamTap`).

- Streaming: the ~300-line copy of stock `processTextStream` is gone. Stock 1.0 now runs the
  loop (and emits reasoning from `reasoning` / `reasoning_details` itself); the kit taps each
  decoded chunk via a `parseServerSentEvents()` override on a `StreamTap` body: generation id,
  `usage.cost` and upstream `provider` captured; DeepSeek `reasoning_content` renamed to
  `reasoning`; TTFT stamped at the first reasoning / visible text token; `content` run through
  `MarkupLeakFilter`, with the held tail released as one synthetic final chunk. A thin
  `processTextStream()` wrapper records the spend and re-wraps the step as
  `InspectedStepResponse` (new `InspectedStepResponse::from()`). Differentially fuzzed against
  the old copy (20k random streams): events, text, tool calls, usage, spend and TTFT identical.
  **One deliberate difference**: a single chunk carrying BOTH reasoning and content now closes
  the reasoning block right after that chunk's reasoning (stock's order); the copy closed it
  first, reopened a new block, and left it open across the text.
- Audio: `mapAttachments()` / `mapAudioAttachment()` / `audioPart()` / `inputAudioFormat()`
  removed — stock 1.0 maps Base64Audio, every `StorableFile` Audio and `audio/*` uploads to
  `input_audio`. Kept: a tolerant `audioFormat()` override (parameters like
  `;codecs=opus` dropped, `video/webm`/`video/mp4` from finfo accepted, unlisted containers pass
  through, no container → `mp3`). Lost: the filename-extension fallback, so a Base64Audio with no
  mime is now `mp3` (stock's default) rather than read off its name. The part's keys are now
  `format, data` (stock order). The override also makes OpenRouter transcription tolerant.
- Failover: `failover.overloaded_statuses` now lists ADDITIONS to stock's
  502/503/504/520/522/524 (default `[500, 529]`); stock's list always applies. An app config that
  narrowed the list (uqucc: `[500, 502, 503, 504, 529]`) now also fails over on 520/522/524.
  `recordStepFailure()` drops its `ConnectionException` branch — stock wraps connection failures
  into `ProviderConnectionException`, a `FailoverableException`.
- Drift guard: pins now say which hook leans on which vendor behaviour; `OpenRouterGateway.php`
  (the `audioFormat()` seam) and `StepResponse.php` (every field `from()` copies) are pinned.

## 0.13.1

- Catalog: `z-ai/glm-5.3-flash` re-priced to its live rate — $0.15/$0.50 per M, DOUBLE what it
  published hours earlier on the same day. Re-read prices before trusting them; `sort_order`
  moves with them.
- Catalog: `deepseek/deepseek-v4.1-flash` (key `deepseek-balanced`) joins the menu — DeepSeek's
  newest, the first on their Causal Encoder-Decoder architecture, and the only DeepSeek row that
  takes IMAGE input. $0.15/$0.60 per M, 1.05M context. Not a default candidate at ~4x the chat
  default's input rate; it earns its slot on the capability neither V4 Flash nor V4 Pro has.
- Catalog: `minimax/minimax-m3` (key `minimax-fast`) joins the menu — $0.30/$1.20 per M, 1M
  context, text + image + video, and the fastest of the candidates measured (160 tok/s).
- Both were benched 2026-09-13 on the Arabic tool-call and multi-step-calculation turns and
  answered correctly. Also measured and NOT added: Kimi K3 (Qwen3.8 Max covers the tier at a
  third of the output rate), Tencent HY4 and ByteDance Seed 2.1 Turbo (10-16 s per turn),
  StepFun 3.7 Flash and Ling 3.0 Flash VL (262k / 131k context, far under the rest of the menu).

## 0.13.0

Model unification (DECISIONS.md #28). One menu, four shared lanes, real names.

- Catalog: refreshed to every vendor's current build and re-priced off the live OpenRouter
  models API (2026-09-13) — `deepseek-v4-flash-0731`, `glm-5.3-flash` (new), `qwen3.8-flash`,
  `gpt-5.6-luna`, `gemini-3.5-flash-lite`, `deepseek-v4-pro-0813`, `gemini-3.8-flash`,
  `glm-5.3`, `grok-4.6`, `qwen3.8-max-0902`, `claude-sonnet-5`, `gemini-3.1-pro-preview`,
  `gpt-5.6-terra`, plus `gemini-3.1-flash-lite` on the vision/documents tier.
  `key`s are unchanged, so stored user selections keep resolving; `gemini-2.5-flash-lite`
  leaves the catalog (run the app's sync with `--prune`).
- `chat.model` → `deepseek/deepseek-v4-flash-0731`: cheaper ($0.04/$0.08 vs $0.0476/$0.0952
  per M), bigger context (1.31M) and 2-4x the measured token rate at equal-or-better answers.
- `vision.model` → `google/gemini-3.1-flash-lite` (+ new `vision.fallback_model`): 98%
  character fidelity on a degraded Arabic lecture scan against 83% for `gemini-2.5-flash-lite`,
  and faster. The one lane that costs more than before, deliberately.
- NEW `documents.model` / `documents.fallback_model`: the native file + audio lane (scanned-PDF
  reads, ASR, whole-document summary and translation). Same pair as vision.
- NEW `authoring.model` → `deepseek/deepseek-v4-pro-0813`: admin-triggered, review-gated
  drafting, at a third of the retired `deepseek-v4-pro` rate.
- `Catalog`: `visionFallbackModel()`, `documentsModel()`, `documentsFallbackModel()`,
  `authoringModel()`. `catalog.cheapest`/`smartest` re-pinned to the new floor and ceiling.
- Every catalog entry now ships a `label` — the provider's real model name, which is what a
  picker renders — and a `sort_order` that agrees with its price. Tests hold both, and hold
  every shared lane to a model the catalog declares.

## 0.12.5

- Conversations: `ReplyLanguage` judges the message by the majority script (55%), so a record name in the
  other script («… مقرر Java Programming …») no longer hides the language.

## 0.12.4

- Conversations: `ReplyLanguage::detect()/hint()` — the dominant script of the user's message and the
  one-line envelope hint that keeps a small model answering in that language instead of drifting to
  the language of its tool results.

## 0.12.3

- Approvals: a bare rejection on an approval card now carries a model-facing result
  (`ai-kit::approvals.rejected_result`), so the loop continues and the model tells the user the action
  was not applied — previously laravel/ai ended the turn silently after the denied tool result.

## 0.12.2

- Bench: `LanguageMatches` accepts one-letter Arabic proclitics glued to a Latin token («وCLOs», «بPython»)
  and defaults to a 50% script-ratio threshold, so replies that legitimately quote English material
  (a Java rubric, tutorial slugs) are not failed for their language.

## 0.12.1

- Bench: `LanguageMatches` no longer flags Arabic punctuation after a Latin token («A،», «OMR؟») as a
  mixed-script slip — only letter-to-letter gluing («Letني») fails.

## 0.12.0

- **Bench module** (`ai-kit.modules.bench`, off by default): `Saad\AiKit\Bench` — the
  `TurnDriver`/`ScenarioProvider` contract, `Scenario`/`Turn`/`DecisionPolicy`/`TurnRecord`
  value objects, `BenchRunner` (multi-turn, auto-resume of approval/question cards, budget
  guard, crash isolation), the deterministic grader set + optional `LlmJudge`, `BenchReport`
  (pass rate, pass@k, per-grader failures) with `ReportWriter` transcripts, the `ai-kit:bench`
  command, and `Saad\AiKit\Testing\FakeTurnDriver` for app tests. See `docs/BENCH.md`.
- **Turn robustness** (README → *Turn robustness*). The gateway's new step guard makes a
  tool-using turn always end on a real answer and never shows provider tool-call markup:
  - `MarkupLeakFilter` strips leaked tool-call grammar (DeepSeek `<｜DSML｜…>` and its
    ASCII degradations, generic `<tool_call>` / `<function_calls>` / `<invoke name=`) from
    the streamed and non-streamed text channel, across delta boundaries, before it reaches
    the client or the stored message. A leaked step with no parsed tool call is **salvaged**
    (`DsmlToolCallParser` turns an intact invoke of an offered tool into a real `ToolCall`),
    else **retried once** excluding the leaking upstream via `provider.ignore`, else wrapped
    up. Config: `ai-kit.gateway.markup_leak.{enabled,salvage,retry,ignore_provider,patterns}`.
  - `StepGuard` appends one tool-less answer-now completion INSIDE the same step when a step
    after tool results came back blank (`blank_final`) or the final step still ended in tool
    calls (`step_exhaustion`), so the persisted assistant message carries the answer and the
    extra request is metered like any other. Config: `ai-kit.chat.wrap_up.{on_exhaustion,
    on_blank_final,instruction}`; `WrapUpInstruction::using()` is the closure seam.
  - `ai-kit.gateway.require_parameters` (default on) sends OpenRouter's
    `provider.require_parameters` on tool steps; `ai-kit.chat.reasoning_on_tool_steps`
    (default true) is a benchmark seam; `ai-kit.chat.max_steps` (12) +
    `Agents\StepBudget::default()` is the recommended agent step budget.
  - Rescues are recorded on the usage row's `context` column (`wrap_up`, `markup_leak`,
    `markup_salvaged`, `markup_retried`) via `TurnContext::flag()`, plus log lines.
  - JS: `groupSegments()` files text followed by a later tool call into the process
    disclosure (narration, not reply); `ProcessGroup.items` may hold `TextSegment`, both
    components render it; `{ narration: 'text' }` restores the old grouping. Wire unchanged.

## 0.11.0

- **`ApprovalCards::text(PendingApproval $approval, string $locale): string`** — the same
  approval card `card()` builds, rendered as plain text: title, the tool's human label, a
  warning line when the call is destructive, `• Label: value` per visible argument, the
  tool's preview lines, then the reason. Arabic and English copy under
  `ai-kit::approvals.text.*`; `$locale` switches the whole rendering (the kit's copy and the
  app copy the tool resolves) and restores the previous locale afterwards. No HTML and no
  Markdown — escaping belongs to the transport that adds markup.

  *Why:* **Telegram needs a text card.** R6 puts the teacher lane's writes behind the same
  classified approval primitive the web uses, and a Telegram message has no form to render —
  it gets a text preview plus an inline ✅/❌ keyboard. The trust-bearing fields still have to
  come from the tool instance rather than from model output, so the rendering belongs next to
  `card()` in the kit, where uqucc's bot can reuse it, instead of being written twice app-side.

  Additive: nothing else changed, no config, no migration.
