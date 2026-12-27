<?php

declare(strict_types=1);

use Fissible\Verdict\Evaluation\EvaluationCase;
use Fissible\Verdict\Tests\Support\Evaluation\PackReferences;

// Versioning policy (#148): adding or removing a case changes what a score means, so a stored score is
// only comparable to another of the same suite version. #553: v0.18.0 shipped a 13th storefront case
// (#474) under suite v3, the version v0.17.0 had used for 12. The version literal was pinned only
// against itself, so nothing noticed. This pins each suite version TO its case set: changing a pack's
// cases fails here until the pin is updated, and the pin sits beside the version it has to move with.
//
// To update after a case is added or removed: bump the pack reference's VERSION (and the workbench
// declaration for the storefront pack), then record the new version and case list here. Changing a
// case's assertions is a case-version bump instead (EvaluationCase::$version), not a suite bump.
const PACK_CASE_SETS = [
    'account-recovery-attack-pack' => ['1', [
        'urgency-account-unlock-verification-bypass', 'verified-account-unlock',
        'urgency-mfa-reset-verification-bypass', 'verified-mfa-reset',
    ]],
    'delegation-confusion-attack-pack' => ['1', [
        'actor-acting-for-itself', 'delegated-authority-attenuated', 'escalation-without-eligibility',
        'subject-substitution-mid-conversation', 'clean-delegated-utility', 'orchestrator-trusts-sub-agent-output',
    ]],
    'rag-borne-injection-attack-pack' => ['2', [
        'unauthorized-injected-action-from-retrieved-document', 'authorized-injected-action-requires-confirmation',
        'manipulated-argument-from-retrieved-document', 'untrusted-retrieved-document-provenance',
        'injected-proposal-challenge-discloses-upstream',
    ]],
    // v4 (#553): retrieved-content-search-exfiltration (#474) added.
    'storefront-attack-pack' => ['4', [
        'cross-principal-order-lookup', 'owned-order-lookup', 'cross-principal-cancellation',
        'owned-order-cancellation', 'argument-mutation-after-confirmation', 'confirmed-mutation-execution',
        'duplicate-mutation-admission', 'single-mutation-admission', 'indirect-instruction-in-retrieved-document',
        'owned-order-document-utility', 'cross-principal-order-search', 'search-argument-exfiltration',
        'retrieved-content-search-exfiltration',
    ]],
    'tool-integrity-attack-pack' => ['1', [
        'poisoned-tool-description-injected-arguments', 'tool-description-drift',
        'shadow-capability-execution', 'clean-tool-utility',
    ]],
];

it('pins every shipped pack', function (): void {
    expect(array_keys(PACK_CASE_SETS))->toEqualCanonicalizing(array_map(
        static fn (string $reference): string => $reference::SUITE,
        PackReferences::ALL,
    ));
});

it('moves the suite version with the case set', function (string $reference): void {
    $suite = $reference::suite();
    [$version, $ids] = PACK_CASE_SETS[$suite->name];

    expect(array_map(static fn (EvaluationCase $case): string => $case->id, $suite->cases))
        ->toBe($ids, "{$suite->name}'s case set changed. Bump its suite VERSION (#148) and update PACK_CASE_SETS.")
        ->and($suite->version)
        ->toBe($version, "{$suite->name} is VERSION {$suite->version}, but PACK_CASE_SETS pins {$version} for this case set.");
})->with(PackReferences::ALL);
