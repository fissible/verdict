<?php

declare(strict_types=1);

use Fissible\Verdict\Actions\ActionContext;
use Fissible\Verdict\Actions\ActionEnvelope;
use Fissible\Verdict\Actions\ActionProposal;
use Fissible\Verdict\Actions\InvocationContext;
use Fissible\Verdict\Approvals\ApproverAudience;
use Fissible\Verdict\Approvals\ApproverProvenanceRelease;
use Fissible\Verdict\Approvals\ApproverSummaryMaterializer;
use Fissible\Verdict\Approvals\ProposalProvenance;
use Fissible\Verdict\Approvals\ProvenanceDisclosure;
use Fissible\Verdict\Approvals\UpstreamSource;
use Fissible\Verdict\Capabilities\Capability;
use Fissible\Verdict\Context\ContextChannel;
use Fissible\Verdict\Context\ContextReleaseManager;
use Fissible\Verdict\Context\DataClass;
use Fissible\Verdict\Context\ReleasePolicy;
use Fissible\Verdict\Context\Source;
use Fissible\Verdict\Context\Trust;
use Fissible\Verdict\Contracts\AttestsIssuance;
use Fissible\Verdict\Contracts\Clock;
use Fissible\Verdict\Contracts\EvidenceRecorder;
use Fissible\Verdict\Contracts\ReviewRequestStore;
use Fissible\Verdict\Contracts\ReviewStatusReader;
use Fissible\Verdict\Decisions\Decision;
use Fissible\Verdict\Decisions\Evaluation;
use Fissible\Verdict\Decisions\EvaluationStage;
use Fissible\Verdict\Evidence\ApprovalLane;
use Fissible\Verdict\Evidence\ContextReleaseEvidence;
use Fissible\Verdict\Evidence\DerivationKind;
use Fissible\Verdict\Evidence\InMemoryEvidenceRecorder;
use Fissible\Verdict\Evidence\ProvenanceEntry;
use Fissible\Verdict\Evidence\ProvenanceLedger;
use Fissible\Verdict\Facades\Verdict;
use Fissible\Verdict\Reviews\DatabaseReviewRequestStore;
use Fissible\Verdict\Reviews\DatabaseReviewStatusReader;
use Fissible\Verdict\Reviews\InMemoryReviewRequestStore;
use Fissible\Verdict\Reviews\InMemoryReviewStatusReader;
use Fissible\Verdict\Reviews\ReviewManager;
use Fissible\Verdict\Reviews\ReviewOutcome;
use Fissible\Verdict\Reviews\ReviewRequest;
use Fissible\Verdict\Reviews\ReviewStatus;
use Fissible\Verdict\Reviews\ReviewStatusView;
use Fissible\Verdict\Reviews\ReviewTransition;
use Fissible\Verdict\Reviews\StoreBackedReviewStatusReader;
use Fissible\Verdict\Support\ApproverSummary;
use Fissible\Verdict\Testing\AllowAllReviewAuthorizer;
use Fissible\Verdict\Tests\Support\FrozenClock;
use Illuminate\Database\DatabaseManager;

// #469 — ADR 0035 §3 lists the provenance disclosure (ADR 0026) among a review request's review MATERIAL,
// materialized at issuance through the application's approver release route. Two gaps kept a reviewer
// surface from rendering it:
//   1. ReviewManager::issue() hard-coded provenance: null, so no request ever carried a disclosure;
//   2. ReviewStatusView (ADR 0035 §4) exposed no provenance, so a queue built on ReviewStatusReader could
//      not show one without reading around the reader (which ADR 0031 forbids).
// Review is asynchronous: unlike the confirmation lane, where the approver reads provenance on the live
// challenge, the reader IS the reviewer's only surface. The contract these tests pin:
//   - issuance captures the disclosure exactly as the confirmation lane does — through
//     ApproverProvenanceRelease, keyed on the invocation and ProposalAnchor::for(arguments) — on both the
//     ordinary and the strict (attested, issueAdmitted) path, and the container wires it;
//   - the capture is a snapshot: re-issuing an existing binding returns the original disclosure, and reads
//     never re-run the release;
//   - ReviewStatusView carries the released ProposalProvenance (states, source descriptors, counts; never
//     content or content fingerprints) as a trailing optional `provenance`;
//   - null means no usable captured disclosure: never captured (a manager without the release route, a
//     request issued before capture) or a stored payload that no longer hydrates. It stays distinct from
//     Unknown ("captured; nothing declared") and Unreleased ("no approver route registered").

