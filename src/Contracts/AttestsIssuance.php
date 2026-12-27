<?php

declare(strict_types=1);

namespace Fissible\Verdict\Contracts;

use Fissible\Verdict\Evidence\ApprovalLane;
use Fissible\Verdict\Support\ApproverSummary;

interface AttestsIssuance
{
    /**
     * Synchronously anchors the released summary that authorizes an issuance.
     *
     * Implementations MUST be idempotent per identity fingerprint: a second call with an
     * $identityFingerprint that is already anchored is a successful no-op that leaves the first
     * attestation in place, whatever $lane or $summary it carries. Verdict calls this from the
     * admission hook of IssuesAdmittedReceipts::issueAdmitted() and
     * IssuesAdmittedReviewRequests::issueAdmitted(), which re-run the hook on every transaction
     * retry with the same fingerprint (sha256 of the fixed receipt or request id). The anchor is
     * written outside that transaction, so a retry's rollback does not undo it: an attester that
     * appends again would anchor one issuance twice. Deduplicate against durable state, not
     * instance memory, since the retry may run on a freshly resolved instance.
     *
     * A real append failure must still throw, so the caller can fail the issuance closed.
     *
     * @throws \Throwable When the attestation cannot be appended.
     */
    public function attestIssuedSummary(ApprovalLane $lane, string $identityFingerprint, ApproverSummary $summary): void;
}
