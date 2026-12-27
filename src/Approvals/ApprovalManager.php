<?php

declare(strict_types=1);

namespace Fissible\Verdict\Approvals;

use Closure;
use DateInterval;
use Fissible\Verdict\Actions\InvocationContext;
use Fissible\Verdict\Contracts\ApprovalDecisionAuthorizer;
use Fissible\Verdict\Contracts\ApprovalReceiptStore;
use Fissible\Verdict\Contracts\AttestsIssuance;
use Fissible\Verdict\Contracts\Clock;
use Fissible\Verdict\Contracts\EnforcesDecisionAdmissibility;
use Fissible\Verdict\Contracts\EvidenceWriter;
use Fissible\Verdict\Contracts\IssuesAdmittedReceipts;
use Fissible\Verdict\Contracts\RecordsApprovalRefusals;
use Fissible\Verdict\Decisions\Evaluation;
use Fissible\Verdict\Evidence\ApprovalLane;
use Fissible\Verdict\Evidence\ApprovalOperation;
use Fissible\Verdict\Evidence\ApprovalOperationEvidence;
use Fissible\Verdict\Evidence\ApprovalRefusalEvidence;
use Fissible\Verdict\Evidence\ArgumentFingerprint;
use Fissible\Verdict\Evidence\Events\EvidenceWriteFailed;
use Fissible\Verdict\Exceptions\ApprovalAuthorizerMissing;
use Fissible\Verdict\Exceptions\AttestedIssuanceAppendFailed;
use Fissible\Verdict\Support\ApproverSummary;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final readonly class ApprovalManager
{
    /**
     * @internal Resolve ApprovalManager from the container. This constructor is not part of the
     *           supported surface and may gain required parameters in any release.
     *           See docs/adr/0019-verdict-services-are-container-resolved.md.
     */
    public function __construct(
        private ApprovalReceiptStore $receipts,
        private ApprovalExecutionContext $executionContext,
        private Clock $clock,
        private ApproverProvenanceRelease $approverProvenance,
        private InvocationContext $invocations,
        private int $defaultTtlSeconds,
        private ApprovalDecisionAuthorizer|Closure|null $authorizer,
        private ApproverSummaryMaterializer $summaries,
        private ?EvidenceWriter $evidence = null,
        private ?Dispatcher $events = null,
        private ?AttestsIssuance $attestedIssuance = null,
        private ?ConsumedBindingGuardScheme $consumedBindingGuardScheme = null,
    ) {
        if ($this->defaultTtlSeconds < 1) {
            throw new InvalidArgumentException('The default approval receipt TTL must be at least one second.');
        }
    }

    public function issue(Evaluation $evaluation): ApprovalTransition
    {
        $capability = $evaluation->capability;
        $toolCallId = $evaluation->envelope->proposal->idempotencyKey;

        if ($capability === null || ! $capability->confirmationRequired() || blank($toolCallId)) {
            return ApprovalTransition::to(ApprovalOutcome::InvalidState);
        }

        $binding = $capability->approvalBinding($evaluation->envelope, $evaluation->target);
        $materialization = $this->summaries->materialize(
            $capability->approverDescription($evaluation->envelope, $evaluation->target, $binding),
        );
        $id = Str::random(64);
        $now = $this->clock->now();
        $ttl = $capability->confirmationTtlSeconds() ?? $this->defaultTtlSeconds;
        $receipt = new ApprovalReceipt(
            id: $id,
            toolCallId: $toolCallId,
            capability: $capability->name,
            bindingFingerprint: $this->fingerprint($evaluation, $binding),
            provenance: $this->provenance($evaluation),
            approvalContext: $evaluation->envelope->context->approvalContext,
            status: ApprovalReceiptStatus::Pending,
            reason: $capability->confirmationReason(),
            expiresAt: $now->add(new DateInterval("PT{$ttl}S")),
            approvedBy: null,
            approvedAt: null,
            rejectedBy: null,
            rejectedAt: null,
            consumedAt: null,
            createdAt: $now,
            updatedAt: $now,
            approverSummary: $materialization->summary,
            approverSummaryRelease: $materialization->release,
        );

        if ($capability->attestedIssuanceRequirement()) {
            // Cheap pre-conditions that refuse without touching admission and without attesting: a
            // summary that was not released, and a missing attest backend. Ordering the attest after
            // the admission check needs the opt-in seam; without it a custom store cannot honour
            // check → attest → persist, so a strict issuance fails closed rather than reverting to
            // the buggy attest-before-issue order.
            if ($materialization->release !== ApproverSummaryRelease::Released || $materialization->summary === null) {
                return $this->refuse($receipt, IssuanceRefusalReason::SummaryNotReleased);
            }

            if ($this->attestedIssuance === null) {
                return $this->refuse($receipt, IssuanceRefusalReason::AttestNotConfigured);
            }

            if (! $this->receipts instanceof IssuesAdmittedReceipts) {
                return $this->refuse($receipt, IssuanceRefusalReason::AttestOrderingUnsupported);
            }

            // The three values are narrowed non-null immediately above; the attested-issuance path
            // takes them by non-nullable type so the in-transaction attest closure never depends on
            // flow narrowing (ADR 0039 §"check → (attest) → persist, in that order").
            $transition = $this->issueAttested($this->receipts, $receipt, $this->attestedIssuance, $id, $materialization->summary);
        } else {
            $transition = $this->receipts->issue($receipt);
        }

        if ($transition->outcome === ApprovalOutcome::PreviouslyConsumed) {
            return $this->refuse($receipt, IssuanceRefusalReason::PreviouslyConsumed);
        }

        return $this->recordOperation($transition, ApprovalOutcome::Issued, ApprovalOperation::Issued);
    }

    /**
     * Run a strict issuance with the attest anchored at the store's clear-to-mint point, inside the
     * admission-locked transaction. Every value is non-null by type, so the attest closure never
     * depends on flow narrowing. The receipt id is fixed, so a transaction retry re-runs the closure
     * with the identical sha256($id); an attest failure is wrapped so a genuine store error out of
     * the same transaction is not misclassified as AttestAppendFailed.
     */
    private function issueAttested(
        IssuesAdmittedReceipts $receipts,
        ApprovalReceipt $receipt,
        AttestsIssuance $attester,
        string $id,
        ApproverSummary $summary,
    ): ApprovalTransition {
        try {
            return $receipts->issueAdmitted($receipt, function () use ($attester, $id, $summary): void {
                try {
                    $attester->attestIssuedSummary(ApprovalLane::Confirmation, hash('sha256', $id), $summary);
                } catch (Throwable $e) {
                    throw AttestedIssuanceAppendFailed::from($e);
                }
            });
        } catch (AttestedIssuanceAppendFailed) {
            // The transaction rolled back — nothing was persisted.
            return $this->refuse($receipt, IssuanceRefusalReason::AttestAppendFailed);
        }
    }

    /**
     * A challenge for the one pending, unexpired receipt on this tool call, or null. A collision
     * yields null too, and that needs no collision seam to be correct: a challenge names exactly
     * one receipt, and findForToolCall()'s ambiguous null already refuses to pick between two
     * live proposals for an approver. Reading DistinguishesReceiptCollisions here would change
     * nothing but would make every custom store's support of it load-bearing (#425).
     */
    public function challengeForToolCall(string $toolCallId): ?ApprovalChallenge
    {
        $receipt = $this->receipts->findForToolCall($toolCallId);

        if ($receipt === null
            || $receipt->status !== ApprovalReceiptStatus::Pending
            || $receipt->isExpiredAt($this->clock->now())) {
            return null;
        }

        return ApprovalChallenge::fromReceipt($receipt);
    }

    public function approve(string $receiptId, string $toolCallId, string $approvedBy): ApprovalTransition
    {
        $this->validateDecisionInput($receiptId, $toolCallId, $approvedBy);

        $unauthorized = $this->unauthorized($receiptId, $toolCallId, ApprovalDecisionKind::Approve, $approvedBy);

        if ($unauthorized !== null) {
            return $unauthorized;
        }

        return $this->recordOperation($this->receipts->approve(
            receiptId: $receiptId,
            toolCallId: $toolCallId,
            approvedBy: $approvedBy,
            at: $this->clock->now(),
        ), ApprovalOutcome::Approved, ApprovalOperation::Approved);
    }

    public function reject(string $receiptId, string $toolCallId, string $rejectedBy): ApprovalTransition
    {
        $this->validateDecisionInput($receiptId, $toolCallId, $rejectedBy);

        $unauthorized = $this->unauthorized($receiptId, $toolCallId, ApprovalDecisionKind::Reject, $rejectedBy);

        if ($unauthorized !== null) {
            return $unauthorized;
        }

        return $this->recordOperation($this->receipts->reject(
            receiptId: $receiptId,
            toolCallId: $toolCallId,
            rejectedBy: $rejectedBy,
            at: $this->clock->now(),
        ), ApprovalOutcome::Rejected, ApprovalOperation::Rejected);
    }

    /**
     * @internal Consumes (spends) the approval receipt for this evaluation, transitioning it to
     *           Consumed. VerdictManager calls this only as the final step of the full execution
     *           gate sequence — after the intent, rate-limit, and execution-claim gates have passed.
     *           Calling it directly from application code spends a receipt OUTSIDE those gates,
     *           defeating rate limiting and execution-claim exclusivity. It is not part of the
     *           supported surface; drive execution through VerdictManager, never this method.
     */
    public function consume(Evaluation $evaluation): ApprovalTransition
    {
        $stateFailure = $this->executionStateFailure($evaluation);

        if ($stateFailure !== null) {
            return $stateFailure;
        }

        /** @var string $toolCallId */
        $toolCallId = $evaluation->envelope->proposal->idempotencyKey;

        return $this->recordOperation($this->receipts->consume(
            toolCallId: $toolCallId,
            bindingFingerprint: $this->fingerprint($evaluation),
            at: $this->clock->now(),
        ), ApprovalOutcome::Consumed, ApprovalOperation::Consumed);
    }

    public function validate(Evaluation $evaluation): ApprovalTransition
    {
        $stateFailure = $this->executionStateFailure($evaluation);

        if ($stateFailure !== null) {
            return $stateFailure;
        }

        /** @var string $toolCallId */
        $toolCallId = $evaluation->envelope->proposal->idempotencyKey;

        return $this->receipts->validate(
            toolCallId: $toolCallId,
            bindingFingerprint: $this->fingerprint($evaluation),
            at: $this->clock->now(),
        );
    }

    /** @param Closure(): mixed $callback */
    public function withinApprovedToolCalls(ApprovedToolCalls $toolCallIds, Closure $callback): mixed
    {
        return $this->executionContext->within($toolCallIds, $callback);
    }

    private function executionStateFailure(Evaluation $evaluation): ?ApprovalTransition
    {
        $toolCallId = $evaluation->envelope->proposal->idempotencyKey;
        $capability = $evaluation->capability;

        if ($capability === null
            || ! $capability->confirmationRequired()
            || blank($toolCallId)
            || ! $this->executionContext->allows($toolCallId)) {
            return ApprovalTransition::to(ApprovalOutcome::InvalidState);
        }

        return null;
    }

    /**
     * Assembled here, while the invocation is still in scope, and carried on the receipt.
     *
     * The challenge an approver reads is built later by challengeForToolCall(), typically in the
     * approval controller's own request — a different process, with no invocation frame and no way
     * to reach the ledger entries this describes. Resolving it there would report unknown for every
     * proposal. See ADR 0026 §6.
     */
    private function provenance(Evaluation $evaluation): ProposalProvenance
    {
        return $this->approverProvenance->disclose(
            $this->invocations->current(),
            ProposalAnchor::for($evaluation->envelope->proposal->arguments),
        );
    }

    /** @param ?array<string, mixed> $binding */
    private function fingerprint(Evaluation $evaluation, ?array $binding = null): string
    {
        $capability = $evaluation->capability;

        if ($capability === null) {
            throw new InvalidArgumentException('An approval fingerprint requires a resolved capability.');
        }

        // approval_context participates in the binding identity so a colliding tool-call id from
        // a different conversation gets its own receipt: the authorizer keys on this field, so a
        // receipt reachable under one context must never be validated, consumed, or reused under
        // another. The key is omitted — not hashed as [] — when no context was supplied, so an
        // application that has not adopted approvalContext produces the exact pre-capture
        // fingerprint and its receipts pending across the upgrade still validate.
        $payload = [
            'capability' => $capability->name,
            'execution_target_policy' => $capability->executionTargetPolicy()?->name,
            'arguments' => $evaluation->envelope->proposal->arguments,
            'binding' => $binding ?? $capability->approvalBinding($evaluation->envelope, $evaluation->target),
        ];

        $approvalContext = $evaluation->envelope->context->approvalContext;

        if ($approvalContext !== []) {
            $payload['approval_context'] = $approvalContext;
        }

        return ArgumentFingerprint::make($payload);
    }

    /**
     * Runs the required authorizer against the receipt this decision names — approval decisions
     * are fail-closed, so no configured authorizer means no decision. The store remains the single
     * authority on receipt state. A store declaring EnforcesDecisionAdmissibility may receive a
     * found, call-matching terminal or expired receipt untouched, so it produces the canonical
     * Expired/InvalidState outcome. For every other store, every found, call-matching receipt
     * reaches the authorizer before delegation, whatever its state; a denial is Unauthorized and
     * no decision method is called. Null or call-mismatched receipts are always delegated
     * untouched. The receipt is addressed by id — never by findForToolCall(), whose null is
     * ambiguous (absent OR a colliding tool-call id) and would let a second receipt on the same
     * call bypass the authorizer while the store still finalized by id. The fetch-then-transition
     * race is benign: a terminal receipt cannot become pending, and every store re-validates state
     * atomically under ApprovalReceiptStore's contract, so a decidable pre-read is only
     * optimistic. The marker permits the authorization shortcut; it adds no atomicity guarantee.
     * Apart from Unauthorized, the manager originates no state outcome and returns the store's
     * transition unaltered.
     */
    private function unauthorized(
        string $receiptId,
        string $toolCallId,
        ApprovalDecisionKind $kind,
        string $decidedBy,
    ): ?ApprovalTransition {
        // A Closure defers container resolution to decision time, so a misconfigured authorizer
        // class surfaces here — in the decision path it would break — rather than failing every
        // ApprovalManager resolution including issue()/validate()/consume().
        $authorizer = $this->authorizer instanceof Closure ? ($this->authorizer)() : $this->authorizer;

        if ($authorizer === null) {
            throw ApprovalAuthorizerMissing::forDecision($kind);
        }

        $receipt = $this->receipts->find($receiptId);

        // A missing or call-mismatched receipt is always delegated. Only a store that promises to
        // enforce decision admissibility may also receive an inadmissible matching receipt without
        // authorization; all other stores retain the pre-#320 authorization order.
        if ($receipt === null || $receipt->toolCallId !== $toolCallId) {
            return null;
        }

        if ($this->receipts instanceof EnforcesDecisionAdmissibility
            && ($receipt->status !== ApprovalReceiptStatus::Pending || $receipt->isExpiredAt($this->clock->now()))) {
            return null;
        }

        return $authorizer->authorize($receipt, $kind, $decidedBy)
            ? null
            : ApprovalTransition::to(ApprovalOutcome::Unauthorized);
    }

    private function validateDecisionInput(string $receiptId, string $toolCallId, string $decidedBy): void
    {
        if (blank($receiptId) || blank($toolCallId) || blank($decidedBy)) {
            throw new InvalidArgumentException('Approval receipt, tool call, and decision-maker identifiers are required.');
        }
    }

    private function recordOperation(
        ApprovalTransition $transition,
        ApprovalOutcome $successOutcome,
        ApprovalOperation $operation,
    ): ApprovalTransition {
        $receipt = $transition->receipt;

        if ($this->evidence === null || $transition->outcome !== $successOutcome || $receipt === null) {
            return $transition;
        }

        try {
            $this->evidence->recordApprovalOperation(new ApprovalOperationEvidence(
                lane: ApprovalLane::Confirmation,
                operation: $operation,
                capability: $receipt->capability,
                identityFingerprint: hash('sha256', $receipt->id),
                summaryFingerprint: $receipt->approverSummary?->fingerprint,
                occurredAt: $this->clock->now(),
                invocationId: $this->invocations->current(),
            ));
        } catch (Throwable $e) {
            try {
                $this->events?->dispatch(new EvidenceWriteFailed(
                    $receipt->capability,
                    $operation->value,
                    $this->invocations->current(),
                    $e->getMessage(),
                ));
            } catch (Throwable) {
                // An alert listener failing must not block the caller either.
            }
        }

        return $transition;
    }

    /**
     * Refuse an issuance, recording refusal-operation evidence anchored on the binding's consumed-guard
     * digest (never a receipt id — a refusal mints none). Under keyed mode the anchor is the active
     * key's HMAC, the digest the guard store writes, so the refusal table does not reintroduce the
     * offline-guessable keyless digest keyed mode removes (#528); otherwise it is the keyless digest.
     * A keyed scheme whose active secret cannot be read records nothing rather than fall back to
     * keyless. Only a writer that opts into RecordsApprovalRefusals is asked to record; a failure is
     * swallowed and surfaced as EvidenceWriteFailed, exactly as recordOperation does, so a refusal
     * always returns to the caller. Confirmation lane only (review lane is a follow-up). ADR 0039,
     * #10/#15.
     */
    private function refuse(ApprovalReceipt $receipt, IssuanceRefusalReason $reason): ApprovalTransition
    {
        if ($this->evidence instanceof RecordsApprovalRefusals) {
            try {
                $guard = $this->consumedBindingGuardScheme?->active($receipt->toolCallId, $receipt->capability, $receipt->bindingFingerprint)
                    ?? new DerivedGuard(ConsumedBindingGuard::digest($receipt->toolCallId, $receipt->capability, $receipt->bindingFingerprint), null, null);

                $this->evidence->recordApprovalRefusal(new ApprovalRefusalEvidence(
                    lane: ApprovalLane::Confirmation,
                    reason: $reason,
                    capability: $receipt->capability,
                    bindingDigest: bin2hex($guard->digest),
                    occurredAt: $this->clock->now(),
                    invocationId: $this->invocations->current(),
                    algorithm: $guard->algorithm,
                    keyVersion: $guard->keyVersion,
                ));
            } catch (Throwable $e) {
                try {
                    $this->events?->dispatch(new EvidenceWriteFailed(
                        $receipt->capability,
                        $reason->value,
                        $this->invocations->current(),
                        $e->getMessage(),
                    ));
                } catch (Throwable) {
                    // An alert listener failing must not block the caller either.
                }
            }
        }

        return ApprovalTransition::to(ApprovalOutcome::IssuanceRefused, refusalReason: $reason);
    }
}