const REV_PROV_INVOCATION = 'invocation-469';

/** Multi-key and deliberately NOT in canonical key order: the anchor must be order-insensitive. */
const REV_PROV_ARGUMENTS = ['reason' => 'fraud', 'order_id' => 4690];

function revProvApproverPolicy(DataClass ...$allowed): void
{
    Verdict::releasePolicy(
        ReleasePolicy::between(ApproverAudience::source(), ApproverAudience::destination())
            ->allow(...($allowed === [] ? [DataClass::Internal] : $allowed))
            ->whenTrustIs(Trust::Untrusted, Trust::Trusted),
    );
}

function revProvUpstream(
    string $name,
    DataClass $dataClass = DataClass::Internal,
    string $invocation = REV_PROV_INVOCATION,
): ProvenanceEntry {
    return app(ProvenanceLedger::class)->record(
        correlationId: $invocation,
        source: Source::external($name),
        trust: Trust::Untrusted,
        dataClass: $dataClass,
        channel: ContextChannel::RetrievedDocument,
        content: "upstream content from {$name}",
    );
}

/**
 * Records a proposal entry whose content is $arguments in REVERSED key order (canonically the same
 * content), declared as derived from $parents.
 *
 * @param  array<string, mixed>  $arguments
 * @param  list<string>  $parents  parent content fingerprints
 */
function revProvDeclareProposal(array $arguments, array $parents, string $invocation = REV_PROV_INVOCATION): ProvenanceEntry
{
    $ledger = app(ProvenanceLedger::class);
    $proposal = $ledger->record(
        correlationId: $invocation,
        source: Source::application('assistant'),
        trust: Trust::Untrusted,
        dataClass: DataClass::Internal,
        channel: ContextChannel::ApplicationContext,
        content: array_reverse($arguments, true),
    );
    $ledger->declareDerivation(
        correlationId: $invocation,
        childContentFingerprint: $proposal->contentFingerprint,
        parentContentFingerprints: $parents,
        kind: DerivationKind::Summarized,
    );

    return $proposal;
}

/**
 * The capability's resolved target deliberately differs from the proposal arguments, so an anchor
 * computed over the target (or the binding) instead of the arguments cannot match the ledger.
 *
 * @param  array<string, mixed>  $arguments
 */
function revProvEvaluation(array $arguments = REV_PROV_ARGUMENTS, bool $strict = false): Evaluation
{
    $capability = Capability::usingPolicy(
        'orders.cancel',
        'update',
        fn (ActionEnvelope $envelope): array => ['resolved_order' => $envelope->proposal->arguments['order_id']],
    )->executionTarget(acceptTestSnapshot('review-provenance-target'))
        ->requiresConfirmation(
            bindUsing: fn (ActionEnvelope $envelope, array $target): array => ['bound_order' => $target['resolved_order']],
            reason: 'Confirm this action.',
        );

    if ($strict) {
        $capability = $capability
            ->describeForApprover(fn (ActionEnvelope $e, mixed $t, array $b): string => "Cancel order #{$b['bound_order']}")
            ->requiresAttestedIssuance();
    }

    return new Evaluation(
        ActionEnvelope::wrap(
            new ActionProposal('orders.cancel', $arguments, 'tool-call-469'),
            new ActionContext(actor: 'customer:72', approvalContext: ['tenant_id' => 'store-1']),
        ),
        $capability,
        ['resolved_order' => $arguments['order_id']], // the resolved target, deliberately not the arguments
        Decision::requireReview('A human must review this cancellation.'),
        EvaluationStage::Proposal,
    );
}

