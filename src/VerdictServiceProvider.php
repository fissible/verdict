<?php

declare(strict_types=1);

namespace Fissible\Verdict;

use Fissible\AttestLaravel\Support\AttestRegistry;
use Fissible\Verdict\Actions\InvocationContext;
use Fissible\Verdict\Approvals\ApprovalExecutionContext;
use Fissible\Verdict\Approvals\ApprovalManager;
use Fissible\Verdict\Approvals\ApproverProvenanceRelease;
use Fissible\Verdict\Approvals\ApproverSummaryMaterializer;
use Fissible\Verdict\Approvals\ConsumedBindingGuardScheme;
use Fissible\Verdict\Approvals\DatabaseApprovalReceiptStore;
use Fissible\Verdict\Approvals\DatabaseApprovalStatusReader;
use Fissible\Verdict\Approvals\DatabaseConsumedBindingGuardStore;
use Fissible\Verdict\Approvals\DistinguishingStoreBackedApprovalStatusReader;
use Fissible\Verdict\Approvals\InMemoryApprovalReceiptStore;
use Fissible\Verdict\Approvals\InMemoryApprovalStatusReader;
use Fissible\Verdict\Approvals\StoreBackedApprovalStatusReader;
use Fissible\Verdict\Approvals\StrictProvenanceGuard;
use Fissible\Verdict\Capabilities\CapabilityConfigurationStoreSelection;
use Fissible\Verdict\Capabilities\CapabilityDiscovery;
use Fissible\Verdict\Capabilities\CapabilityRegistrar;
use Fissible\Verdict\Capabilities\CapabilityRegistry;
use Fissible\Verdict\Capabilities\DatabaseCapabilityConfigurationStore;
use Fissible\Verdict\Console\Commands\CompareEvaluationCommand;
use Fissible\Verdict\Console\Commands\CreateEvaluationBaselineCommand;
use Fissible\Verdict\Console\Commands\ListExecutionClaimsCommand;
use Fissible\Verdict\Console\Commands\MakeApprovalFlowCommand;
use Fissible\Verdict\Console\Commands\MakeCapabilityCommand;
use Fissible\Verdict\Console\Commands\PruneApprovalReceiptsCommand;
use Fissible\Verdict\Console\Commands\PruneRateLimitBucketsCommand;
use Fissible\Verdict\Console\Commands\ResolveExecutionClaimCommand;
use Fissible\Verdict\Console\Commands\RunLiveEvaluationCommand;
use Fissible\Verdict\Console\Commands\ValidateVerdictCommand;
use Fissible\Verdict\Console\Commands\VerifyEvidenceCommand;
use Fissible\Verdict\Context\ContextReleaseManager;
use Fissible\Verdict\Context\FieldProjector;
use Fissible\Verdict\Context\ReleasePolicyRegistry;
use Fissible\Verdict\Contracts\ActionIntentStore;
use Fissible\Verdict\Contracts\ApprovalDecisionAuthorizer;
use Fissible\Verdict\Contracts\ApprovalReceiptStore;
use Fissible\Verdict\Contracts\ApprovalStatusReader;
use Fissible\Verdict\Contracts\AttestChainResolver;
use Fissible\Verdict\Contracts\CapabilityAuthorizer;
use Fissible\Verdict\Contracts\CapabilityConfigurationStore;
use Fissible\Verdict\Contracts\ChainGapReader;
use Fissible\Verdict\Contracts\Clock;
use Fissible\Verdict\Contracts\DistinguishesReceiptCollisions;
use Fissible\Verdict\Contracts\EvidenceRecorder;
use Fissible\Verdict\Contracts\EvidenceWriter;
use Fissible\Verdict\Contracts\ExecutionClaimStore;
use Fissible\Verdict\Contracts\ExecutionWindow;
use Fissible\Verdict\Contracts\ProvenanceLedgerStore;
use Fissible\Verdict\Contracts\RateLimitStore;
use Fissible\Verdict\Contracts\ReviewDecisionAuthorizer;
use Fissible\Verdict\Contracts\ReviewRequestStore;
use Fissible\Verdict\Contracts\ReviewStatusReader;
use Fissible\Verdict\Evaluation\EvaluationReadPredicateSuppression;
use Fissible\Verdict\Evaluation\LiveEvaluationRunner;
use Fissible\Verdict\Evaluation\ResourceCheckpointCapture;
use Fissible\Verdict\Evidence\AttestedIssuanceResolver;
use Fissible\Verdict\Evidence\AttestEvidenceRecorder;
use Fissible\Verdict\Evidence\DatabaseChainGapReader;
use Fissible\Verdict\Evidence\DatabaseEvidenceRecorder;
use Fissible\Verdict\Evidence\EffectiveEvidenceClass;
use Fissible\Verdict\Evidence\NullEvidenceRecorder;
use Fissible\Verdict\Evidence\NullRecorderWarning;
use Fissible\Verdict\Evidence\ProvenanceLedger;
use Fissible\Verdict\ExecutionClaims\DatabaseExecutionClaimStore;
use Fissible\Verdict\ExecutionClaims\ExecutionClaimManager;
use Fissible\Verdict\Intents\ActionIntentManager;
use Fissible\Verdict\Intents\DatabaseActionIntentStore;
use Fissible\Verdict\LaravelAi\HaltRunOnVerdictToolFailure;
use Fissible\Verdict\LaravelAi\PromptProvenanceRegistry;
use Fissible\Verdict\LaravelAi\RecordAgentPromptProvenance;
use Fissible\Verdict\LaravelAi\RecordToolResultProvenance;
use Fissible\Verdict\LaravelAi\VerdictRunIntegration;
use Fissible\Verdict\Policies\LaravelPolicyAuthorizer;
use Fissible\Verdict\RateLimits\DatabaseRateLimitStore;
use Fissible\Verdict\RateLimits\RateLimitManager;
use Fissible\Verdict\Reviews\DatabaseReviewRequestStore;
use Fissible\Verdict\Reviews\DatabaseReviewStatusReader;
use Fissible\Verdict\Reviews\InMemoryReviewRequestStore;
use Fissible\Verdict\Reviews\InMemoryReviewStatusReader;
use Fissible\Verdict\Reviews\ReviewManager;
use Fissible\Verdict\Reviews\StoreBackedReviewStatusReader;
use Fissible\Verdict\Support\SystemClock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use LogicException;
use ReflectionClass;

