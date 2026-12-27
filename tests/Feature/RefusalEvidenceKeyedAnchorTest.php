<?php

declare(strict_types=1);

use Fissible\Verdict\Actions\ActionContext;
use Fissible\Verdict\Actions\ActionEnvelope;
use Fissible\Verdict\Actions\ActionProposal;
use Fissible\Verdict\Actions\InvocationContext;
use Fissible\Verdict\Approvals\ApprovalExecutionContext;
use Fissible\Verdict\Approvals\ApprovalManager;
use Fissible\Verdict\Approvals\ApprovalOutcome;
use Fissible\Verdict\Approvals\ApprovalTransition;
use Fissible\Verdict\Approvals\ApproverProvenanceRelease;
use Fissible\Verdict\Approvals\ApproverSummaryMaterializer;
use Fissible\Verdict\Approvals\ConsumedBindingGuard;
use Fissible\Verdict\Approvals\ConsumedBindingGuardScheme;
use Fissible\Verdict\Approvals\InMemoryApprovalReceiptStore;
use Fissible\Verdict\Approvals\InMemoryConsumedBindingGuardStore;
use Fissible\Verdict\Approvals\IssuanceRefusalReason;
use Fissible\Verdict\Capabilities\Capability;
use Fissible\Verdict\Context\ContextReleaseManager;
use Fissible\Verdict\Contracts\ApprovalReceiptStore;
use Fissible\Verdict\Contracts\Clock;
use Fissible\Verdict\Contracts\EvidenceWriter;
use Fissible\Verdict\Contracts\RecordsApprovalRefusals;
use Fissible\Verdict\Decisions\Decision;
use Fissible\Verdict\Decisions\Evaluation;
use Fissible\Verdict\Decisions\EvaluationStage;
use Fissible\Verdict\Evidence\ApprovalLane;
use Fissible\Verdict\Evidence\ApprovalOperationEvidence;
use Fissible\Verdict\Evidence\ApprovalRefusalEvidence;
use Fissible\Verdict\Evidence\ContextReleaseEvidence;
use Fissible\Verdict\Evidence\DatabaseEvidenceRecorder;
use Fissible\Verdict\Evidence\DecisionEvidence;
use Fissible\Verdict\Evidence\Events\EvidenceWriteFailed;
use Fissible\Verdict\Evidence\ProvenanceDerivation;
use Fissible\Verdict\Evidence\ProvenanceEntry;
use Fissible\Verdict\Testing\AllowAllApprovalAuthorizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Event;

// #528 — the refusal audit record (ADR 0039 #10/#15) anchored on the KEYLESS binding digest regardless
// of keyed mode. A deployment that enabled verdict.approvals.consumed_binding_guard to take
// offline-guessable digests out of its database got them back in verdict_approval_refusals, for exactly
// the bindings that matter (consumed-and-replayed). The contract these tests pin:
//   - with a scheme whose active key is set, every refusal anchors on that key's HMAC digest — the same
//     digest the guard store writes for the binding — and records the algorithm and key version;
//   - with no scheme, or a scheme whose active key is null, the keyless anchor is unchanged and the
//     metadata is null;
//   - a keyed scheme whose active secret cannot be read still refuses the issuance, records NOTHING, and
//     alerts via EvidenceWriteFailed: falling back to the keyless digest would silently reintroduce the
//     exposure keyed mode exists to remove;
//   - the database recorder stores algorithm/key_version in new nullable columns (an add_* stub), and
//     still records the anchored row on a table not yet migrated (rolling upgrade);
//   - the container wires the configured scheme into ApprovalManager.

const RK_TC = 'tool-call-528';
const RK_CAP = 'orders.cancel';
const RK_SECRET_1 = 'a-secret-of-at-least-thirty-two-characters';
const RK_SECRET_2 = 'another-secret-of-adequate-key-length-here';

function rkKeyedScheme(): ConsumedBindingGuardScheme
{
    return new ConsumedBindingGuardScheme(['v1' => RK_SECRET_1, 'v2' => RK_SECRET_2], 'v2');
}