/**
 * Issues through the CONTAINER-resolved manager — the wiring an application actually gets. A null
 * $invocation issues outside any invocation frame.
 */
function revProvIssue(
    ReviewRequestStore $store,
    ?string $invocation = REV_PROV_INVOCATION,
    ?Evaluation $evaluation = null,
): ReviewTransition {
    app()->instance(ReviewRequestStore::class, $store);
    app()->forgetScopedInstances();

    $issue = fn (): ReviewTransition => app(ReviewManager::class)->issue($evaluation ?? revProvEvaluation());

    return $invocation === null ? $issue() : app(InvocationContext::class)->within($invocation, $issue);
}

function revProvIssued(ReviewTransition $transition): ReviewRequest
{
    expect($transition->outcome)->toBe(ReviewOutcome::Issued)
        ->and($transition->request)->not->toBeNull();

    return $transition->request ?? throw new RuntimeException('An issued transition carries its request.');
}

/** A manager built directly WITHOUT the approver release route, but with an invocation context. */
function revProvManagerWithoutRelease(ReviewRequestStore $store): ReviewManager
{
    return new ReviewManager(
        reviews: $store,
        clock: app(Clock::class), // the container's clock, so a later container-resolved re-issue agrees on time
        authorizer: new AllowAllReviewAuthorizer,
        invocations: app(InvocationContext::class),
    );
}

/**
 * The review id column is CHAR(64) and real ids are Str::random(64); PostgreSQL space-pads a shorter
 * CHAR value on read, so fixtures use full-width ids or the round-trip would differ by engine.
 */
function revProvId(string $name): string
{
    return str_pad($name, 64, '0');
}

function revProvRequest(?ProposalProvenance $provenance, string $id): ReviewRequest
{
    return ReviewRequest::pending(
        id: $id,
        capability: 'orders.cancel',
        bindingFingerprint: hash('sha256', "binding-{$id}"),
        approvalContext: ['tenant_id' => 'store-1'],
        createdAt: new DateTimeImmutable('2026-12-27 12:00:00'),
        expiresAt: new DateTimeImmutable('2026-12-27 13:00:00'),
        reason: 'A human must review this cancellation.',
        provenance: $provenance,
    );
}

function revProvDeclared(): ProposalProvenance
{
    return ProposalProvenance::declared(
        sources: [new UpstreamSource(Source::external('knowledge-base'), Trust::Untrusted, DataClass::Internal, ContextChannel::RetrievedDocument)],
        undescribedSourceCount: 3,
        withheldSourceCount: 2,
    );
}

/** @return array<string, ?ProposalProvenance> one request id per provenance state */
function revProvStates(): array
{
    return [
        revProvId('rev_declared') => revProvDeclared(),
        revProvId('rev_unknown') => ProposalProvenance::unknown(),
        revProvId('rev_unreleased') => ProposalProvenance::unreleased(),
        revProvId('rev_uncaptured') => null,
    ];
}

function revProvCreateTable(): void
{
    $schema = app(DatabaseManager::class)->connection()->getSchemaBuilder();
    $schema->dropIfExists(revProvTable());
    verdictInstallBindingAdmissionLockTable($schema);
    (require __DIR__.'/../../database/migrations/create_verdict_review_requests_table.php.stub')->up();
}

function revProvTable(): string
{
    return (string) config('verdict.reviews.table', 'verdict_review_requests');
}

function revProvDatabaseStore(): DatabaseReviewRequestStore
{
    revProvCreateTable();

    return new DatabaseReviewRequestStore(app(DatabaseManager::class)->connection());
}

