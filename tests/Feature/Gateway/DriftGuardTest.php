<?php

use Composer\InstalledVersions;
use Laravel\Ai\Ai;
use Laravel\Ai\Storage\DatabaseConversationStore;

/**
 * Pins the vendor sources ReasoningOpenRouterGateway hooks into. It copies
 * no vendor logic any more; it rewrites stream chunks before stock's loop
 * reads them and overrides a few seams. When laravel/ai changes any of
 * these files, this fails on purpose: upstream may have absorbed one of our
 * deltas (drop it), or changed a surface a hook leans on (re-check the hook).
 * After reconciling, refresh the hash here. Recorded against laravel/ai v1.6.0
 * (re-pinned 2026-12-12 from v1.2.2 after reading every changed file's diff:
 * a throwing tool handler is now wrapped in ToolExecutionException and
 * turned into a result inside the loop — ToolCallGuardLoop::failedToolResult()
 * unwraps it, re-throws control flow and masks the message; conversation
 * titles are a ConversationTitleAgent run whose agent events the usage
 * listeners skip; the store joins every step's text (`contentFor()`), which
 * EncryptedConversationStore overrides to keep 0.17's content; streams carry
 * ToolInput* events and a stream without a finish reason now ends the step
 * with StreamErrorException (ErrorCode: provider_unavailable); StepFailed
 * carries the failed step's usage, which the gateway puts on OpenRouter's
 * Error and the usage module adds to the interrupted row; an in-body 429 /
 * overload code now throws a failover-able exception, which
 * validateTextResponse() delegates to stock for. Earlier: v1.2.2 re-pinned
 * 2026-10-15 from v1.0.0 — the Retry-After retry the gateway opts out of,
 * and OpenRouter reasoning-details replay).
 *
 * composer.json requires `^1.6`. These sources are @internal upstream, so a
 * new minor is re-reviewed here before a kit release widens what apps get:
 * a release changing these files is exactly the alarm this test exists to
 * raise. (Versions below the rebase version skip, for a local install that
 * predates the constraint.)
 */
const DRIFT_GUARD_REBASED_ON = '1.6.0';

