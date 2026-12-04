# ai-kit — Owner Decision Record

> **This file is the authority on program decisions.** `docs/PLAN.md` is the working
> plan built ON these decisions; when the two disagree, this file wins. Read both before
> touching any AI-layer work in the kit or the apps.
>
> **Process rule:** entries here change only when Saad explicitly rules — in his own
> words or through an answered question. If an implementation needs to diverge, ship it
> flagged as *transitional* and add the divergence to the ledger below; never silently
> ratify a reversal. This file exists because the 2026-08-17 plan rebuild ran without
> access to the original decision record (it lived outside the repo) and unknowingly
> reversed several owner decisions; keeping the record in-repo prevents a repeat.

## Decisions in force

Original decisions Saad made 2026-08-12 (interactive design session), amended by his
2026-08-17 rulings after the deviation audit. ⚠ = diverged from consultant
recommendation at decision time.

1. **Package**: `saad/ai-kit`, namespace `Saad\AiKit`, one modular package, public
   GitHub repo (`Saad5400/ai-kit`), sole requirer of laravel/ai + laravel/mcp, PHP ^8.4.
2. **Stay on laravel/ai + laravel/mcp** — Neuron AI rejected (no MCP server component,
   breaking beta, bus-factor-1).
3. **Approvals — RE-AFFIRMED 2026-08-17**: classified pause on laravel/ai 0.10 native
   **`Approvable`**. Safe+undoable writes execute immediately (logged/undoable);
   destructive/irreversible pause the turn. The v0.3.0 approvals module
   (Plan/WriteGate/Proposal/executor, stored-proposal execution) shipped while this
   decision was not visible and is **transitional**: it stays in prod (uqucc runs it)
   until apps migrate off it. The rework must
   preserve what the transitional module got right: server-derived `destructive`,
   idempotent execution, "what executes == what was previewed".
   **Ruled 2026-08-18 (Saad): the Approvable rework is pulled FORWARD — built before
   tagging v0.4.0, so catodemy never adopts the transitional machinery.** Shipped
   same day as `Approvals\Classified` (Capability/Effect, ClassifiedTool,
   ApprovalCards, ResumeDecisions, AskUser), preserving all three wins.
   *Status note (appended 2026-08-20, no ruling changed): with uqucc (#129) and
   catodemy (#558) both live on the classified seam, the transitional module had
   no consumers left and was **retired from the kit in v0.8.0** — the classified
   pause is now the only approval seam the kit ships.*
4. **Confirm UI**: editable form for payload writes (prefilled from tool schema,
   same validated path as human UI, audit flags `edited_by_user`); one-click cards for
   destructive. ⚠ Typed-name confirm tier dropped — undo ledger is the net.
5. **Undo**: kit ships contract + turn-actions ledger + UndoTurn runner; s-grade plugs
   its CompensationPlanner; apps without undo get a narrower auto-execute tier.
6. **AskUser**: unified pause/resume mechanics on the same paused-turn contract as
   approvals; answers resume mid-turn. (Missing from the rebuilt plan — restored as a
   planned milestone item.)
7. ⚠ **Tool traces — RE-AFFIRMED 2026-08-17**: persisted **encrypted**, short retention
   (7–30 days, separate from conversation retention). Was OFF everywhere because
   the store only encrypted `content`. **Kit work item shipped 2026-08-18** (with the
   pulled-forward Approvable rework, which needs stored traces to resume):
   EncryptedConversationStore now encrypts attachments / tool calls / tool results /
   meta / the pause marker (usage stays plaintext), and
   `ai-kit:prune-conversations` strips traces past `trace_retention_days`
   (kit default 14). Kit defaults now: `persist_tool_traces => true`. Apps may
   enable on their next kit bump.
8. **Conversation encryption — RE-AFFIRMED 2026-08-17**: **ON by default** everywhere,
   per-app opt-out. uqucc flips `conversations.encrypt => true` (plaintext-tolerant
   reads make this safe; one-way for rows written while on).
9. **Retention — RE-AFFIRMED 2026-08-17**: forever (s-grade, catodemy), **~90 days**
   for uqucc's anonymous threads (the shipped 7-day window is reverted to 90).
10. **BudgetGuard** daily-USD kill switch: all three apps. (Wired live in uqucc via
    TurnGuard/KillSwitch, PR #128 — fulfills the "central kill switch in the dispatch
    pipeline" decision.)
11. **Catalog**: `CatalogSource` interface — config+DB+`ai-kit:sync-models` for
    catodemy/s-grade, config-only for uqucc.
12. **Upstream PRs to laravel/ai deferred**; the drift-guard test detects when upstream
    absorbs our fixes.
13. **Upgrade pace**: lag by default, never >2 minors behind, weekly canary CI.
14. ⚠ **Schemas converge at adoption** — one-time data migrations per app to canonical
    shapes (not config-mapped).
15. **Rollout order — RE-AFFIRMED 2026-08-17**: uqucc pilots every module in prod
    first → **catodemy next** → **s-grade LAST**, as ONE combined project
    (laravel/ai 0.7.2→0.10 + full adoption + CreditBalance→wallet migration), in a
    **school-holiday window**, only after **≥2 weeks clean prod** on catodemy.
    The rebuilt plan's "catodemy + s-grade in parallel" is overruled; parallel *branch
    prep* is fine, s-grade's merge/deploy waits for the window and the gate.
16. **Credits**: opt-in module, shared mechanics only (generalized wallet/transaction
    models, CreditCalculator, idempotent `debit:turn:{id}` meter base, free-turn
    waiver); wallet policy, pricing, checkout, refunds stay per-app. uqucc never
    enables it.
17. **Streaming robustness** (2026-08-12 SSE review): SSE confirmed, WebSockets
    rejected. Target architecture: generation decoupled from the HTTP request
    (queue-worker default), durable buffer with monotonic ids, replay-from-last-id +
    tail. The kit's `TurnBuffer` implements the buffer; uqucc currently still generates
    in-request — adopting the resumable path there is planned work, not abandoned.
18. **Streaming UX parity is a kit default — RULED 2026-08-18** (after the uqucc
    pilot showed reasoning + tool-call streaming missing while s-grade had both):
    `StreamEventMapper` emits `reasoning` deltas and `tool` running/done status
    events **by default** (safe payloads — no arguments/results on the wire;
    opt-outs per app). An app must get s-grade-grade streaming by adopting the
    kit, not by re-implementing it.
19. **The kit ships a frontend layer — RULED 2026-08-18**: same repo, same tag,
    npm-installable (`github:Saad5400/ai-kit`), shipping the wire-contract types,
    the SSE reader, a correct sanitized markdown pipeline (uqucc's hand-rolled
    parser is retired), and thin Vue + Svelte components (markdown, thinking
    disclosure, tool chips). UI look & feel stays per-app; the plumbing does not.
20. **Chat model is under review — RULED 2026-08-18**: `deepseek/deepseek-v4-flash`
    is too slow (no "low" reasoning effort, high effort crawls). A faster
    same-price-class replacement with reliable tool calling is being selected;
    model ids stay per-app config, never hard-coded in the kit.
    *Superseded in part by #21 (2026-08-20): the kit now carries the shared
    DEFAULT model id; per-app overrides remain config.*
21. **Shared default chat model — RULED 2026-08-20 (Saad)** *(SUPERSEDED by #26 on
    2026-08-24: the shared default is now `deepseek/deepseek-v4-flash`, Gemini Flash Lite
    is demoted to the vision-only slot, and the uqucc DB override this entry tolerated is
    deleted.)*: the kit ships a
    shared default chat model in its config; apps inherit it unless they
    explicitly override. All three apps default to **Google Gemini Flash
    Lite** — slug pinned `google/gemini-3.5-flash-lite` (latest lite
    generation at ruling time; tools + reasoning + structured outputs +
    multimodal, 1M context; $0.30/$2.50 per M). Cheaper prior generations
    (`3.1-flash-lite`, `2.5-flash-lite`) are the fallback candidates if cost
    or behavior disappoints. uqucc caveat: its `AiSettings->chat_model` DB row
    overrides config and must be migrated at adoption. s-grade inherits at its
    migration (#15).
22. **AI cards are first-class UI — RULED 2026-08-20 (Saad, prod screenshots)**:
    the question and approval cards shipped in v0.6.0 are not good enough
    ("very bad and meh"). Kit components get a real design pass: proper option
    chips and buttons (not text runs), full RTL/bidi correctness (Latin
    fragments inside Arabic copy must isolate), no raw field names / internal
    ids / bare-dash empties in the primary view, and a visual hierarchy that
    makes a pending card unmistakable. App-side card copy (tool `title()` /
    `preview()`) must be localizable — an English title rendered to an Arabic
    user is a defect, not a default. Refines #19's "look & feel stays per-app":
    per-app THEMING stays, but card structure/behavior is kit-owned.
23. **Resizable AI sidebar + readability — RULED 2026-08-20 (Saad)**: every
    app that hosts the assistant in a sidebar makes that sidebar user-resizable
    on desktop (width persisted per user/browser); the kit ships the shared
    resize helper for both frameworks. Catodemy additionally scales the
    assistant font up slightly on desktop — it is hard to read.

24. **Long turns are ordinary turns — RULED 2026-08-20 (Saad)**: long AI work
    runs INSIDE the chat turn, and the turn stays open until it ends — a
    separate task entity, job, card or endpoint was explicitly rejected.
    Anything the AI does may take a long time (a summary, a slide-deck
    translation, a 40-item classification); that is GENERAL, not a special
    case, so robustness belongs to the kit's general turn machinery, never to
    per-feature plumbing. For anything beyond the turn's own SSE tail (the
    180 s hangup + cursor reconnect stays the contract), polling beats a held
    connection. The chat UI is the only surface — progress rides the existing
    `tool` event on the tool chip; no new surfaces. Shipped as the "long
    turns" work (kit PRs #9–#11; tags as v0.10.0 after the #22/#23 v0.9.0
    release): TurnBuffer header/pages split + heartbeat + stale-tail terminal
    + `upsert()`, mapper coalescing + `ToolProgress` + `TurnRunner`, and the
    `tool.progress` wire field + chip progress bar + `resume.ts` client-side.

25. **Chat attachments are durable history — RULED 2026-08-23 (Saad)**:
    (a) catodemy's attachment retention prunes the BYTES only (7-day window
    unchanged, disk protected); the row survives with a `pruned_at` stamp and
    the chat renders a disabled "expired" chip with real copy — a thread must
    never silently lose a file it visibly carried. (b) uqucc gets the same
    sent-message attachment treatment catodemy shipped in its #578:
    message-level attribution, attachments in the thread contract, an
    owner-only download route (404 posture), client rendering live +
    rehydrated. (c) uqucc's layout stays as-is — full pages + copilot
    dialogs, NO sidebar conversion; ruling #23's resizable sidebar applies
    only to apps that already host the assistant in a sidebar.

26. **Shared chat + vision models, and provider-only cost — RULED 2026-08-24 (Saad)**,
    superseding #21 and closing #20. Trigger: uqucc had been answering real students on
    Gemini Flash Lite, which Saad judged "just too stupid for real students"; a config
    hotfix to DeepSeek appeared to land and changed nothing, because uqucc's
    `AiSettings->chat_model` database row silently beat config.
    (a) **Chat**: the fleet default is **`deepseek/deepseek-v4-flash`** at
    `reasoning_effort: medium` ("deepseek mid reasoning"), shipped in the kit's
    `ai-kit.chat.*`. #20's objection was re-measured on the current build and no longer
    holds — low/medium/high all answer in 4–6 s, so effort is a quality dial, not a
    latency one. Apps override through `AI_KIT_CHAT_MODEL` or their own published config
    and **through nothing else**: the uqucc `AiSettings` model rows (`chat_model`,
    `vision_model`, `embedding_model`) and their `/manage` fields are DELETED, because a
    layer that can silently beat config is how this incident happened.
    (b) **Vision**: a SEPARATE shared default, `ai-kit.vision.model` =
    **`google/gemini-2.5-flash-lite`**, pinned on cost — the cheapest vision-capable
    model that still does tools + structured outputs ($0.10/$0.40 per M, 2.5× cheaper
    than the `google/gemini-3.1-flash-lite` it replaces, which stays its fallback). The
    split is forced, not stylistic: the chat default is **text-only** on OpenRouter, so
    an image routed at it fails outright. Gemini is for eyes, DeepSeek is for talking.
    (c) **Cost is whatever OpenRouter says it is.** Hand-maintained per-million price
    tables are DISPLAY METADATA ONLY and may never price a turn: the estimate fallback is
    gone from `RecordTurnUsage` and `CreditMeter`, an unreported cost records NULL and
    waives rather than guessing, and `ModelDefinition::estimatedCostUsd()` is renamed
    `displayCostEstimateUsd()` so the billing path cannot re-acquire it by accident.
    (d) **The catalog is shared too**: the kit ships the fleet's model registry in
    `ai-kit.catalog.models` — the 12 chat-tier models catodemy/s-grade expose in their
    picker plus the two-model vision tier. Entries carry APP-FACING fields the kit never
    interprets (`key`, `company`, `variant`, `tier`, `effort`,
    `cache_read_usd_per_million`), preserved into `ModelDefinition::$extra` so catodemy
    builds its `ai_models` rows from the shared list instead of its own copy. `key` is a
    stable app-side identifier — user selections and `assistant.default_model_key`
    reference it, so renaming one is a data migration. The `recommended` tag moves off
    `gemini-lite` onto `deepseek-fast` in the same stroke: catodemy was recommending the
    same Flash Lite that made uqucc's replies too weak. Because kit config deep-merges,
    apps inherit the list and may add to it by key; an app that must own the whole menu
    sets `catalog.replace_shipped_models`. Future model changes happen HERE and reach the
    apps through a version bump, never by editing three configs.

27. **On-demand attachment reads + the prompt envelope — RULED 2026-08-25 (Saad)**,
    extending #25. Trigger: a catodemy prod user reopened the browser and saw
    their own chat bubble carrying the FULL extracted text of the slide deck
    they had attached — and the admin ledger and every replayed model turn
    carried the same wall, because the extraction was baked into the stored
    user message (the prompt IS the stored message).
    (a) **No auto-extraction.** A turn persists its files and hands the model
    an INVENTORY (ids + names only); content is fetched on demand through an
    app-side `read_attachment` tool whose description carries the usage
    policy: read only when the request requires the content — translating a
    file or filing it into a bank uses the original bytes and needs no read.
    The tool's extraction internals are the kit's `Attachments` module
    (`ExtractionRouter`/`ExtractionCache`), so scanned PDFs and images route
    to vision and repeat reads of identical bytes never re-parse. The kit
    still never makes the vision call — the app owns its vision agent and its
    metering (#26b picks the model).
    (b) **`Conversations\UserPromptEnvelope` (kit v0.10.1)** is the ONE wrap +
    ONE display strip for context-carrying turns: `wrap()` = kit header, app
    context blocks, sentinel, the user's words last; `displayText()` inverts
    it, cutting at the LAST sentinel but only for content that BEGINS with a
    recognized header (the kit's own, or app-named legacy openers), so organic
    text containing "User message:" is never truncated. Every reader of
    user-role rows pairs it with `ConversationContent::reveal()` — legacy
    envelopes already stored in prod threads clean up at display time with no
    data migration.
    (c) **Sheet open-state is ephemeral**: the assistant panel's open flag
    belongs to the current tab's live SPA session — never persisted, so a full
    load, new tab, or later visit starts closed; the conversation id (and #25's
    durable attachments) still survive restarts.
    Catodemy adopted all three the same day; s-grade and uqucc pick them up on
    their next kit bump — the inventory builder and the tool's tenancy stay
    app glue by design.

28. **One model menu for the fleet, refreshed and named — RULED 2026-09-13 (Saad)**
    *(model pins in (b) SUPERSEDED by #31 on 2026-12-03: chat + authoring are now
    `deepseek/deepseek-v4.1-flash-1017`, vision + documents `meta/muse-ember`; the lanes,
    the bar and the display rules stand)*,
    superseding #26's model pins (its machinery — shared catalog, provider-only cost,
    `key` as stable identity — stands unchanged). Trigger: three apps had drifted to
    three different answers for the same question. "Read this image" was
    `gemini-2.5-flash` in s-grade, `gemini-3.1-flash-lite` in catodemy and
    `gemini-2.5-flash-lite` in uqucc; s-grade's auto-title model was a fourth slug
    the kit's `catalog.cheapest` already answered. The rule is: **a model decision is
    made once, here, and no app names a slug of its own.**
    (a) **Four shared lanes, not two.** `chat` and `vision` keep their meaning;
    `documents` (native file + audio: scanned-PDF reads, ASR, whole-document summary
    and translation) and `authoring` (admin-triggered, review-gated drafting) join
    them, because those were exactly the surfaces still pinning privately — a lane
    with no shared home is a lane that drifts. Every lane resolves to a model the
    shipped catalog also declares, so it inherits that entry's fallbacks and price
    cap; a test guards it. App keys ship EMPTY and fall through to the kit.
    (b) **The defaults, and the bar a swap must clear.** A default only moves if it is
    same-or-cheaper AND same-or-faster AND same-or-smarter; otherwise it is left alone
    and merely unified. Measured against live OpenRouter on 2026-09-13:
    chat `deepseek/deepseek-v4-flash` → **`deepseek/deepseek-v4-flash-0731`**
    ($0.0476/$0.0952 → $0.04/$0.08 per M, 1.05M → 1.31M context, 2-4x the measured
    token rate at equal-or-better answers); authoring `deepseek/deepseek-v4-pro` →
    **`deepseek/deepseek-v4-pro-0813`** ($1.60/$3.20 → $0.579/$1.738 for the newer GA
    build). Vision + documents are the ONE place the fleet spends more:
    **`google/gemini-3.1-flash-lite`** at 98% character fidelity on a degraded Arabic
    lecture scan against 83% for the `gemini-2.5-flash-lite` #26b had chosen on price.
    83% on a scan is not a saving — it is a wrong grade in a student's summary — and
    the new pin is still cheaper and faster than the `gemini-2.5-flash` two apps were
    using privately. The whole 12-model menu is refreshed to each vendor's current
    build at the same time (GLM 5.3, Qwen3.8, GPT-5.6, Gemini 3.8, Grok 4.6).
    (c) **A model is shown by its NAME.** Pickers render `label` — "DeepSeek V4 Flash
    0731", "Claude Sonnet 5" — never the invented "{company} · {variant}" composition
    ("DeepSeek · سريع") the apps had been showing. That label named nothing the user
    could look up, compare against what they had read elsewhere, or tell apart from
    the next row by the same vendor. `company` survives as the brand mark beside the
    name and `variant`/`tier` as grouping metadata; neither is a name.
    (d) **Price is shown as a MULTIPLE OF THE DEFAULT.** The menu is ordered cheapest
    first and each row reads ×1, ×3, ×26 — never a raw $/Mtok, and never a
    credit estimate presented as if it were exact. The baseline is the DEFAULT model
    (which is also the cheapest, and tagged both), so "×1" and "the one you get if you
    choose nothing" are the same row. `sort_order` encodes the price order and a test
    holds it to it.
29. **Retrieval lanes — RULED 2026-10-15 by the program manager for the owner**
    (proposed the same day by the kit lane of catodemy's unified search v2,
    `docs/search-unification-plan-v2.md` §5; shipped in v0.15.0 behind the opt-in `rag`
    module, with defaults chosen so that adopting it changes nothing). Trigger: catodemy
    had the only embedding driver in the fleet, private to the app, with no usage metering,
    and search v2 needs a reranker too; s-grade and uqucc will want both. Under #28's rule
    ("a model decision is made once, here") they are lanes.
    (a) **Two more shared lanes**, `embeddings` {`model`, `dimensions`, `query_instruction`,
    `driver`} and `rerank` {`enabled`, `model`, `driver`, `top_n`, `timeout_ms`,
    `max_usd_per_search`}, read through `Catalog::embeddingsModel()` /
    `embeddingsDimensions()` / `rerankModel()` and served by the `Saad\AiKit\Rag` contracts
    (`Embeddings\Embedder`, `Rerank\Reranker`) that the `rag` module binds. Apps call the
    contracts, never a provider endpoint, and their own keys ship EMPTY and inherit, as in
    #28a. **Defaults:** `embeddings` = `openai/text-embedding-3-small` @ 1536, catodemy's
    model at the time of the move, so the lane re-embeds nothing; `rerank` =
    `cohere/rerank-v3.5`, the cheaper of the two models MEASURED working on OpenRouter's
    `/rerank` (2026-10-15, Arabic/English pair; ~$1 per 1k searches against ~$2 for
    `rerank-4-fast`). **Reranking is OFF by default** (`rerank.enabled` false): a consuming
    app turns it on only once its own eval shows a gain, and until then every request
    answers `disabled` and the caller keeps its fused order. `voyageai/rerank-2.5-lite` and
    `qwen/qwen3-reranker-8b` sit in the registry as eval candidates. Either default moves
    only under #28b's bar (same-or-cheaper, same-or-faster, same-or-smarter), measured by
    the app's retrieval eval on its own data; an embedding swap is a re-embed in every
    consuming app, so it is a release of its own.
    (b) **Retrieval spend counts toward the daily BudgetGuard** — it rides the same
    OpenRouter key the chat turns do (`rag.record_budget`, default on). Spend is what the
    provider reports per call (#26c), raised as `Rag\Events\RetrievalSpend`; an exhausted
    daily budget also stops reranking (`budget`).
    (c) **A per-search spend ceiling**, `rerank.max_usd_per_search` (default $0.01, about
    ten times one Cohere v3.5 search): a search (one query and its candidates) whose
    ESTIMATED cost from the registry price exceeds it is not sent; it degrades to fused
    order with the reason `budget` (`diagnostics.rerank='budget'` in catodemy) rather than
    failing. The estimate only guards — it never prices anything — and a reported cost
    above the ceiling is logged so a stale registry price shows up.
    (d) **The retrieval models are a separate registry**, `catalog.retrieval_models`, not
    entries in `catalog.models`: that list is the user-facing chat menu (synced into
    `ai_models`, priced as ×N of the default, one `recommended` per task) and nobody picks a
    reranker in a chat. Each entry records what the drivers need (native dimensions,
    Matryoshka truncation, whether the provider honours `dimensions`, the query
    instruction, the guard price). A lane guard holds both lanes to entries of the right
    kind.
    (e) **The match-side text contract lives in the kit**: `Text\ArabicNormalizer` (+ its
    TypeScript twin `js/rag/normalize.ts`) is catodemy's folding byte for byte, including its
    2026-08-05 hamza-carrier ruling (ؤ/ئ → ء). Its constants are index DDL in every app that
    builds a `translate()` index from them, so changing the folding is an owner call AND a
    rebuild migration in each app — never an edit in the kit alone.
30. **Transcription is its own lane: words from one model, the clock from another —
    RULED 2026-10-15** (program manager for Saad: "always whatever is better"; the
    +$0.12 per audio hour is accepted). Trigger: catodemy's lecture transcripts rode the `documents` lane, asking
    `gemini-3.1-flash-lite` for strict-JSON segments WITH timestamps, and both halves
    came out wrong — English terms transliterated into Arabic letters (bad for search)
    and segment times that drift with window length. Measured 2026-10-15 on six
    5-minute Saudi-dialect programming-lecture clips (Java + Python, 2025 and 2026
    recordings, one noisy): a listening judge (`gemini-4-argon`, three shuffled runs,
    0-10) and segment-start error against Whisper large-v3 word times.
    (a) **The WORDS** come from an audio-input model asked for a FREE-TEXT verbatim
    transcript (dialect kept, English terms in Latin script, no timestamps):
    `google/gemini-3.8-flash` (reasoning low) — overall 8.8, English terms 8.8, at
    $0.13 per audio hour; fallback `google/gemini-3.1-flash-lite` (7.8 / 6.4, $0.07).
    For reference: 3.1-pro-preview 9.4 ($0.69), 3.5-flash 9.1 ($0.42), 3.5-flash-lite
    6.1 (ignores the Latin-script rule), the old JSON-segment call 5.6 / 1.8 ($0.12).
    (b) **The CLOCK** comes from a speech-to-text model's word timestamps on
    OpenRouter's `/audio/transcriptions` (`verbose_json`, word granularity), onto
    which the caller aligns the words: `elevenlabs/scribe-v2` — median 0.45 s, 4% of
    segments > 2 s, 0% > 5 s, $0.11/h; fallback `deepgram/nova-3` (0.35 s, 5.5%,
    $0.26/h). Rejected: hosted `whisper-large-v3-turbo` ($0.01/h) hallucinates on
    noisy audio (one clip's anchor rate 0.22, p90 error 42 s). The words model's own
    JSON times: 3.6 s median at 300 s windows, 45 s at 600 s.
    (c) Together ≈ **$0.24 per audio hour**, twice the old call's $0.12, for judge
    8.8 vs 5.6 and timing ~10x tighter. It is a NEW lane, so #28b's
    same-or-cheaper bar (which governs moving an existing default) does not bind it;
    the spend increase was accepted in the ruling. `documents` and `vision` are
    untouched: on images 3.8-flash measured 70% (#28a), so the ears and the eyes
    are different decisions.
    (d) The timing models are speech-to-text slugs, not chat models, so they are
    exempt from #28a's "every lane resolves to a catalog entry"; the words models
    are catalog entries and must carry `audio`.
    (e) The mechanics are the kit's (0.15.1): `Transcription\WordTimingClient` (the clock,
    usage rows in `ai_usage_events`) and `Transcription\TranscriptAligner` (the join). An
    app keeps its words prompt and glue.
31. **Model refresh: V4.1 Flash 1017 for words, Muse Ember for eyes — RULED 2026-12-03
    (Saad, approving a benchmark on real prod cases)**, superseding #28b's pins for the
    chat, authoring, vision and documents lanes. Transcription (#30) and embeddings (#29)
    are untouched. Shipped in kit v0.16.0.
    (a) **Chat** → **`deepseek/deepseek-v4.1-flash-1017`** (DeepSeek's dated Oct-17 V4.1
    Flash snapshot; $0.02/$0.20 per M, $0.001 cached read) at the unchanged `medium`
    effort. The 0731 pin's list rate had risen to $0.13/$0.23 since #28 measured it. The
    catalog entry **must** carry `provider_max_price` 0.05/0.30: unpinned, OpenRouter
    routed the benchmark to a $0.10/$0.50 host and the saving vanished. Fallbacks:
    `deepseek-v4-flash-0731`, then `z-ai/glm-5.3-flash` — both keep hosts under that cap,
    which rides the whole request. The model takes images on paper, but its cheap hosts
    refuse them, so the kit declares it text-only and images still go to `vision`. The
    app-facing `key` **`deepseek-fast` moves to 1017** (as it moved from the undated V4
    Flash to 0731 under #28): stored selections and `assistant.default_model_key` follow
    the default; the 0731 row stays in the menu under the new key `deepseek-fast-0731`.
    (b) **Authoring** → the same `deepseek/deepseek-v4.1-flash-1017`. On 3/3 real uqucc
    daily-quiz prompts it wrote correct, well-formed questions at ~$0.001 per draft against
    ~$0.048 on `deepseek-v4-pro-0813` (~50x). `glm-5.3-flash` was also clean;
    `minimax-m3.1-flash` and `qwen3.8-flash` leaked garbage tokens. V4 Pro 0813 stays in
    the catalog, pickable, and is an app's explicit `AI_KIT_AUTHORING_MODEL` if it wants
    the depth back. Authoring stays its own lane so the two can diverge again.
    (c) **Vision + documents** → **`meta/muse-ember`** ($0.10/$0.50; text, image, video,
    file and audio input; price cap = list price), with **`google/gemini-3.1-flash-lite`**
    (the #28 pin) as the fallback of both lanes. Measured on 5 real student photos + 5
    real Arabic PDF pages, clean and synthetically degraded (rotated / blurred / noisy /
    JPEG q45), two reps: Arabic-word agreement 0.94–0.99 for Muse against 0.89–0.99 for
    Gemini, ~25–35% cheaper per image; on native PDF input Muse also read text inside
    images (logos, a book cover) that Gemini skipped. The fallback is a caller-side retry
    (`*.fallback_model`), not a catalog `fallbacks` chain, because Muse's cap would price
    every Gemini host out of the same request.
    (d) **Audio does not move.** Muse was clearly worse at Arabic speech transcription, so
    the documents lane splits its ears from its eyes: **`documents.audio_model` /
    `audio_fallback_model`** (`Catalog::documentsAudioModel()` /
    `documentsAudioFallbackModel()`) keep the #28 pair, `gemini-3.1-flash-lite` then
    `gemini-3.5-flash-lite`. Anything the provider must hear goes there (or to the
    `transcription` lane for lecture recordings); audio is never sent at
    `documents.model`. At ruling time no kit path and no consuming app routed audio
    through `documents.model` (catodemy's transcriber reads the transcription lane).

32. **Client-side failover hop — PROPOSED 2026-12-04 by the ai-kit engineer, for the
    program manager's ruling** (catodemy AI audit 2026-12 §6). MEASURED (audit, prod
    logs): Oct 11–15, 24 catodemy turns failed "Application rate limited by AI provider"
    on `deepseek-v4-flash-0731`. DERIVED (catalog, offline — `ShippedChainPricingTest`):
    the catalog `fallbacks` ride OpenRouter's `models` chain under the PRIMARY's
    `provider.max_price`, and every fallback of 0731 lists above its 0.10/0.20 cap
    (GLM 5.3 Flash 0.15/0.50, V4 Pro 0.27/4.40), so the chain only serves while a host
    under the cap is up. Ruling proposed: a step refused for capacity (429, overloaded,
    connection failure, an open circuit breaker) hops to the next catalog fallback
    ITSELF, under that model's own routing, after `backoff_ms` (500), at most
    `max_hops` (2) — `ai-kit.gateway.failover.client_side`, default ON. A hop past a
    model whose breaker is open makes no request, so the next hop does not back off.
    Insufficient credits never hop. Right for every consumer: it only acts on a request that already
    failed, and only toward models the catalog already names as acceptable substitutes;
    a model without fallbacks behaves exactly as before.

33. **Tool names are snake_case, with a transition alias — APPROVED by the program
    manager 2026-12-04**. The fleet's prompts name tools in snake_case
    (`read_attachment`); laravel/ai and the kit's ClassifiedTool / AskUser called them by
    the PascalCase basename, and the model called names that did not exist. Now:
    `ToolName::canonical()` is the rule; ClassifiedTool and AskUser use it
    (`ai-kit.tools.canonical_names`, default true); `CanonicalToolName` gives any tool the
    same; **a `name()` the app declares always wins**. The step loop resolves a call by
    its exact name first, then by the ONE offered tool whose name folds to the same key
    (`ReadAttachment` ↔ `read_attachment` ↔ `readAttachment`) — so a call paused under
    the old name resumes, and a model echoing an old prompt still lands. The fold is
    independent of `chat.tool_errors` (QA M4), and a folded call is rewritten to the
    resolved tool's name before it runs, so frames, results and stored `tool_calls`
    carry ONE spelling. Two tools on one key are ambiguous: logged with every colliding
    name, treated as unknown. The ledger's action type stays the class basename (or the
    app's declared `name()`) via `ClassifiedTool::ledgerActionType()` — named so it never
    clashes with an app subclass's own `actionType()` (QA H1).
    **WIRE CHANGE for apps that do not opt in**: an app on ClassifiedTool / AskUser
    without its own `name()` now sends `delete_widget` / `ask_user` where it sent
    `DeleteWidget` / `AskUser` — in the provider request, the `tool {name}` frame, the
    approval card's `tool`, and stored `tool_calls`. A client or test that matched on
    the PascalCase name must match either (or set `canonical_names` false). Stored
    history keeps the old names and still resolves through the fold.

34. **The reply is the last step's text — PROPOSED 2026-12-04, for the program manager's
    ruling** (audit §2.2, the narration leak). `ReplyText` is the one rule: the text of
    the turn's LAST model step is the reply; earlier steps' text (said before a tool
    call — «خليني أدور…», "Let me check…") stays in `steps` and on the wire, never in the
    delivered reply. Stored `content`, `StreamResult::answer()` and `ReplyText::of()` all
    follow it; `StreamResult::$text`, the vendor's `$response->text` and every `steps`
    entry (content AND tool calls) are unchanged — with ONE exception, #36: a step the
    reply check re-requested is stored as its retry, because `steps` replay to the model
    as its own history and a stored promise would teach it the pattern being removed.
    The superseded promise is kept as evidence in the `reply_retried` flag (the check's
    name, on the usage row) and the `ai-kit: a reply check sent the step back once` log
    line (its closing sentence). A last step with no text falls back to
    the whole text (today's behaviour). Default ON (`ai-kit.chat.reply.final_step_only`)
    because it is right for every consumer: no app wants narration in a stored reply,
    a Telegram message or a `done` text, and the kit's own `groupSegments()` already
    files that text as process in the live view. What changes for an app that does not
    opt in: its stored assistant `content` for multi-step turns loses the pre-tool
    narration. Off restores the old content exactly.

35. **Tool failures are tool results — PROPOSED 2026-12-04, for the program manager's
    ruling** (audit §2.2). An unknown tool name or a throwing handler used to fail the
    whole turn; now the model gets a failed tool result ("Tool 'x' does not exist.
    Available tools: …" / "The tool 'x' failed (QueryException). Do not call it again
    with the same arguments…") and the loop goes on, bounded by the step budget like any
    step. Exception MESSAGES reach the model only for `tool_errors.expose` classes
    (argument-shaped: InvalidArgument, Domain, UnexpectedValue); anything else is named
    by class only — SQL and bindings never reach a model. Control-flow exceptions
    (stop, kill switch, budget, concurrency) always propagate. Flags `unknown_tool` /
    `tool_error` on the usage row. Default ON (`ai-kit.chat.tool_errors.enabled`)
    because a failed turn is never the better outcome for a user — the model can
    apologise, pick the right tool or answer without it — and the failure stays visible
    to operators in the log and the usage row. The same policy covers a tool that throws
    while an approval RESUMES (laravel/ai's resolveApprovalResults put the raw message
    in the tool result and swallowed control flow — QA H4).

36. **Reply checks: one retry per turn — PROPOSED 2026-12-04, for the program manager's
    ruling** (audit §2.5; S Grade confirmed the «سأفعل…» pattern). `ReplyCheck` is the
    kit's one seam for "this reply must not end the turn as written": checks run on a
    step that would end the turn; the first nudge re-requests that step ONCE with the
    nudge as a transient (never persisted) user message, and the retry REPLACES the
    step. One retry per agent invocation, shared across all checks; registrations are
    per turn (`ReplyChecks::register()` after `beginTurn`); an agent replaces the default
    list with `ConfiguresReplyChecks::replyChecks()` (`[]` = off for that agent). The
    retry is buffered: it is yielded at once after `StepRetried` only when it succeeded
    with text; a retry that fails (429, stream error, throw) or comes back blank is
    dropped, the original answer stands, and `reply_retry_dropped` names why (QA M3,
    H3). A retry that only calls tools keeps the streamed text as the lead-in of the
    action it announced (no `StepRetried`), so a turn that then pauses on an approval
    stores what the user read. The shipped default check, `AnnouncedActionCheck`, fires when the FINAL step's
    closing sentence announces an imminent action while tools were offered — earlier
    tool calls in the turn do not excuse it (QA M1: read the file, then «سأبدأ ترجمة
    الملف.»). Not promises (QA M2): deferrals, questions, negations («لن أ…», "can't"),
    invitations («اكتب…», «تفضل…», "feel free"), hand-offs to staff («للأستاذ», «المدرس
    يرد…», "pass it to your teacher"), offers («سأنتظر», «سأساعدك»); a negation counts
    only in the promise's own clause; «إن شاء الله» / «بعد قليل» are neutral; `…الآن`,
    «جاري…» and «سيتم…» count only with an action verb / noun / immediacy word; a colon
    and a question mark end a sentence. Default ON (`chat.reply_checks.enabled`)
    because the cost of a false positive is one cheap extra request and a re-worded
    answer, while a false negative is a paying user told "starting now" with nothing
    running. Flag `reply_retried` = the check's name.

37. **The `replace` wire frame — PROPOSED 2026-12-04, for the program manager's ruling**.
    New NON-terminal event `replace {text}`, at most once, after the last `delta` and
    before `beforeDone` frames and `done`: the reply is this text, not what streamed.
    Sent when an app's `StreamEventMapper::rewriteReply()` changed the reply, or when
    the final step was retried (#36 — its superseded text already streamed). Never sent
    empty, and never for a turn that paused on an approval card (its text is the card's
    lead-in; the resumed turn settles its own reply). `done`
    then carries `reply` (unless the app's payload set it), and the stored `content`
    is the replaced text (`steps` untouched). The rewritten text runs through copies of
    the app's text transformers. Safe for old clients: every client ignores unknown
    events, and both `done.reply` and the stored message carry the final text.

38. **Replaying prior user turns — PROPOSED 2026-12-04, for the program manager's
    ruling**. Default unchanged: history replays exactly what was stored. An agent that
    uses `ReplaysUserWords` (instead of laravel/ai's RemembersConversations) and returns
    false from `replayUserEnvelopes()` — or sets `conversations.replay_user_envelopes`
    false for all such agents — replays each prior user turn as its words PLUS the
    blocks its envelope marked to keep (`UserPromptEnvelope::wrap(..., keep: [...])`,
    attachment extractions), so a later «أكمل» never loses a file's contents.
    Envelopes that mark nothing (pre-0.17, legacy headers) replay whole: the kit cannot
    tell their evidence from their context.

39. **Trace retention 90 days — APPROVED by the owner 2026-12-04 (relayed by the program
    manager), at UQUCC's request; SUPERSEDES the 7–30 day window of owner decision #7**.
    `conversations.trace_retention_days` default 14 → 90. Why: the 2026-12 audit found
    `tool_calls` on 8 of ~1,700 catodemy assistant rows — DERIVED (code, not a prod
    query): catodemy pins 14 days (`AI_KIT_TRACE_RETENTION_DAYS`) and
    `ai-kit:prune-conversations` runs daily, so every row older than two weeks is
    content-only and last month's failures cannot be audited. Storage cost: traces are
    the encrypted `steps`/`attachments`/`meta` of assistant rows — ESTIMATE, not measured: a
    few KB per tool-using turn (retrieved passages dominate), so ~6x the 14-day
    footprint; for catodemy's volume that is tens of MB, not GB. Apps that pin their
    own value (catodemy does) keep it until they change it.

40. **Metering: outcomes, non-agent rows, titles — PROPOSED 2026-12-04, for the program
    manager's ruling**. (a) A completed turn's usage row keeps `status` `ok` and adds
    `context.outcome`: `max_steps` (the model still called tools on the loop's last
    step, or the wrap-up rescued an exhausted turn) or `empty` (the turn ran steps and
    has no reply text) — catodemy recorded its ~90 empty replies as plain `ok`. Not a new
    status (QA H2): apps bill and filter on `status` (S Grade waives the charge for any
    status outside its list), so a status change would have changed billing. A rejected
    approval is not `empty`. (b) `UsageEvent::record()` is the public seam
    for a non-agent call (embeddings, engines, transcription); it never fires
    `TurnUsageRecorded`. (c) laravel/ai's conversation-title call no longer folds into
    the first turn's spend: it runs on `conversations.title_model`, else the provider's
    configured cheapest model, else the chat lane (never the vendor's hard-coded
    `anthropic/claude-haiku-4.5`), writes its own `conversation_title` row, and titles
    from the user's words — the vendor sends `Str::limit($prompt, 500)`, which for a kit
    envelope is mostly context (`UserPromptEnvelope::titleText()`; the kit store cleans
    the vendor's fallback titles the same way). Known limit: the words are recovered
    from the LAST `wrap()` in the job / request (scoped, cleared between jobs); a caller
    that wraps twice before the agent stores the conversation gets the second wrap's
    words, or the raw truncated text. Same-user only; catodemy wraps once per turn.

41. **Reply language from the user's own words — PROPOSED 2026-12-04 from S Grade's
    measured misses (~12 Arabic teachers answered in English; catodemy has the same
    symptom), for the program manager's ruling**. `ReplyLanguage::detect()` ignores
    what the user pasted or quoted (fenced/inline code, URLs, `>` lines, quoted spans, a
    value after a line ending in ':', a pasted multiple-choice question's Latin text)
    and decides by the sentence FRAME, not the script: function words and request words
    per language count, every other word (a course or record name — catodemy's are
    Arabic — or a technical term) is neutral. "Explain chapter 3 of البرمجة 1" is
    English, «اشرح loop» Arabic; a line framed in Arabic beside one framed in English is
    Arabic (an Arabic ask around a pasted question); a tie, or Latin text with no
    English frame (Arabizi), is null and the account locale decides — never a confident
    guess. Known limit: the frame lists are finite; an English line the user pasted
    BESIDE an Arabic ask they wrote reads as a paste even when it was their own words. `ReplyLanguage::forTurn($prompt,
    $accountLocale)` reduces a kit envelope to the words first and falls back to the
    account locale when the words decide nothing (attachment-only, mixed, a keystroke).

## Deviation ledger

| Shipped (v0.3.x / PR #127–#128) | Owner ruling 2026-08-17 | Resolution |
|---|---|---|
| Approvals on kit Plan/WriteGate, `Approvable` rejected | **Revert** | ✅ Rework SHIPPED 2026-08-18 (pulled forward by Saad's 2026-08-18 ruling, ahead of v0.4.0); transitional module stays only until uqucc migrates off proposals; ✅ retired from the kit in v0.8.0 (2026-08-20) |
| Conversation encryption opt-in, uqucc plaintext | **Turn ON in uqucc** | `conversations.encrypt => true` in uqucc config (shipped with this record) |
| uqucc retention 7 days | **Restore ~90d** | `retention_days => 90` in uqucc config (shipped with this record) |
| Tool traces never persisted | **Restore encrypted 7–30d** | ✅ Kit side shipped 2026-08-18: traces encrypted + `trace_retention_days` window; apps enable on next kit bump |
| catodemy + s-grade migrations in parallel | **Restore s-grade rules** | s-grade last, combined jump, holiday window, ≥2 weeks clean catodemy prod |
| M2 dual-write reconciliation week skipped | Accepted (history imported as `cost_source: imported`) | One-time reconciliation of `ai_usage_events` vs the OpenRouter dashboard instead |
| M1 clean-week soak gate ignored | Superseded by rollout rule #15 | Gates live at app-migration boundaries (clean-prod window before the next app) |
| AskUser absent from milestones | Restore | Re-added to PLAN.md alongside the approvals rework |
| laravel/ai 1.0 store (kit PR #19): with `persist_tool_traces` off, a failed turn keeps its error in meta | #7 refinement, ruled by the coordinator 2026-09-28 (not an owner ruling) | Traces off = meta dropped **except an encrypted `error` string on failed turns** (1.0 records failed turns; the error says why the turn stopped, it is not a trace of what it did) |