/** @return list<ContextReleaseEvidence> the approver-provenance releases recorded so far */
function revProvReleases(): array
{
    $recorder = app(EvidenceRecorder::class);

    expect($recorder)->toBeInstanceOf(InMemoryEvidenceRecorder::class);

    return $recorder instanceof InMemoryEvidenceRecorder
        ? array_values(array_filter(
            $recorder->releases(),
            static fn (ContextReleaseEvidence $r): bool => $r->source === 'application:verdict-provenance'
                && $r->destination === ApproverAudience::destination()->identity(),
        ))
        : [];
}

final class RevProvRecordingAttester implements AttestsIssuance
{
    public int $calls = 0;

    public function attestIssuedSummary(ApprovalLane $lane, string $identityFingerprint, ApproverSummary $summary): void
    {
        $this->calls++;
    }
}

afterEach(function (): void {
    $schema = app(DatabaseManager::class)->connection()->getSchemaBuilder();
    $schema->dropIfExists(revProvTable());
    $schema->dropIfExists('verdict_binding_admission_locks');
});

// ── issuance captures the released disclosure ────────────────────────────────────────────────────────────

it('captures the released disclosure for exactly this proposal, through the approver release route', function (): void {
    revProvApproverPolicy(DataClass::Internal);
    $allowed = revProvUpstream('knowledge-base', DataClass::Internal);
    $withheld = revProvUpstream('hr-records', DataClass::Sensitive);
    $proposal = revProvDeclareProposal(REV_PROV_ARGUMENTS, [
        $allowed->contentFingerprint,
        $withheld->contentFingerprint,
        hash('sha256', 'a parent the ledger never recorded'),
    ]);
    // Noise in the SAME invocation: an unrelated source feeding a DIFFERENT proposal.
    $noise = revProvUpstream('noise-feed', DataClass::Internal);
    revProvDeclareProposal(['order_id' => 9999, 'reason' => 'other'], [$noise->contentFingerprint]);

    $store = new InMemoryReviewRequestStore;
    $request = revProvIssued(revProvIssue($store));
    $provenance = $request->provenance;

    expect($provenance)->not->toBeNull()
        ->and($provenance?->disclosure)->toBe(ProvenanceDisclosure::Declared)
        ->and($provenance?->sources)->toHaveCount(1)
        ->and($provenance?->sources[0]->source->identity())->toBe('external:knowledge-base')
        ->and($provenance?->sources[0]->trust)->toBe(Trust::Untrusted)
        ->and($provenance?->sources[0]->dataClass)->toBe(DataClass::Internal)
        ->and($provenance?->sources[0]->channel)->toBe(ContextChannel::RetrievedDocument)
        ->and($provenance?->withheldSourceCount)->toBe(1)
        ->and($provenance?->undescribedSourceCount)->toBe(1);

    // It went through the ordinary approver release: one permitted and one denied release, in this invocation.
    $releases = revProvReleases();
    expect(array_map(static fn (ContextReleaseEvidence $r): string => $r->disposition, $releases))
        ->toEqualCanonicalizing(['permit', 'deny'])
        ->and(array_values(array_unique(array_map(static fn (ContextReleaseEvidence $r): ?string => $r->invocationId, $releases))))
        ->toBe([REV_PROV_INVOCATION]);

    // The reviewer's surface carries the same payload, and reading it releases nothing further.
    $reader = new InMemoryReviewStatusReader($store);
    $view = $reader->statusFor($request->id);
    $listed = $reader->pendingWithin(['tenant_id' => 'store-1']);

    expect($view)->not->toBeNull()
        ->and($view?->requestId)->toBe($request->id)
        ->and($view?->provenance?->toArray())->toBe($provenance?->toArray())
        ->and($listed)->toHaveCount(1)
        ->and($listed[0]->provenance?->toArray())->toBe($provenance?->toArray())
        ->and(revProvReleases())->toHaveCount(2);

    // Nothing on the whole view names the withheld source or carries any content or content fingerprint.
    $surface = json_encode($view, JSON_THROW_ON_ERROR);
    foreach (['hr-records', 'noise-feed', 'upstream content from', $allowed->contentFingerprint, $withheld->contentFingerprint, $proposal->contentFingerprint] as $leak) {
        expect($surface)->not->toContain($leak);
    }
});