function rkManager(
    ApprovalReceiptStore $store,
    EvidenceWriter $evidence,
    ?ConsumedBindingGuardScheme $scheme,
    ?Dispatcher $events = null,
): ApprovalManager {
    return new ApprovalManager(
        receipts: $store,
        executionContext: app(ApprovalExecutionContext::class),
        clock: app(Clock::class),
        approverProvenance: app(ApproverProvenanceRelease::class),
        invocations: app(InvocationContext::class),
        defaultTtlSeconds: 900,
        authorizer: new AllowAllApprovalAuthorizer,
        summaries: new ApproverSummaryMaterializer(app(ContextReleaseManager::class)),
        evidence: $evidence,
        events: $events,
        consumedBindingGuardScheme: $scheme,
    );
}

/** A strict capability: with no approver release policy registered, issuance refuses SummaryNotReleased. */
function rkCapability(bool $strict = false): Capability
{
    $capability = Capability::usingPolicy(RK_CAP, 'cancel', fn (ActionEnvelope $e): array => $e->proposal->arguments)
        ->executionTarget(acceptTestSnapshot('rk-target'))
        ->requiresConfirmation(
            bindUsing: fn (ActionEnvelope $e, array $target): array => ['bound_order' => $target['order_id']],
            reason: 'Confirm this cancellation.',
        )
        ->describeForApprover(fn (ActionEnvelope $e, mixed $t, array $b): string => "Cancel order #{$b['bound_order']}");

    return $strict ? $capability->requiresAttestedIssuance() : $capability;
}

function rkEvaluation(Capability $capability, int $orderId = 5280): Evaluation
{
    return new Evaluation(
        ActionEnvelope::wrap(
            new ActionProposal(RK_CAP, ['order_id' => $orderId], RK_TC),
            new ActionContext(actor: 'customer:72', approvalContext: ['tenant_id' => 'store-1']),
        ),
        $capability,
        ['order_id' => $orderId],
        Decision::requireConfirmation('Confirm.'),
        EvaluationStage::Execution,
    );
}

/** Captures every recordApprovalRefusal() call verbatim. */
function rkCapturingWriter(): EvidenceWriter
{
    return new class implements EvidenceWriter, RecordsApprovalRefusals
    {
        /** @var list<ApprovalRefusalEvidence> */
        public array $refusals = [];

        public function record(DecisionEvidence $evidence): void {}

        public function recordRelease(ContextReleaseEvidence $evidence): void {}

        public function recordProvenance(ProvenanceEntry $entry): void {}

        public function recordDerivation(ProvenanceDerivation $derivation): void {}

        public function recordApprovalOperation(ApprovalOperationEvidence $evidence): void {}

        public function recordApprovalRefusal(ApprovalRefusalEvidence $evidence): void
        {
            $this->refusals[] = $evidence;
        }
    };
}

/**
 * Drives a binding to PreviouslyConsumed through a store that writes guards under $scheme, then replays it.
 *
 * @return array{transition: ApprovalTransition, guards: InMemoryConsumedBindingGuardStore, bindingFingerprint: string}
 */
function rkReplayConsumed(EvidenceWriter $writer, ?ConsumedBindingGuardScheme $scheme): array
{
    $guards = new InMemoryConsumedBindingGuardStore;
    $store = new InMemoryApprovalReceiptStore(guards: $guards, scheme: $scheme);
    $manager = rkManager($store, $writer, $scheme);
    $evaluation = rkEvaluation(rkCapability());

    $issued = $manager->issue($evaluation);
    expect($issued->outcome)->toBe(ApprovalOutcome::Issued);
    $receipt = $issued->receipt ?? throw new RuntimeException('An issued transition carries its receipt.');
    $at = app(Clock::class)->now();
    expect($store->approve($receipt->id, RK_TC, 'human', $at)->outcome)->toBe(ApprovalOutcome::Approved)
        ->and($store->consume(RK_TC, $receipt->bindingFingerprint, $at)->outcome)->toBe(ApprovalOutcome::Consumed);
    $store->pruneConsumedPayload($at->modify('+1 day'));

    return [
        'transition' => $manager->issue($evaluation),
        'guards' => $guards,
        'bindingFingerprint' => $receipt->bindingFingerprint,
    ];
}