it('vendor gateway sources are unchanged since the fork was rebased', function () {
    $installed = ltrim((string) InstalledVersions::getPrettyVersion('laravel/ai'), 'v');

    if (version_compare($installed, DRIFT_GUARD_REBASED_ON, '<')) {
        $this->markTestSkipped(sprintf(
            'Drift guard pins laravel/ai v%s sources; v%s is older (prefer-lowest).',
            DRIFT_GUARD_REBASED_ON,
            $installed,
        ));
    }

    $pinned = [
        // processTextStream() runs this stock loop over chunks tapChunk()
        // rewrote first. It leans on: reasoning read from `reasoning` then
        // `reasoning_details` (DeepSeek `reasoning_content` is renamed to
        // `reasoning`); empty `content` skipped; the reasoning block closed
        // on non-empty content OR a `tool_calls` key (a fully held/swallowed
        // content chunk gets `tool_calls: []` to close it); every choice
        // chunk processed until the parser ends (the held leak tail is a
        // synthetic final chunk, emitted before TextEnd and tool calls);
        // and an Error frame returning null.
        'Gateway/OpenRouter/Concerns/HandlesTextStreaming.php' => '9337c4a5d6631137aacbf0bb387c929bacca8f9dd26a83b42b60bbd30e472392',
        'Gateway/OpenRouter/Concerns/ParsesTextResponses.php' => 'fc8d78a87e203e6fc3082f6ca4aaff35e5472cbc676c460d0042f8cf998aee15',
        'Gateway/OpenRouter/Concerns/BuildsTextRequests.php' => 'b144e5ae4c1c25172dcebb251795c4021871700a9a5be9e1ce55b927101bbd68',
        'Gateway/OpenRouter/Concerns/CreatesOpenRouterClient.php' => '0eb8db8712cf6fe41c50431047a3da6fdbc5b331268d63e60d9591a0b12af375',
        // Stock maps every audio attachment (Base64Audio, any StorableFile
        // Audio, an audio/* UploadedFile) to `input_audio`, routing the
        // format through audioFormat(), which the gateway overrides to be
        // tolerant; a missing mime reaches it as 'audio/mp3'.
        'Gateway/OpenRouter/Concerns/MapsAttachments.php' => 'a7c674a62ebf659cf320738033fe1b7bd30c8ccfb65bf9d394a8267f27f21689',
        // 1.2: assistant messages that carry tool calls replay the step's
        // reasoning_details (replayBlocks) — which the tap must leave intact.
        'Gateway/OpenRouter/Concerns/MapsMessages.php' => '9e9d729ca2fc6687a6772366bb901e33c2be5246d0e846ba76cc2954414f34c6',
        // Declares the audioFormat() the gateway overrides (also used by the
        // transcription endpoint, after its pcm-to-wav conversion).
        'Gateway/OpenRouter/OpenRouterGateway.php' => '820626a258fc9be638e85711c5d70de72776fa1eae4a9a56e36bd6f2e9b92e60',
        // InspectedStepResponse::from() copies every constructor field; a
        // field added upstream would be silently dropped by the re-wrap.
        'Gateway/StepResponse.php' => 'cde94246dc683e812224858ded01f6f342becd3134f5e5796eee8f462b2a3a71',
        'Gateway/OpenAiCompatible/Concerns/PerformsChatCompletionSteps.php' => '4df6344510ca5c812f2033e0ccde37ede205b2b67f9c274ac779a034ab0636ce',
        // parseServerSentEvents() is the tap point: the override delegates a
        // StreamTap's real body to it and rewrites what it yields.
        'Gateway/Concerns/ParsesServerSentEvents.php' => '6429c2393b9f9d3d1d6e6cee92d356bda84067151c3bca050635a6c06de7b649',
        // M2 additions — failover semantics the fallback chains and circuit
        // breaker ride on, and the event dispatch points metering listens to.
        'Promptable.php' => '1395b9b3739338d28c0b6da9cda9ed9fec754bc91c04795b2bc1b8205c8dd549',
        // overloadedStatusCodes() extends this trait's list; recordStepFailure()
        // relies on withErrorHandling() wrapping ConnectionException into
        // ProviderConnectionException (a FailoverableException).
        // 1.2: withErrorHandling() also retries once after a short Retry-After;
        // retryAfterSeconds() is overridden to keep the kit's single policy.
        'Gateway/Concerns/HandlesFailoverErrors.php' => '1025db8224c29b55544f6ff229a0ce2e58fb3e69619a7a7e160e88dd0ec1a898',
        'Providers/Concerns/GeneratesText.php' => 'e07b96125fbcbe76b4f223ee687a43dc7d4355472a279135a49fe138807c2666',
        'Providers/Concerns/StreamsText.php' => '9df52f79c8911cf30809f3d33cd6666fcfc35c07a72427f5f9bd0b2665aab9f9',
        // Unchanged since 1.2.3 (which swapped the #[WithoutIncrementing]
        // attribute for `public $incrementing = false` — same behaviour);
        // the 1.2.2 build stays accepted, harmlessly, under `^1.6`.
        'Models/Conversation.php' => [
            '0e51a0f5a3a8b8cfba83fd72dfb3dc30040071f124713420c96730706e0107ff', // 1.2.2
            '2eea28bcf94549a5a74d9f0eff6dd7749be038d12cc6e77695251eb8506e286e', // 1.2.3
        ],
        // M3 addition — EncryptedConversationStore extends this: it rides the
        // messageAttributes() / decoded() / userMessageFrom() seams and
        // reproduces resumePausedRow(), forgetReplayBlocks(),
        // storeApprovalResults() and paginateConversationMessages() with
        // sealing folded in. The per-method pins below say WHICH of those
        // moved; re-diff each flagged body against the kit's copy.
        'Storage/DatabaseConversationStore.php' => 'ada9b9d6ec60ee5ecfbe0797d358bf9871a3a0f68a98949a5aba9860a0e362f3',
        // Classified-approvals seam — ClassifiedTool derives its pause from
        // InteractsWithApprovals::needsApproval(), keys idempotency on the
        // toolCallId the loop passes to executeTool(), and ResumeDecisions/
        // ApprovalCards mirror Decision and PendingApproval shapes.
        'Gateway/TextGenerationLoop.php' => 'c3e1deee7174f713f3476e777a1e050d69f5ac807eca1e130269ac266f614327',
        // ToolCallGuardLoop (0.17.0) wraps executeTool() on the approval
        // resume path and relies on its catch/rethrow shape.
        'Gateway/Concerns/InvokesTools.php' => 'aa271b3fd9aaeb62e92be6484ad3ccd69f372920ab6fdab644409d37fac9895b',
        'Gateway/Concerns/HandlesToolApprovals.php' => '3cabc8792b157aa0d64506f0e167af507480613f1b3e073969fb73db16ff11be',
        'Concerns/InteractsWithApprovals.php' => '43aae01afae1d0662c7afaae3c8e48517b75bb717349991250c9ef5f4298b880',
        'Approvals/Decision.php' => '86911eb064ae9466677e4ac5ec270719718d8175b007d8db3d4cfdfcc15d4948',
        'Approvals/PendingApproval.php' => '7a3e4dcfe84cfa0f157ce2981515907b6b4c71915b2ce4ed383a76a2379900d3',
        // The 1.0 row shape paginateConversationMessages() hands out.
        'Storage/StoredMessage.php' => 'bd444fa99a8a5946e41591a5705e3c287649af8e7d29a4379eff274a7ffcbfb4',
        // Failed / stopped turns (Streaming\InterruptedTurns, TurnRunner's
        // stop, the mapper's pull past an in-stream Error). They lean on:
        // RememberConversation's catch storing the run context's
        // recordedResponse() with the exception (and only when the failure
        // propagates through its generator — hence the throw-in on stop);
        // RunContext dispatching StepFailed BEFORE the throw leaves the loop,
        // so seal() can recordStep() the interrupted step first; the loop
        // (pinned above) throwing StreamErrorException on the pull after an
        // Error event; StreamableAgentResponse handing out the very generator
        // the vendor is suspended in (so Generator::throw() lands there).
        'Middleware/RememberConversation.php' => '67ffb2a8e9433c91744a2446fe66d7e7b4200f8704aec818387d1c5f9ac216ca',
        'Gateway/RunContext.php' => 'df7c698ed9a701c98d03ee67dd0e11f1b710935325282ecf9159af519db5c08a',
        'Responses/StreamableAgentResponse.php' => '632b7c1d1cb7f3d15b5266807eda1bcbd235bd547137e18e9f03c2d662ffaecf',
        'Events/StepFailed.php' => '1d715c186d5f5ec20bf091d575ea6d8fe873c94cbed937b6329721b0ed4bc1d1',
        'Events/AgentFailed.php' => '80f4026f63ba6570b9832d245e2f81ae2dea3bca5a716da0656ff08c908dccf7',
        // 1.6 additions. ConversationTitle::isTitleAgent() recognises the
        // title run by this class, and isTitleCall() by its instructions'
        // opening (INSTRUCTION_PREFIX); ToolCallGuardLoop::unwrap() reads the
        // wrapper's `exception`; the gateway fills Error's `usage` property.
        'Agents/ConversationTitleAgent.php' => '294eb8b0d50ebce9cf36ad384ff890f14137baa38eb33e0ac67f91f7b27b1c82',
        'Exceptions/ToolExecutionException.php' => 'a1658705533b9cd198c689a66e4ea5d3bc6e4525db753c78c4c04842633edb3f',
        'Streaming/Events/Error.php' => 'd9931cc1a0c74b4f62c815c61c5414bd4ccc37b23420dcfd28de4798fc8ce8ae',
    ];

    $sourceRoot = dirname((new ReflectionClass(Ai::class))->getFileName());

    $drifted = [];

    foreach ($pinned as $file => $expected) {
        $path = "{$sourceRoot}/{$file}";

        if (! is_file($path)) {
            $drifted[] = "{$file} no longer exists";

            continue;
        }

        if (! in_array(hash_file('sha256', $path), (array) $expected, true)) {
            $drifted[] = "{$file} changed";
        }
    }

    expect($drifted)->toBe([], sprintf(
        "laravel/ai gateway sources drifted since the fork was rebased:\n  - %s\n\n".
        'Re-check ReasoningOpenRouterGateway against the new stock sources (did upstream '.
        'absorb a delta? change a surface a hook leans on, per the comments above?), '.
        'reconcile, then refresh the pinned hashes in %s.',
        implode("\n  - ", $drifted),
        __FILE__,
    ));
});