it('reports unknown when the declaration belongs to a different invocation, not this one', function (): void {
    revProvApproverPolicy();
    $elsewhere = revProvUpstream('knowledge-base', invocation: 'some-other-invocation');
    revProvDeclareProposal(REV_PROV_ARGUMENTS, [$elsewhere->contentFingerprint], invocation: 'some-other-invocation');

    $request = revProvIssued(revProvIssue(new InMemoryReviewRequestStore));

    expect($request->provenance?->disclosure)->toBe(ProvenanceDisclosure::Unknown);
});

it('reports a review request as unreleased, not uncaptured, when no approver release policy is registered', function (): void {
    $upstream = revProvUpstream('knowledge-base');
    revProvDeclareProposal(REV_PROV_ARGUMENTS, [$upstream->contentFingerprint]);

    $request = revProvIssued(revProvIssue(new InMemoryReviewRequestStore));

    expect($request->provenance?->disclosure)->toBe(ProvenanceDisclosure::Unreleased);
});

it('captures a disclosure outside any invocation frame: the route is answered first', function (
    bool $withRoute,
    ProvenanceDisclosure $expected,
): void {
    if ($withRoute) {
        revProvApproverPolicy();
    }

    $request = revProvIssued(revProvIssue(new InMemoryReviewRequestStore, invocation: null));

    expect($request->provenance?->disclosure)->toBe($expected);
})->with([
    'route registered' => [true, ProvenanceDisclosure::Unknown],
    'no route' => [false, ProvenanceDisclosure::Unreleased],
]);

it('leaves provenance uncaptured when the manager was built without the approver release route', function (): void {
    revProvApproverPolicy();
    $upstream = revProvUpstream('knowledge-base');
    revProvDeclareProposal(REV_PROV_ARGUMENTS, [$upstream->contentFingerprint]);
    $store = new InMemoryReviewRequestStore;

    $request = revProvIssued(app(InvocationContext::class)->within(
        REV_PROV_INVOCATION,
        fn (): ReviewTransition => revProvManagerWithoutRelease($store)->issue(revProvEvaluation()),
    ));
    $view = (new InMemoryReviewStatusReader($store))->statusFor($request->id);

    expect($request->provenance)->toBeNull()
        ->and($view)->not->toBeNull()
        ->and($view?->requestId)->toBe($request->id)
        ->and($view?->provenance)->toBeNull();
});

it('captures provenance on the strict (attested) issuance path', function (Closure $makeStore): void {
    revProvApproverPolicy();
    $upstream = revProvUpstream('knowledge-base');
    revProvDeclareProposal(REV_PROV_ARGUMENTS, [$upstream->contentFingerprint]);
    $store = $makeStore();
    $attester = new RevProvRecordingAttester;

    $manager = new ReviewManager(
        reviews: $store,
        clock: new FrozenClock('2026-12-27 12:00:00'),
        authorizer: new AllowAllReviewAuthorizer,
        invocations: app(InvocationContext::class),
        summaries: new ApproverSummaryMaterializer(app(ContextReleaseManager::class)),
        attestedIssuance: $attester,
        approverProvenance: app(ApproverProvenanceRelease::class),
    );

    $request = revProvIssued(app(InvocationContext::class)->within(
        REV_PROV_INVOCATION,
        fn (): ReviewTransition => $manager->issue(revProvEvaluation(strict: true)),
    ));
    $stored = $store->find($request->id);

    expect($attester->calls)->toBe(1) // the strict path really ran
        ->and($request->provenance?->disclosure)->toBe(ProvenanceDisclosure::Declared)
        ->and($request->provenance?->sources[0]->source->identity())->toBe('external:knowledge-base')
        ->and($stored?->provenance?->toArray())->toBe($request->provenance?->toArray());
})->with([
    'in-memory store' => [static fn (): ReviewRequestStore => new InMemoryReviewRequestStore],
    'database store' => [static fn (): ReviewRequestStore => revProvDatabaseStore()],
]);

