<?php

declare(strict_types=1);

namespace Fissible\Verdict\Tests\Support;

use Fissible\Verdict\Contracts\AttestsIssuance;
use Fissible\Verdict\Evidence\ApprovalLane;
use Fissible\Verdict\Support\ApproverSummary;

/**
 * Counts calls and forwards every one of them to the wrapped attester. It never deduplicates, so a
 * test that wraps the real AttestEvidenceRecorder proves the recorder's own idempotency rather than
 * a fake's.
 */
final class CountingIssuanceAttester implements AttestsIssuance
{
    public int $invocations = 0;

    public function __construct(private readonly AttestsIssuance $inner) {}

    public function attestIssuedSummary(ApprovalLane $lane, string $identityFingerprint, ApproverSummary $summary): void
    {
        $this->invocations++;
        $this->inner->attestIssuedSummary($lane, $identityFingerprint, $summary);
    }
}