function rkRefusalsTable(): string
{
    return (string) config('verdict.evidence.refusals_table', 'verdict_approval_refusals');
}

function rkCreateRefusalsTable(bool $migrated = true): void
{
    $schema = app(DatabaseManager::class)->connection()->getSchemaBuilder();
    $schema->dropIfExists(rkRefusalsTable());
    (require __DIR__.'/../../database/migrations/create_verdict_approval_refusals_table.php.stub')->up();

    if ($migrated) {
        (require __DIR__.'/../../database/migrations/add_scheme_to_verdict_approval_refusals_table.php.stub')->up();
    }
}

function rkRefusal(string $digestHex, ?string $algorithm = null, ?string $keyVersion = null, string $at = '2026-12-27 12:00:00'): ApprovalRefusalEvidence
{
    return new ApprovalRefusalEvidence(
        lane: ApprovalLane::Confirmation,
        reason: IssuanceRefusalReason::PreviouslyConsumed,
        capability: RK_CAP,
        bindingDigest: $digestHex,
        occurredAt: new DateTimeImmutable($at, new DateTimeZone('UTC')),
        invocationId: 'inv-528',
        algorithm: $algorithm,
        keyVersion: $keyVersion,
    );
}

afterEach(function (): void {
    app(DatabaseManager::class)->connection()->getSchemaBuilder()->dropIfExists(rkRefusalsTable());
});

// ── the anchor ───────────────────────────────────────────────────────────────────────────────────────────

it('anchors a replay refusal on the active key\'s HMAC — the digest the guard store wrote — under keyed mode', function (): void {
    $writer = rkCapturingWriter();
    ['transition' => $refused, 'guards' => $guards, 'bindingFingerprint' => $binding] = rkReplayConsumed($writer, rkKeyedScheme());

    $keyed = ConsumedBindingGuard::keyed(RK_TC, RK_CAP, $binding, RK_SECRET_2);
    $keyless = bin2hex(ConsumedBindingGuard::digest(RK_TC, RK_CAP, $binding));

    expect($refused->outcome)->toBe(ApprovalOutcome::IssuanceRefused)
        ->and($refused->refusalReason)->toBe(IssuanceRefusalReason::PreviouslyConsumed)
        ->and($writer->refusals)->toHaveCount(1);

    $evidence = $writer->refusals[0];

    expect($evidence->bindingDigest)->toBe(bin2hex($keyed))
        ->and($evidence->algorithm)->toBe(ConsumedBindingGuard::ALGORITHM_KEYED)
        ->and($evidence->keyVersion)->toBe('v2')
        // The anchor is the guard row's own digest, so the two records correlate under the key...
        ->and($guards->lookup($keyed))->not->toBeNull()
        // ...and the offline-guessable keyless digest appears nowhere in the refusal record.
        ->and(json_encode($evidence, JSON_THROW_ON_ERROR))->not->toContain($keyless);
});

it('anchors a pre-condition refusal on the active keyed digest too, not only a replay', function (): void {
    $writer = rkCapturingWriter();
    $evaluation = rkEvaluation(rkCapability(strict: true));

    $refused = rkManager(new InMemoryApprovalReceiptStore(scheme: rkKeyedScheme()), $writer, rkKeyedScheme())->issue($evaluation);

    expect($refused->refusalReason)->toBe(IssuanceRefusalReason::SummaryNotReleased)
        ->and($writer->refusals)->toHaveCount(1)
        ->and($writer->refusals[0]->algorithm)->toBe(ConsumedBindingGuard::ALGORITHM_KEYED)
        ->and($writer->refusals[0]->keyVersion)->toBe('v2');

    // Recompute the anchor from the binding the manager fingerprinted, independently of the record.
    $issuedElsewhere = rkManager(new InMemoryApprovalReceiptStore, rkCapturingWriter(), null)->issue(rkEvaluation(rkCapability()));
    $binding = $issuedElsewhere->receipt?->bindingFingerprint ?? throw new RuntimeException('Expected a receipt.');

    expect($writer->refusals[0]->bindingDigest)->toBe(bin2hex(ConsumedBindingGuard::keyed(RK_TC, RK_CAP, $binding, RK_SECRET_2)));
});