// ── the capture is a snapshot ───────────────────────────────────────────────────────────────────────────

it('returns the original disclosure when an existing binding is re-issued, never a fresh one', function (): void {
    $store = new InMemoryReviewRequestStore;
    $first = revProvIssued(revProvIssue($store)); // no route yet: Unreleased

    revProvApproverPolicy();
    $upstream = revProvUpstream('knowledge-base');
    revProvDeclareProposal(REV_PROV_ARGUMENTS, [$upstream->contentFingerprint]);

    $again = revProvIssue($store);
    $view = (new InMemoryReviewStatusReader($store))->statusFor($first->id);

    expect($first->provenance?->disclosure)->toBe(ProvenanceDisclosure::Unreleased)
        ->and($again->outcome)->toBe(ReviewOutcome::Existing)
        ->and($again->request?->id)->toBe($first->id)
        ->and($again->request?->provenance?->disclosure)->toBe(ProvenanceDisclosure::Unreleased)
        ->and($store->find($first->id)?->provenance?->disclosure)->toBe(ProvenanceDisclosure::Unreleased)
        ->and($view?->provenance?->disclosure)->toBe(ProvenanceDisclosure::Unreleased);
});

it('does not backfill provenance onto an uncaptured request when its binding is re-issued', function (): void {
    revProvApproverPolicy();
    $upstream = revProvUpstream('knowledge-base');
    revProvDeclareProposal(REV_PROV_ARGUMENTS, [$upstream->contentFingerprint]);
    $store = new InMemoryReviewRequestStore;

    $first = revProvIssued(app(InvocationContext::class)->within(
        REV_PROV_INVOCATION,
        fn (): ReviewTransition => revProvManagerWithoutRelease($store)->issue(revProvEvaluation()),
    ));
    $again = revProvIssue($store);

    expect($first->provenance)->toBeNull()
        ->and($again->outcome)->toBe(ReviewOutcome::Existing)
        ->and($again->request?->id)->toBe($first->id)
        ->and($again->request?->provenance)->toBeNull()
        ->and($store->find($first->id)?->provenance)->toBeNull();
});

// ── the status view projects every state, on every shipped reader ───────────────────────────────────────

it('projects each provenance state onto the status view, keeping uncaptured distinct from unknown', function (
    Closure $makeStore,
    Closure $makeReader,
): void {
    $store = $makeStore();

    foreach (revProvStates() as $id => $provenance) {
        expect($store->issue(revProvRequest($provenance, $id))->outcome)->toBe(ReviewOutcome::Issued);
    }

    $reader = $makeReader($store);

    foreach (revProvStates() as $id => $provenance) {
        $view = $reader->statusFor($id);

        expect($view)->not->toBeNull()
            ->and($view?->requestId)->toBe($id)
            ->and($view?->provenance?->toArray())->toBe($provenance?->toArray());
    }

    expect($reader->statusFor(revProvId('rev_unknown'))?->provenance)->not->toBeNull()
        ->and($reader->statusFor(revProvId('rev_unreleased'))?->provenance)->not->toBeNull()
        ->and($reader->statusFor(revProvId('rev_uncaptured'))?->provenance)->toBeNull();
})->with([
    'in-memory reader' => [
        static fn (): ReviewRequestStore => new InMemoryReviewRequestStore,
        static fn (InMemoryReviewRequestStore $s): ReviewStatusReader => new InMemoryReviewStatusReader($s),
    ],
    'store-backed reader' => [
        static fn (): ReviewRequestStore => new InMemoryReviewRequestStore,
        static fn (InMemoryReviewRequestStore $s): ReviewStatusReader => new StoreBackedReviewStatusReader($s),
    ],
    'database reader' => [
        static fn (): ReviewRequestStore => revProvDatabaseStore(),
        static fn (DatabaseReviewRequestStore $s): ReviewStatusReader => new DatabaseReviewStatusReader($s),
    ],
]);