final class VerdictServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/verdict.php', 'verdict');

        // A singleton so one instance sees every level of a nested run; it captures nothing, and
        // its WeakMap keeps no exception alive past the run that threw it.
        $this->app->singleton(HaltRunOnVerdictToolFailure::class);

        // Bound `scoped`, not `singleton`, and the distinction is load-bearing: this closure
        // resolves EvidenceRecorder and holds the result. A singleton would outlive a recorder an
        // application rebinds with a shorter lifetime — after a Container::forgetScopedInstances()
        // the wrapper keeps writing to the discarded instance while readers resolve the new one, and
        // nothing errors. See #183 and ADR 0020: a binding must not outlive what it captures.
        $this->app->scoped(CapabilityConfigurationStore::class, function (Container $app): CapabilityConfigurationStore {
            $store = config('verdict.capability_configurations.store');

            if ($store === null) {
                // By declared capability (the DurableEvidenceRecorder marker), not class name —
                // see CapabilityConfigurationStoreSelection (#310). verdict:validate warns when a
                // recorder that declares nothing falls through to the no-op store here.
                $store = CapabilityConfigurationStoreSelection::forRecorder(
                    EffectiveEvidenceClass::resolve(),
                );
            }

            if (! is_string($store)) {
                throw new LogicException('The Verdict capability configuration store configuration must contain a class name.');
            }

            if ($store === DatabaseCapabilityConfigurationStore::class) {
                $connection = config('verdict.capability_configurations.connection');
                $table = config('verdict.capability_configurations.table', 'verdict_capability_configurations');

                return new DatabaseCapabilityConfigurationStore(
                    connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
                    table: is_string($table) ? $table : 'verdict_capability_configurations',
                    events: $app->make(Dispatcher::class),
                );
            }

            $instance = $app->make($store);

            if (! $instance instanceof CapabilityConfigurationStore) {
                throw new LogicException("The [{$store}] capability configuration store must implement ".CapabilityConfigurationStore::class.'.');
            }

            return $instance;
        });
        $this->app->singleton(CapabilityRegistry::class, fn (Container $app): CapabilityRegistry => new CapabilityRegistry(
            fn (): CapabilityConfigurationStore => $app->make(CapabilityConfigurationStore::class),
        ));
        $this->app->singleton(CapabilityDiscovery::class, function (Container $app): CapabilityDiscovery {
            $paths = config('verdict.capabilities.discovery.paths', []);

            return new CapabilityDiscovery(
                rootPath: $app->path(),
                rootNamespace: $app->getNamespace(),
                paths: is_array($paths) ? array_values(array_filter($paths, is_string(...))) : [],
            );
        });

        // Singleton capturing singleton — coterminous lifetimes, which is ADR 0027 §2's rule
        // followed rather than risked: nothing here outlives what it captures. If either binding
        // ever becomes scoped, this capture must become lazy. That change is the tripwire, not this
        // line.
        $this->app->singleton(CapabilityRegistrar::class, fn (Container $app): CapabilityRegistrar => new CapabilityRegistrar(
            discovery: $app->make(CapabilityDiscovery::class),
            capabilities: $app->make(CapabilityRegistry::class),
        ));

        $this->app->singleton(ReleasePolicyRegistry::class);
        $this->app->singleton(FieldProjector::class);
        $this->app->singleton(CapabilityAuthorizer::class, LaravelPolicyAuthorizer::class);
        $this->app->singleton(Clock::class, SystemClock::class);
        VerdictRunIntegration::register($this->app);
        $this->app->scoped(ApprovalExecutionContext::class);
        $this->app->scoped(InvocationContext::class);
        $this->app->scoped(PromptProvenanceRegistry::class);
        // This depth counter suppresses only Verdict's own evaluation-time reads. It must not
        // survive an Octane request: a fatal during a suppressed operation can bypass normal
        // request cleanup, and a singleton would then hide executor predicates indefinitely.
        $this->app->scoped(EvaluationReadPredicateSuppression::class);

        $this->app->singleton(ApprovalReceiptStore::class, function (Container $app): ApprovalReceiptStore {
            $store = config('verdict.approvals.store', DatabaseApprovalReceiptStore::class);

            if (! is_string($store)) {
                throw new LogicException('The Verdict approval receipt store configuration must contain a class name.');
            }

            if ($store === DatabaseApprovalReceiptStore::class) {
                $connection = config('verdict.approvals.connection');
                $table = config('verdict.approvals.table', 'verdict_approval_receipts');
                $guardTable = config('verdict.approvals.consumed_binding_guards_table', 'verdict_consumed_binding_guards');
                $connection = $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null);

                return new DatabaseApprovalReceiptStore(
                    connection: $connection,
                    table: is_string($table) ? $table : 'verdict_approval_receipts',
                    events: $app->make(Dispatcher::class),
                    guards: new DatabaseConsumedBindingGuardStore(
                        $connection,
                        is_string($guardTable) ? $guardTable : 'verdict_consumed_binding_guards',
                    ),
                    scheme: $this->consumedBindingGuardScheme(),
                );
            }

            $instance = $app->make($store);

            if (! $instance instanceof ApprovalReceiptStore) {
                throw new LogicException("The [{$store}] approval receipt store must implement ".ApprovalReceiptStore::class.'.');
            }

            return $instance;
        });

        $this->app->singleton(ApprovalStatusReader::class, fn (Container $app): ApprovalStatusReader => $this->approvalStatusReader(
            $app->make(ApprovalReceiptStore::class),
        ));

        // Scoped because the concrete reader captures a connection. This keeps it from surviving
        // the connection scope that supplied it (ADR 0020/#183), while remaining a stateless read seam.
        $this->app->scoped(ChainGapReader::class, function (Container $app): ChainGapReader {
            $connection = config('verdict.evidence.attest.fallback_connection');
            $table = config('verdict.evidence.attest.fallback_table', 'verdict_evidence');

            return new DatabaseChainGapReader(
                connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
                table: is_string($table) ? $table : 'verdict_evidence',
            );
        });

        $this->app->scoped(ApprovalManager::class, function (Container $app): ApprovalManager {
            $ttl = config('verdict.approvals.ttl_seconds', 900);

            return new ApprovalManager(
                receipts: $app->make(ApprovalReceiptStore::class),
                executionContext: $app->make(ApprovalExecutionContext::class),
                clock: $app->make(Clock::class),
                approverProvenance: $app->make(ApproverProvenanceRelease::class),
                invocations: $app->make(InvocationContext::class),
                defaultTtlSeconds: is_int($ttl) ? $ttl : 900,
                authorizer: fn (): ?ApprovalDecisionAuthorizer => $this->approvalDecisionAuthorizer($app),
                summaries: $app->make(ApproverSummaryMaterializer::class),
                evidence: $app->make(EvidenceWriter::class),
                events: $app->make(Dispatcher::class),
                attestedIssuance: $app->make(AttestedIssuanceResolver::class)->resolve(),
                consumedBindingGuardScheme: $this->consumedBindingGuardScheme(),
            );
        });

        if ($this->app->bound(ReviewRequestStore::class) || config('verdict.reviews.store') !== null) {
            $this->app->singleton(ReviewRequestStore::class, function (Container $app): ReviewRequestStore {
                $store = config('verdict.reviews.store');

                if (! is_string($store)) {
                    throw new LogicException('The Verdict review request store configuration must contain a class name.');
                }

                // Built explicitly rather than resolved from the container, for the same reason the
                // approval store is: container resolution gives the constructor's defaults, so the
                // configured connection and table are silently ignored — while the migration stub
                // reads that same table name (#290) and creates it. The store would then read a
                // table nothing writes, and a reader over it would report an empty queue.
                if ($store === DatabaseReviewRequestStore::class) {
                    $connection = config('verdict.reviews.connection');
                    $table = config('verdict.reviews.table', 'verdict_review_requests');

                    return new DatabaseReviewRequestStore(
                        connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
                        table: is_string($table) ? $table : 'verdict_review_requests',
                    );
                }

                $instance = $app->make($store);

                if (! $instance instanceof ReviewRequestStore) {
                    throw new LogicException("The [{$store}] review request store must implement ".ReviewRequestStore::class.'.');
                }

                return $instance;
            });

            // Bound under the same condition as the store it reads, never more widely: an
            // application with no review lane must keep resolving an optional
            // `?ReviewStatusReader $reader = null` dependency to null, as it did before this
            // binding existed, rather than acquiring a binding that throws on the missing store.
            $this->app->singleton(ReviewStatusReader::class, fn (Container $app): ReviewStatusReader => $this->reviewStatusReader(
                $app->make(ReviewRequestStore::class),
            ));
        }

        $this->app->scoped(ReviewManager::class, function (Container $app): ReviewManager {
            $ttl = config('verdict.reviews.ttl_seconds', 900);

            return new ReviewManager(
                reviews: $app->make(ReviewRequestStore::class),
                clock: $app->make(Clock::class),
                authorizer: fn (): ?ReviewDecisionAuthorizer => $this->reviewDecisionAuthorizer($app),
                defaultTtlSeconds: is_int($ttl) ? $ttl : 900,
                evidence: $app->make(EvidenceWriter::class),
                invocations: $app->make(InvocationContext::class),
                events: $app->make(Dispatcher::class),
                summaries: $app->make(ApproverSummaryMaterializer::class),
                attestedIssuance: $app->make(AttestedIssuanceResolver::class)->resolve(),
                approverProvenance: $app->make(ApproverProvenanceRelease::class),
            );
        });

        $this->app->scoped(ApproverProvenanceRelease::class, fn (Container $app): ApproverProvenanceRelease => new ApproverProvenanceRelease(
            provenance: $app->make(ProvenanceLedger::class),
            releases: $app->make(ContextReleaseManager::class),
            policies: $app->make(ReleasePolicyRegistry::class),
        ));
        $this->app->scoped(ApproverSummaryMaterializer::class, fn (Container $app): ApproverSummaryMaterializer => new ApproverSummaryMaterializer(
            releases: $app->make(ContextReleaseManager::class),
        ));

        $this->app->singleton(EvidenceRecorder::class, function (Container $app): EvidenceRecorder {
            $recorder = config('verdict.evidence.recorder', NullEvidenceRecorder::class);

            if (! is_string($recorder)) {
                throw new LogicException('The Verdict evidence recorder configuration must contain a class name.');
            }

            if ($recorder === DatabaseEvidenceRecorder::class) {
                return $this->databaseEvidenceRecorder($app);
            }

            if ($recorder === AttestEvidenceRecorder::class) {
                $fallbackConnection = config('verdict.evidence.attest.fallback_connection');
                $fallbackTable = config('verdict.evidence.attest.fallback_table', 'verdict_evidence');
                $chain = config('verdict.evidence.attest.chain');
                $resolverClass = config('verdict.evidence.attest.chain_resolver');
                $onFailure = config('verdict.evidence.attest.on_failure', 'alert');
                $chainProvenance = config('verdict.evidence.attest.chain_provenance', false);
                $maxAttempts = config('verdict.evidence.attest.max_attempts', 3);
                $baseDelayMs = config('verdict.evidence.attest.base_delay_ms', 50);

                if ($chain !== null && (! is_string($chain) || $chain === '')) {
                    throw new LogicException('The Verdict attest chain configuration must contain a chain id string.');
                }

                if ($resolverClass !== null && (! is_string($resolverClass) || $resolverClass === '')) {
                    throw new LogicException('The Verdict attest chain resolver configuration must contain a class name.');
                }

                if ($chain === null && $resolverClass === null) {
                    throw new LogicException(
                        'AttestEvidenceRecorder requires an explicit chain-topology decision: set '
                        .'verdict.evidence.attest.chain to a fixed chain id for a single shared chain, or '
                        .'verdict.evidence.attest.chain_resolver to a class implementing '
                        .AttestChainResolver::class.' for per-tenant chains. This choice is not safely '
                        ."changeable later — a chain's hash-linked history cannot be retroactively split "
                        .'by tenant. See docs/limitations.md.'
                    );
                }

                if ($chain !== null && $resolverClass !== null) {
                    throw new LogicException(
                        'AttestEvidenceRecorder received both verdict.evidence.attest.chain and '
                        .'verdict.evidence.attest.chain_resolver. Configure exactly one — they express '
                        .'mutually exclusive chain topologies.'
                    );
                }

                if ($resolverClass !== null) {
                    // Validate eagerly, and without constructing the resolver, so misconfiguration
                    // fails here rather than degrading silently on the first evidence write: a
                    // resolver that only fails inside $app->make() would be caught by
                    // AttestEvidenceRecorder::writeChained() and turned into a chain_gap marker,
                    // leaving the deployment permanently unchained without ever throwing.
                    if (! class_exists($resolverClass)) {
                        throw new LogicException("The [{$resolverClass}] chain resolver class does not exist or could not be autoloaded.");
                    }

                    if (! in_array(AttestChainResolver::class, class_implements($resolverClass) ?: [], true)) {
                        throw new LogicException("The [{$resolverClass}] chain resolver must implement ".AttestChainResolver::class.'.');
                    }

                    if (! (new ReflectionClass($resolverClass))->isInstantiable()) {
                        throw new LogicException("The [{$resolverClass}] chain resolver must be an instantiable class.");
                    }

                    // Resolve through $app on every write, deliberately never caching an instance,
                    // so a request-scoped or tenant-scoped binding inside resolve() is re-evaluated
                    // fresh each time. Caching a resolved instance here would reintroduce the exact
                    // stale-state-across-requests bug this design exists to avoid under Octane.
                    $chainIdUsing = static fn (): string => $app->make($resolverClass)->resolve();
                } elseif ($chain !== null) {
                    $chainIdUsing = static fn (): string => $chain;
                } else {
                    // Unreachable: the two throws above guarantee exactly one of $chain/
                    // $resolverClass is set, so this branch can never run. It exists only because
                    // $chainIdUsing must be definitely assigned on every path. Branching on
                    // `elseif ($chain !== null)` here — a direct, local, single-variable check —
                    // rather than a bare `else` relying on the two throws above being deduced
                    // through an arrow function's implicit capture keeps the narrowing of $chain
                    // to non-empty-string version-independent: that cross-variable deduction is
                    // not reliably supported across the PHPStan/Larastan versions this package's
                    // dependency range spans (confirmed absent on the lowest supported version).
                    throw new LogicException('Unreachable: attest chain topology validated above.');
                }

                $connection = $app->make(DatabaseManager::class)->connection(
                    is_string($fallbackConnection) ? $fallbackConnection : null,
                );

                return new AttestEvidenceRecorder(
                    attest: $app->make(AttestRegistry::class),
                    fallback: new DatabaseEvidenceRecorder(
                        connection: $connection,
                        table: is_string($fallbackTable) ? $fallbackTable : 'verdict_evidence',
                        derivationsTable: is_string($fallbackDerivations = config('verdict.evidence.derivations_table', 'verdict_provenance_derivations')) ? $fallbackDerivations : 'verdict_provenance_derivations',
                        operationsTable: is_string($fallbackOperations = config('verdict.evidence.operations_table', 'verdict_approval_operations')) ? $fallbackOperations : 'verdict_approval_operations',
                        refusalsTable: is_string($fallbackRefusals = config('verdict.evidence.refusals_table', 'verdict_approval_refusals')) ? $fallbackRefusals : 'verdict_approval_refusals',
                    ),
                    connection: $connection,
                    events: $app->make(Dispatcher::class),
                    chainIdUsing: $chainIdUsing,
                    table: is_string($fallbackTable) ? $fallbackTable : 'verdict_evidence',
                    chainProvenance: (bool) $chainProvenance,
                    onFailure: is_string($onFailure) ? $onFailure : 'alert',
                    maxAttempts: is_int($maxAttempts) ? $maxAttempts : 3,
                    baseDelayMs: is_int($baseDelayMs) ? $baseDelayMs : 50,
                    refusalsTable: is_string($fallbackRefusals) ? $fallbackRefusals : 'verdict_approval_refusals',
                );
            }

            $instance = $app->make($recorder);

            if (! $instance instanceof EvidenceRecorder) {
                throw new LogicException("The [{$recorder}] evidence recorder must implement ".EvidenceRecorder::class.'.');
            }

            return $instance;
        });

        // `recorder` remains the pre-1.0 compatibility configuration. New adapters can provide
        // only the responsibility they own by configuring `writer` and/or `ledger` instead.
        // Bound `scoped`, not `singleton`, and the distinction is load-bearing: this closure
        // resolves EvidenceRecorder and holds the result. A singleton would outlive a recorder an
        // application rebinds with a shorter lifetime — after a Container::forgetScopedInstances()
        // the wrapper keeps writing to the discarded instance while readers resolve the new one, and
        // nothing errors. See #183 and ADR 0020: a binding must not outlive what it captures.
        $this->app->scoped(EvidenceWriter::class, function (Container $app): EvidenceWriter {
            $writer = config('verdict.evidence.writer');

            if ($writer === null) {
                return $app->make(EvidenceRecorder::class);
            }

            if (! is_string($writer)) {
                throw new LogicException('The Verdict evidence writer configuration must contain a class name.');
            }

            if ($writer === DatabaseEvidenceRecorder::class) {
                return $this->databaseEvidenceRecorder($app);
            }

            $instance = $app->make($writer);

            if (! $instance instanceof EvidenceWriter) {
                throw new LogicException("The [{$writer}] evidence writer must implement ".EvidenceWriter::class.'.');
            }

            return $instance;
        });

        // Bound `scoped`, not `singleton`, and the distinction is load-bearing: this closure
        // resolves EvidenceRecorder and holds the result. A singleton would outlive a recorder an
        // application rebinds with a shorter lifetime — after a Container::forgetScopedInstances()
        // the wrapper keeps writing to the discarded instance while readers resolve the new one, and
        // nothing errors. See #183 and ADR 0020: a binding must not outlive what it captures.
        $this->app->scoped(ProvenanceLedgerStore::class, function (Container $app): ProvenanceLedgerStore {
            $ledger = config('verdict.evidence.ledger');

            if ($ledger === null) {
                return $app->make(EvidenceRecorder::class);
            }

            if (! is_string($ledger)) {
                throw new LogicException('The Verdict provenance ledger configuration must contain a class name.');
            }

            if ($ledger === DatabaseEvidenceRecorder::class) {
                return $this->databaseEvidenceRecorder($app);
            }

            $instance = $app->make($ledger);

            if (! $instance instanceof ProvenanceLedgerStore) {
                throw new LogicException("The [{$ledger}] provenance ledger must implement ".ProvenanceLedgerStore::class.'.');
            }

            return $instance;
        });

        $this->app->singleton(RateLimitStore::class, function (Container $app): RateLimitStore {
            $store = config('verdict.rate_limits.store', DatabaseRateLimitStore::class);

            if (! is_string($store)) {
                throw new LogicException('The Verdict rate-limit store configuration must contain a class name.');
            }

            if ($store === DatabaseRateLimitStore::class) {
                $connection = config('verdict.rate_limits.connection');
                $table = config('verdict.rate_limits.table', 'verdict_rate_limit_buckets');

                return new DatabaseRateLimitStore(
                    connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
                    table: is_string($table) ? $table : 'verdict_rate_limit_buckets',
                );
            }

            $instance = $app->make($store);

            if (! $instance instanceof RateLimitStore) {
                throw new LogicException("The [{$store}] rate-limit store must implement ".RateLimitStore::class.'.');
            }

            return $instance;
        });

        $this->app->scoped(RateLimitManager::class, fn (Container $app): RateLimitManager => new RateLimitManager(
            store: $app->make(RateLimitStore::class),
            clock: $app->make(Clock::class),
        ));

        $this->app->singleton(ExecutionClaimStore::class, function (Container $app): ExecutionClaimStore {
            $store = config('verdict.execution_claims.store', DatabaseExecutionClaimStore::class);

            if (! is_string($store)) {
                throw new LogicException('The Verdict execution-claim store configuration must contain a class name.');
            }

            if ($store === DatabaseExecutionClaimStore::class) {
                $connection = config('verdict.execution_claims.connection');
                $table = config('verdict.execution_claims.table', 'verdict_execution_claims');

                return new DatabaseExecutionClaimStore(
                    connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
                    table: is_string($table) ? $table : 'verdict_execution_claims',
                );
            }

            $instance = $app->make($store);

            if (! $instance instanceof ExecutionClaimStore) {
                throw new LogicException("The [{$store}] execution-claim store must implement ".ExecutionClaimStore::class.'.');
            }

            return $instance;
        });

        $this->app->scoped(ExecutionClaimManager::class, fn (Container $app): ExecutionClaimManager => new ExecutionClaimManager(
            store: $app->make(ExecutionClaimStore::class),
            clock: $app->make(Clock::class),
        ));

        $this->app->singleton(ActionIntentStore::class, function (Container $app): ActionIntentStore {
            $store = config('verdict.intents.store', DatabaseActionIntentStore::class);

            if (! is_string($store)) {
                throw new LogicException('The Verdict action-intent store configuration must contain a class name.');
            }

            if ($store === DatabaseActionIntentStore::class) {
                $connection = config('verdict.intents.connection');
                $table = config('verdict.intents.table', 'verdict_action_intents');

                return new DatabaseActionIntentStore(
                    connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
                    table: is_string($table) ? $table : 'verdict_action_intents',
                );
            }

            $instance = $app->make($store);

            if (! $instance instanceof ActionIntentStore) {
                throw new LogicException("The [{$store}] action-intent store must implement ".ActionIntentStore::class.'.');
            }

            return $instance;
        });

        $this->app->scoped(ActionIntentManager::class, fn (Container $app): ActionIntentManager => new ActionIntentManager(
            store: $app->make(ActionIntentStore::class),
            clock: $app->make(Clock::class),
            globallyRequired: (bool) config('verdict.intents.required', false),
        ));

        $this->app->scoped(ContextReleaseManager::class, fn (Container $app): ContextReleaseManager => new ContextReleaseManager(
            policies: $app->make(ReleasePolicyRegistry::class),
            projector: $app->make(FieldProjector::class),
            evidence: $app->make(EvidenceWriter::class),
            clock: $app->make(Clock::class),
            invocations: $app->make(InvocationContext::class),
            provenance: $app->make(ProvenanceLedger::class),
        ));

        $this->app->scoped(ProvenanceLedger::class, fn (Container $app): ProvenanceLedger => new ProvenanceLedger(
            writer: $app->make(EvidenceWriter::class),
            store: $app->make(ProvenanceLedgerStore::class),
            clock: $app->make(Clock::class),
        ));

        $this->app->singleton(LiveEvaluationRunner::class, function (): LiveEvaluationRunner {
            $liveEnabled = config('verdict.evaluation.live_enabled', false);
            $maximumTrials = config('verdict.evaluation.maximum_trials', 25);
            $controlEnabled = config('verdict.evaluation.control_enabled', false);

            return new LiveEvaluationRunner(
                liveEnabled: $liveEnabled === true,
                maximumTrials: is_int($maximumTrials) ? $maximumTrials : 25,
                controlEnabled: $controlEnabled === true,
            );
        });

        // Singleton so the no-op-recorder warning fires once per process, not once per scoped
        // VerdictManager (which is rebuilt per live-evaluation trial). See NullRecorderWarning.
        $this->app->singleton(NullRecorderWarning::class);

        // Bound rather than scoped: the guard is a thin read of configuration, and caching an
        // instance would pin whatever the config said the first time anything resolved it.
        $this->app->bind(StrictProvenanceGuard::class, fn (Container $app): StrictProvenanceGuard => new StrictProvenanceGuard(
            enabled: (bool) config('verdict.approvals.strict_provenance', false),
            policies: $app->make(ReleasePolicyRegistry::class),
        ));

        $this->app->scoped(VerdictManager::class, function (Container $app): VerdictManager {
            $message = config('verdict.ai.denied_message', 'This action was not authorized.');

            return new VerdictManager(
                capabilities: $app->make(CapabilityRegistry::class),
                authorizer: $app->make(CapabilityAuthorizer::class),
                evidence: $app->make(EvidenceWriter::class),
                approvals: $app->make(ApprovalManager::class),
                contextReleases: $app->make(ContextReleaseManager::class),
                rateLimits: $app->make(RateLimitManager::class),
                executionClaims: $app->make(ExecutionClaimManager::class),
                provenance: $app->make(ProvenanceLedger::class),
                invocations: $app->make(InvocationContext::class),
                intents: $app->make(ActionIntentManager::class),
                strictProvenance: $app->make(StrictProvenanceGuard::class),
                deniedMessage: is_string($message) ? $message : 'This action was not authorized.',
                events: $app->make(Dispatcher::class),
                nullRecorderWarning: $app->make(NullRecorderWarning::class),
                // A closure, resolved per execution: the harness binds the window whenever it
                // likes — before or after this manager was constructed at boot — and production
                // deployments, which never bind one, pay a single bound() check per execution.
                executionWindow: static fn (): ?ExecutionWindow => $app->bound(ExecutionWindow::class)
                    ? $app->make(ExecutionWindow::class)
                    : null,
                resourceCheckpointCapture: static fn (): ?ResourceCheckpointCapture => $app->bound(ResourceCheckpointCapture::class)
                    ? $app->make(ResourceCheckpointCapture::class)
                    : null,
                reviewManager: static fn (): ?ReviewManager => ($app->bound(ReviewRequestStore::class)
                    || is_string(config('verdict.reviews.store')))
                    ? $app->make(ReviewManager::class)
                    : null,
                evaluationReadSuppression: $app->make(EvaluationReadPredicateSuppression::class),
            );
        });
    }

    private function databaseEvidenceRecorder(Container $app): DatabaseEvidenceRecorder
    {
        $connection = config('verdict.evidence.connection');
        $table = config('verdict.evidence.table', 'verdict_evidence');
        $derivations = config('verdict.evidence.derivations_table', 'verdict_provenance_derivations');
        $operations = config('verdict.evidence.operations_table', 'verdict_approval_operations');
        $refusals = config('verdict.evidence.refusals_table', 'verdict_approval_refusals');

        return new DatabaseEvidenceRecorder(
            connection: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null),
            table: is_string($table) ? $table : 'verdict_evidence',
            derivationsTable: is_string($derivations) ? $derivations : 'verdict_provenance_derivations',
            operationsTable: is_string($operations) ? $operations : 'verdict_approval_operations',
            refusalsTable: is_string($refusals) ? $refusals : 'verdict_approval_refusals',
        );
    }

    /**
     * Paired by store (ADR 0031 §2): a store that implements the reader contract itself is its
     * own pairing; the shipped database and in-memory readers own enumeration for their stores,
     * each on the store's own connection/state; any other store gets the store-backed status
     * reads, and its owner adds enumeration by implementing the contract (or binding
     * ApprovalStatusReader directly). verdict:validate names the enumeration-less pairing.
     */
    /**
     * The reader paired with the configured review store (#468). A store that reads for itself is
     * used as-is; the two shipped stores get their paired readers; anything else keeps the
     * store-backed reader, whose pendingWithin() refuses and names what to implement. Pairing the
     * shipped stores must not quietly promise enumeration for a store that cannot answer it.
     */
    private function reviewStatusReader(ReviewRequestStore $store): ReviewStatusReader
    {
        if ($store instanceof ReviewStatusReader) {
            return $store;
        }

        if ($store instanceof DatabaseReviewRequestStore) {
            return new DatabaseReviewStatusReader($store);
        }

        if ($store instanceof InMemoryReviewRequestStore) {
            return new InMemoryReviewStatusReader($store);
        }

        return new StoreBackedReviewStatusReader($store);
    }

    private function approvalStatusReader(ApprovalReceiptStore $store): ApprovalStatusReader
    {
        if ($store instanceof ApprovalStatusReader) {
            return $store;
        }

        if ($store instanceof DatabaseApprovalReceiptStore) {
            return new DatabaseApprovalStatusReader($store);
        }

        if ($store instanceof InMemoryApprovalReceiptStore) {
            return new InMemoryApprovalStatusReader($store);
        }

        // The collision seam is opt-in, so the paired reader must advertise it only when the
        // store can actually answer it — instanceof is what a consumer probes (#425).
        return $store instanceof DistinguishesReceiptCollisions
            ? new DistinguishingStoreBackedApprovalStatusReader($store)
            : new StoreBackedApprovalStatusReader($store);
    }

    /**
     * The keyed-digest scheme for the consumed-binding guard (ADR 0039). Null — keyless — unless the
     * config block is present. Built through ConsumedBindingGuardScheme::fromConfig(), which fails
     * closed: a misconfiguration throws InvalidConsumedBindingGuardConfig here rather than silently
     * degrading to keyless (the exposure keyed mode removes, and permanent because it is not retroactive).
     */
    private function consumedBindingGuardScheme(): ?ConsumedBindingGuardScheme
    {
        return ConsumedBindingGuardScheme::fromConfig(config('verdict.approvals.consumed_binding_guard'));
    }

    /**
     * Null when unconfigured — ApprovalManager::approve()/reject() then refuse (fail-closed)
     * rather than finalizing receipts on the caller's word alone. Not a boot-time refusal:
     * installs that never decide receipts should not be forced to configure one. Called from a
     * Closure the manager invokes at decision time, so a misconfigured class breaks only the
     * decision path; verdict:validate reports the same misconfiguration at the wiring audit.
     */
    private function approvalDecisionAuthorizer(Container $app): ?ApprovalDecisionAuthorizer
    {
        $authorizer = config('verdict.approvals.authorizer');

        if (! is_string($authorizer) || $authorizer === '') {
            return null;
        }

        if (! class_exists($authorizer)) {
            throw new LogicException("The [{$authorizer}] approval decision authorizer configured in [verdict.approvals.authorizer] does not exist.");
        }

        $instance = $app->make($authorizer);

        if (! $instance instanceof ApprovalDecisionAuthorizer) {
            throw new LogicException("The [{$authorizer}] approval decision authorizer must implement ".ApprovalDecisionAuthorizer::class.'.');
        }

        return $instance;
    }

    private function reviewDecisionAuthorizer(Container $app): ?ReviewDecisionAuthorizer
    {
        $authorizer = config('verdict.reviews.authorizer');

        if (! is_string($authorizer) || $authorizer === '') {
            return null;
        }

        if (! class_exists($authorizer)) {
            throw new LogicException("The [{$authorizer}] review decision authorizer configured in [verdict.reviews.authorizer] does not exist.");
        }

        $instance = $app->make($authorizer);

        if (! $instance instanceof ReviewDecisionAuthorizer) {
            throw new LogicException("The [{$authorizer}] review decision authorizer must implement ".ReviewDecisionAuthorizer::class.'.');
        }

        return $instance;
    }

    public function boot(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $events->listen(PromptingAgent::class, RecordAgentPromptProvenance::class);
        $events->listen(StreamingAgent::class, RecordAgentPromptProvenance::class);
        $events->listen(ToolInvoked::class, RecordToolResultProvenance::class);
        $events->listen(ToolFailed::class, HaltRunOnVerdictToolFailure::class);

        // Deferred to booted() so that application providers have registered their release policies
        // first — this asks whether an approver route exists, and at boot() time it would not yet.
        // Refusing here rather than at first use means a self-defeating configuration fails the
        // deploy, not the first request that reaches a confirmation gate.
        // booted(), not boot(): application providers register their capabilities first, so a
        // capability registered both ways collides deterministically rather than depending on
        // provider order. Nothing is caught — a definition that affirms the contract and cannot be
        // built fails the deploy, which is the earliest moment it can fail. See ADR 0027 §4.
        $this->app->booted(function (): void {
            $this->app->make(CapabilityRegistrar::class)->registerDiscovered();
        });

        $this->app->booted(function (): void {
            $this->app->make(StrictProvenanceGuard::class)->assertSatisfiable();
        });

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            CompareEvaluationCommand::class,
            CreateEvaluationBaselineCommand::class,
            ListExecutionClaimsCommand::class,
            MakeApprovalFlowCommand::class,
            MakeCapabilityCommand::class,
            PruneApprovalReceiptsCommand::class,
            PruneRateLimitBucketsCommand::class,
            ResolveExecutionClaimCommand::class,
            RunLiveEvaluationCommand::class,
            ValidateVerdictCommand::class,
            VerifyEvidenceCommand::class,
        ]);

        $this->publishes([
            __DIR__.'/../config/verdict.php' => config_path('verdict.php'),
        ], ['verdict', 'verdict-config']);

        $approvalMigration = [
            __DIR__.'/../database/migrations/create_verdict_approval_receipts_table.php.stub' => database_path('migrations/2026_08_01_000000_create_verdict_approval_receipts_table.php'),
            __DIR__.'/../database/migrations/add_proposal_provenance_to_verdict_approval_receipts_table.php.stub' => database_path('migrations/2026_08_16_000012_add_proposal_provenance_to_verdict_approval_receipts_table.php'),
            __DIR__.'/../database/migrations/add_approval_context_to_verdict_approval_receipts_table.php.stub' => database_path('migrations/2026_08_24_000013_add_approval_context_to_verdict_approval_receipts_table.php'),
            __DIR__.'/../database/migrations/add_approver_summary_to_verdict_approval_receipts_table.php.stub' => database_path('migrations/2026_08_31_000019_add_approver_summary_to_verdict_approval_receipts_table.php'),
            __DIR__.'/../database/migrations/add_pending_enumeration_index_to_verdict_approval_receipts_table.php.stub' => database_path('migrations/2026_08_31_000020_add_pending_enumeration_index_to_verdict_approval_receipts_table.php'),
            __DIR__.'/../database/migrations/create_verdict_consumed_binding_guards_table.php.stub' => database_path('migrations/2026_09_23_000021_create_verdict_consumed_binding_guards_table.php'),
            __DIR__.'/../database/migrations/create_verdict_binding_admission_locks_table.php.stub' => database_path('migrations/2026_09_24_000022_create_verdict_binding_admission_locks_table.php'),
            __DIR__.'/../database/migrations/add_scheme_to_verdict_consumed_binding_guards_table.php.stub' => database_path('migrations/2026_09_25_000023_add_scheme_to_verdict_consumed_binding_guards_table.php'),
        ];
        $reviewMigration = [
            __DIR__.'/../database/migrations/create_verdict_review_requests_table.php.stub' => database_path('migrations/2026_08_30_000017_create_verdict_review_requests_table.php'),
        ];
        $evidenceMigration = [
            __DIR__.'/../database/migrations/create_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_01_000001_create_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_provenance_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_01_000004_add_provenance_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_invocation_id_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_09_000005_add_invocation_id_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/create_verdict_provenance_derivations_table.php.stub' => database_path('migrations/2026_08_09_000006_create_verdict_provenance_derivations_table.php'),
            __DIR__.'/../database/migrations/add_tool_kind_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_10_000007_add_tool_kind_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_configuration_fingerprint_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_10_000008_add_configuration_fingerprint_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_actor_and_subject_fingerprints_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_11_000010_add_actor_and_subject_fingerprints_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_target_source_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_16_000011_add_target_source_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_tool_description_fingerprints_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_17_000013_add_tool_description_fingerprints_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_record_identity_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_19_000014_add_record_identity_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_intent_id_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_25_000015_add_intent_id_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/add_review_outcome_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_08_31_000018_add_review_outcome_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/create_verdict_approval_operations_table.php.stub' => database_path('migrations/2026_08_31_000020_create_verdict_approval_operations_table.php'),
            __DIR__.'/../database/migrations/add_review_request_fingerprint_to_verdict_evidence_table.php.stub' => database_path('migrations/2026_09_02_000021_add_review_request_fingerprint_to_verdict_evidence_table.php'),
            __DIR__.'/../database/migrations/create_verdict_approval_refusals_table.php.stub' => database_path('migrations/2026_09_27_000022_create_verdict_approval_refusals_table.php'),
            __DIR__.'/../database/migrations/add_scheme_to_verdict_approval_refusals_table.php.stub' => database_path('migrations/2026_12_27_000024_add_scheme_to_verdict_approval_refusals_table.php'),
        ];
        $rateLimitMigration = [
            __DIR__.'/../database/migrations/create_verdict_rate_limit_buckets_table.php.stub' => database_path('migrations/2026_08_01_000002_create_verdict_rate_limit_buckets_table.php'),
        ];
        $executionClaimMigration = [
            __DIR__.'/../database/migrations/create_verdict_execution_claims_table.php.stub' => database_path('migrations/2026_08_01_000003_create_verdict_execution_claims_table.php'),
        ];
        $capabilityConfigurationMigration = [
            __DIR__.'/../database/migrations/create_verdict_capability_configurations_table.php.stub' => database_path('migrations/2026_08_10_000009_create_verdict_capability_configurations_table.php'),
        ];
        $intentMigration = [
            __DIR__.'/../database/migrations/create_verdict_action_intents_table.php.stub' => database_path('migrations/2026_08_25_000016_create_verdict_action_intents_table.php'),
        ];

        $this->publishesMigrations(
            [...$approvalMigration, ...$reviewMigration, ...$evidenceMigration, ...$rateLimitMigration, ...$executionClaimMigration, ...$capabilityConfigurationMigration, ...$intentMigration],
            ['verdict', 'verdict-migrations'],
        );
        $this->publishesMigrations($approvalMigration, 'verdict-approval-migrations');
        $this->publishesMigrations($reviewMigration, 'verdict-review-migrations');
        $this->publishesMigrations($evidenceMigration, 'verdict-evidence-migrations');
        $this->publishesMigrations($rateLimitMigration, 'verdict-rate-limit-migrations');
        $this->publishesMigrations($executionClaimMigration, 'verdict-execution-claim-migrations');
        $this->publishesMigrations($capabilityConfigurationMigration, 'verdict-capability-configuration-migrations');
        $this->publishesMigrations($intentMigration, 'verdict-intent-migrations');
    }
}