it('keeps the keyless anchor and null metadata when no key is active', function (?ConsumedBindingGuardScheme $scheme): void {
    $writer = rkCapturingWriter();
    ['transition' => $refused, 'bindingFingerprint' => $binding] = rkReplayConsumed($writer, $scheme);

    expect($refused->refusalReason)->toBe(IssuanceRefusalReason::PreviouslyConsumed)
        ->and($writer->refusals)->toHaveCount(1)
        ->and($writer->refusals[0]->bindingDigest)->toBe(bin2hex(ConsumedBindingGuard::digest(RK_TC, RK_CAP, $binding)))
        ->and($writer->refusals[0]->algorithm)->toBeNull()
        ->and($writer->refusals[0]->keyVersion)->toBeNull();
})->with([
    'no scheme (the default)' => [null],
    'keys retained, none active' => [new ConsumedBindingGuardScheme(['v1' => RK_SECRET_1], null)],
]);

it('still refuses but records nothing — never a keyless fallback — when the active secret cannot be read', function (): void {
    Event::fake([EvidenceWriteFailed::class]);
    $writer = rkCapturingWriter();
    $unreadable = new ConsumedBindingGuardScheme(['v1' => ''], 'v1');

    $refused = rkManager(new InMemoryApprovalReceiptStore, $writer, $unreadable, app(Dispatcher::class))
        ->issue(rkEvaluation(rkCapability(strict: true)));

    expect($refused->outcome)->toBe(ApprovalOutcome::IssuanceRefused)
        ->and($refused->refusalReason)->toBe(IssuanceRefusalReason::SummaryNotReleased)
        ->and($writer->refusals)->toBe([]);

    Event::assertDispatched(EvidenceWriteFailed::class);
});

it('wires the configured scheme into the container-resolved ApprovalManager', function (): void {
    config(['verdict.approvals.consumed_binding_guard' => ['active_key' => 'v1', 'keys' => ['v1' => RK_SECRET_1]]]);
    $writer = rkCapturingWriter();
    // EvidenceWriter is a scoped binding: drop the scoped instances FIRST, or the bound writer goes with them.
    app()->forgetScopedInstances();
    app()->instance(EvidenceWriter::class, $writer);

    $refused = app(ApprovalManager::class)->issue(rkEvaluation(rkCapability(strict: true)));

    expect($refused->refusalReason)->toBe(IssuanceRefusalReason::SummaryNotReleased)
        ->and($writer->refusals)->toHaveCount(1)
        ->and($writer->refusals[0]->algorithm)->toBe(ConsumedBindingGuard::ALGORITHM_KEYED)
        ->and($writer->refusals[0]->keyVersion)->toBe('v1');
});

// ── the evidence value ───────────────────────────────────────────────────────────────────────────────────

it('requires the algorithm and key version together, and serializes them', function (): void {
    $digest = hash('sha256', 'binding');

    expect(fn () => rkRefusal($digest, algorithm: ConsumedBindingGuard::ALGORITHM_KEYED))->toThrow(InvalidArgumentException::class)
        ->and(fn () => rkRefusal($digest, keyVersion: 'v1'))->toThrow(InvalidArgumentException::class);

    expect(rkRefusal($digest, ConsumedBindingGuard::ALGORITHM_KEYED, 'v1')->toArray())
        ->toMatchArray(['binding_digest' => $digest, 'algorithm' => ConsumedBindingGuard::ALGORITHM_KEYED, 'key_version' => 'v1'])
        ->and(rkRefusal($digest)->toArray())
        ->toMatchArray(['algorithm' => null, 'key_version' => null]);
});