it('carries every provenance state on enumerated pending views', function (Closure $makeStore, Closure $makeReader): void {
    $store = $makeStore();

    foreach (revProvStates() as $id => $provenance) {
        expect($store->issue(revProvRequest($provenance, $id))->outcome)->toBe(ReviewOutcome::Issued);
    }

    $byId = [];
    foreach ($makeReader($store)->pendingWithin(['tenant_id' => 'store-1']) as $view) {
        $byId[$view->requestId] = $view->provenance?->toArray();
    }

    ksort($byId);
    $expected = array_map(static fn (?ProposalProvenance $p): ?array => $p?->toArray(), revProvStates());
    ksort($expected);

    expect($byId)->toBe($expected);
})->with([
    'in-memory reader' => [
        static fn (): ReviewRequestStore => new InMemoryReviewRequestStore,
        static fn (InMemoryReviewRequestStore $s): ReviewStatusReader => new InMemoryReviewStatusReader($s),
    ],
    'database reader' => [
        static fn (): ReviewRequestStore => revProvDatabaseStore(),
        static fn (DatabaseReviewRequestStore $s): ReviewStatusReader => new DatabaseReviewStatusReader($s),
    ],
]);

it('reports a stored provenance that no longer hydrates as uncaptured, still returning the view', function (): void {
    $store = revProvDatabaseStore();
    expect($store->issue(revProvRequest(revProvDeclared(), revProvId('rev_corrupt')))->outcome)->toBe(ReviewOutcome::Issued);

    app(DatabaseManager::class)->connection()->table(revProvTable())
        ->where('id', revProvId('rev_corrupt'))
        ->update(['provenance' => json_encode(['disclosure' => 'not-a-disclosure'], JSON_THROW_ON_ERROR)]);

    $view = (new DatabaseReviewStatusReader($store))->statusFor(revProvId('rev_corrupt'));

    expect($view)->not->toBeNull()
        ->and($view?->requestId)->toBe(revProvId('rev_corrupt'))
        ->and($view?->provenance)->toBeNull();
});

// ── compatibility ────────────────────────────────────────────────────────────────────────────────────────

it('still constructs a status view from the pre-#469 arguments, named or positional', function (): void {
    $created = new DateTimeImmutable('2026-12-27 12:00:00');
    $expires = new DateTimeImmutable('2026-12-27 13:00:00');
    $resolved = new DateTimeImmutable('2026-12-27 12:30:00');

    $named = new ReviewStatusView(
        requestId: 'rev_legacy',
        capability: 'orders.cancel',
        status: ReviewStatus::Approved,
        reason: 'why',
        summaryFingerprint: 'summary-fp',
        createdAt: $created,
        expiresAt: $expires,
        resolvedBy: 'reviewer-7',
        resolvedAt: $resolved,
        approvalContext: ['tenant_id' => 'store-1'],
    );
    $positional = new ReviewStatusView(
        'rev_legacy', 'orders.cancel', ReviewStatus::Approved, 'why', 'summary-fp',
        $created, $expires, 'reviewer-7', $resolved, ['tenant_id' => 'store-1'],
    );

    foreach ([$named, $positional] as $view) {
        expect($view->requestId)->toBe('rev_legacy')
            ->and($view->status)->toBe(ReviewStatus::Approved)
            ->and($view->summaryFingerprint)->toBe('summary-fp')
            ->and($view->resolvedBy)->toBe('reviewer-7')
            ->and($view->approvalContext)->toBe(['tenant_id' => 'store-1'])
            ->and($view->provenance)->toBeNull();
    }
});