it('vendor conversation-store methods the encrypted store mirrors or rides are unchanged', function () {
    $installed = ltrim((string) InstalledVersions::getPrettyVersion('laravel/ai'), 'v');

    if (version_compare($installed, DRIFT_GUARD_REBASED_ON, '<')) {
        $this->markTestSkipped('Drift guard pins laravel/ai v'.DRIFT_GUARD_REBASED_ON.' sources.');
    }

    // Mirrored with sealing folded in — a change here means re-copying the
    // body into EncryptedConversationStore.
    $mirrored = [
        'resumePausedRow' => '724a9564237ec1fca6a417ecf123bc60c4b1451d6027ad68a12c1641bea5045e',
        'forgetReplayBlocks' => 'f48ab6b68d83fa6b0d052c6d65348e95c6745ab36081c2d09a980d199b1eadc7',
        'storeApprovalResults' => 'cb9a7c03f0efcb7415a3f01a6420df277ae4399fd306ce0b5316227b7d40b04a',
        'paginateConversationMessages' => '2ecd0368a3749b7721217f1298b91054d17c1d50790ef729951d1b203b6056f8',
    ];

    // Seams the store relies on: every JSON read goes through decoded(),
    // every insert through messageAttributes(), the user row's text and
    // attachments through userMessageFrom(), and nothing else UPDATEs rows.
    $ridden = [
        'decoded' => 'beadba41000f0b99b142cbb763533d0a313bd604ab1dacd53c96e07fcb8183ae',
        'decodedSteps' => '92173c95273bcc19e217d6ff0a3dc9b031d4b3c06fa28fc23919091e6e0bbfdc',
        'userMessageFrom' => '45100df4eed390e85ec5a14f0b3ee2eea838ecd74b8e0db22dd9d60eeeade12f',
        'messageAttributes' => 'b3eb739c6f3356a4f088249a5eb88a10bd95b7a61a50bc64105a2d94282512d8',
        'storeUserMessage' => 'af62099410d8b819d8f2be47a6b066f2520930aef56b44f4db5dc2828df010b5',
        'storeAssistantMessage' => '68e37506d379609db118398b30cfa87879a8f223143c252198dd5fcfaf920bdf',
        'getLatestConversationMessages' => '513a0b3ff3f5e73701019075019e49a10988cbb9a0793c1e5702c782841aae7e',
        'pendingApprovalsFor' => '6ab488874fbccba7df85cb450d6e9abe78d56672046c638112e310e6f173e83e',
        // Overridden to keep 0.17's content (the response's text); a new
        // body is a new rule for what a row's content is.
        'contentFor' => 'caece9740bf4fe9b3f3b04cb6a9cc52c433cf96c6aaaff8efca9fef088c5851f',
    ];

    $drifted = [];

    foreach ([...$mirrored, ...$ridden] as $method => $expected) {
        $reflection = new ReflectionMethod(DatabaseConversationStore::class, $method);
        $source = implode('', array_slice(
            file((string) $reflection->getFileName()),
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1,
        ));

        if (hash('sha256', $source) !== $expected) {
            $drifted[] = (isset($mirrored[$method]) ? 'mirrored ' : 'seam ').$method.'()';
        }
    }

    // A new vendor method that writes rows would bypass the store's sealing.
    $updates = substr_count((string) file_get_contents((string) (new ReflectionClass(DatabaseConversationStore::class))->getFileName()), '->update(');

    expect($drifted)->toBe([], "DatabaseConversationStore drifted:\n  - ".implode("\n  - ", $drifted)."\n\nReconcile EncryptedConversationStore, then refresh the hashes in ".__FILE__)
        ->and($updates)->toBe(4, 'DatabaseConversationStore gained or lost an UPDATE (3 on messages + touchConversation) — make sure EncryptedConversationStore seals it.');
});