it('still constructs a refusal record from the pre-#528 arguments, as keyless', function (): void {
    $evidence = new ApprovalRefusalEvidence(
        ApprovalLane::Confirmation,
        IssuanceRefusalReason::PreviouslyConsumed,
        RK_CAP,
        hash('sha256', 'binding'),
        new DateTimeImmutable('2026-12-27 12:00:00'),
        null,
    );

    expect($evidence->algorithm)->toBeNull()
        ->and($evidence->keyVersion)->toBeNull();
});

// ── the database recorder ────────────────────────────────────────────────────────────────────────────────

it('stores the scheme metadata with the anchored row, and keeps it across a deduplicated repeat', function (): void {
    rkCreateRefusalsTable();
    $recorder = new DatabaseEvidenceRecorder(connection: app(DatabaseManager::class)->connection(), refusalsTable: rkRefusalsTable());
    $keyed = bin2hex(ConsumedBindingGuard::keyed(RK_TC, RK_CAP, str_repeat('b', 64), RK_SECRET_2));
    $keyless = hash('sha256', 'a keyless binding');

    $recorder->recordApprovalRefusal(rkRefusal($keyed, ConsumedBindingGuard::ALGORITHM_KEYED, 'v2'));
    $recorder->recordApprovalRefusal(rkRefusal($keyed, ConsumedBindingGuard::ALGORITHM_KEYED, 'v2', '2026-12-27 12:05:00'));
    $recorder->recordApprovalRefusal(rkRefusal($keyless));

    $rows = app(DatabaseManager::class)->connection()->table(rkRefusalsTable())->get()->keyBy('binding_digest');

    expect($rows)->toHaveCount(2)
        ->and((int) $rows[$keyed]->attempt_count)->toBe(2)
        ->and($rows[$keyed]->algorithm)->toBe(ConsumedBindingGuard::ALGORITHM_KEYED)
        ->and($rows[$keyed]->key_version)->toBe('v2')
        ->and($rows[$keyless]->algorithm)->toBeNull()
        ->and($rows[$keyless]->key_version)->toBeNull();
});

it('still records the anchored row on a refusals table that has not been migrated yet', function (): void {
    rkCreateRefusalsTable(migrated: false);
    $recorder = new DatabaseEvidenceRecorder(connection: app(DatabaseManager::class)->connection(), refusalsTable: rkRefusalsTable());
    $keyed = bin2hex(ConsumedBindingGuard::keyed(RK_TC, RK_CAP, str_repeat('b', 64), RK_SECRET_2));

    $recorder->recordApprovalRefusal(rkRefusal($keyed, ConsumedBindingGuard::ALGORITHM_KEYED, 'v2'));

    $row = app(DatabaseManager::class)->connection()->table(rkRefusalsTable())->first();

    expect($row?->binding_digest)->toBe($keyed)
        ->and((int) $row?->attempt_count)->toBe(1);
});

it('adds the scheme columns idempotently to the configured refusals table, and drops them on rollback', function (): void {
    config(['verdict.evidence.refusals_table' => 'custom_refusals_528']);
    $schema = app(DatabaseManager::class)->connection()->getSchemaBuilder();
    $schema->dropIfExists('custom_refusals_528');
    (require __DIR__.'/../../database/migrations/create_verdict_approval_refusals_table.php.stub')->up();
    $migration = require __DIR__.'/../../database/migrations/add_scheme_to_verdict_approval_refusals_table.php.stub';

    $migration->up();
    $migration->up(); // a re-run is a no-op, not a duplicate-column error

    expect($schema->hasColumns('custom_refusals_528', ['algorithm', 'key_version']))->toBeTrue();

    $migration->down();
    $migration->down();

    expect($schema->hasColumn('custom_refusals_528', 'algorithm'))->toBeFalse()
        ->and($schema->hasColumn('custom_refusals_528', 'key_version'))->toBeFalse()
        ->and($schema->hasColumn('custom_refusals_528', 'binding_digest'))->toBeTrue();

    $schema->dropIfExists('custom_refusals_528');
});
