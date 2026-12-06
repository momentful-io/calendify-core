<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\MaintenanceQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use LogicException;
use Psr\Clock\ClockInterface;

/** Demand-driven preparation after a complete authorized read, in a separate short
 * transaction and the existing per-root lease. Native ordering is set based;
 * general series/run units reuse their existing durable completion records.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CandidateRecovery
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private RuleRegistry $providers,
        private OperationScope $operationScope,
        private ReadFreshness $readFreshness,
        private CollectionReadMetadata $collectionReadMetadata,
        private CandidateOrderQueries $candidateOrderQueries,
        private MaintenanceQueries $maintenanceQueries,
        private TransactionManager $transactionManager,
        private CandidateCoverage $candidateCoverage,
        private CandidateOrderPreparation $candidateOrderPreparation,
        private CollectionClassification $collectionClassification,
        private RunOccurrencePreparation $runOccurrencePreparation,
        private PublicationAccess $publicationAccess,
        private RoleGrants $roleGrants,
        private FreshnessQueries $freshnessQueries,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
    ) {}

    /** At most one eligible root advances per request. A ready hit queues no work.
     * @param array<string,ReadWindow> $requests
     */
    public function advance(?AuthenticatedAccount $actor, array $requests, ?ReadPolicy $policy = null): void
    {
        $policy ??= $this->readFreshness->configuration();
        if ($policy->checks->source() || ClassificationCacheMode::OnWrite !== $this->collectionReadMetadata->mode()) {
            return;
        }
        $window = CandidateOrderPreparation::ordinaryWindow($this->clock->now());
        foreach ($requests as $root => $requested) {
            if ($window->contains($requested) && $this->leased($actor, (string) $root, $requested, $window, $policy)) {
                return;
            }
        }
    }

    private function leased(
        ?AuthenticatedAccount $actor,
        string $root,
        ReadWindow $requested,
        ReadWindow $window,
        ReadPolicy $policy,
    ): bool {
        $raw = $this->candidateOrderQueries->rootUuid($root);
        if (false === $raw) {
            return false;
        }
        $id = Identity::fromBytes((string) $raw);
        $lock = 'calendify:freshness:' . substr(hash('sha256', $this->connection->getDatabase() . ':' . $id), 0, 40);
        $leases = $this->maintenanceQueries;
        if (1 !== (int) $leases->acquireLease($lock)) {
            return false;
        }
        try {
            // Derived work needs the same current-statement source admission as a
            // read, after any earlier schema/other-table lookup. Ordinary authored
            // writers retain their configured isolation; the root fence/lease stays held.
            return $this->transactionManager->recover(
                function () use ($actor, $id, $root, $requested, $window, $policy): bool {
                    $state = $this->readFreshness->acquire($policy);
                    CalendarPreparationScope::admit(
                        connection: $this->connection,
                        actor: $actor,
                        root: $id,
                        freshness: $state,
                        publicationAccess: $this->publicationAccess,
                        roleGrants: $this->roleGrants,
                        freshnessQueries: $this->freshnessQueries,
                        occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
                    );
                    $this->candidateOrderQueries->lockRoot($root);
                    if (null !== $this->candidateCoverage->load([$root], $requested)) {
                        return false;
                    }
                    $operation = $this->operationScope->current() ?? throw new LogicException(
                        'transaction.metadata_missing',
                    );
                    $operation->candidateProducing[$root] = true;
                    try {
                        if (!$this->attempt($root, $window, $state)) {
                            $this->attempt($root, $requested, $state);
                        }

                        return true;
                    } finally {
                        unset($operation->candidateProducing[$root]);
                    }
                },
            );
        } catch (DomainException $failure) {
            if ('installation.read_freshness_maintenance' === $failure->getMessage()
                || $failure instanceof AuthorizationDenied
                || $failure instanceof AuthenticationFailed) {
                return false;
            }
            throw $failure;
        } finally {
            $leases->releaseLease($lock);
        }
    }

    /** Prefer stable ordinary coverage, then the requested valid scope if a future
     * DST rejection prevents it. Other source/SQL failures remain visible.
     */
    private function attempt(string $root, ReadWindow $window, ReadFreshnessState $state): bool
    {
        try {
            return $this->produce($root, $window, $state);
        } catch (InvalidArgumentException $failure) {
            if (!CandidateOrderPreparation::windowFailure($failure)) {
                throw $failure;
            }
            $this->candidateOrderPreparation->refuseWindow($root, $state, $failure->getMessage());

            return false;
        }
    }

    private function produce(string $root, ReadWindow $window, ReadFreshnessState $state): bool
    {
        $metadata = $this->collectionReadMetadata;
        $classification = $metadata->load($root, $state);
        if (null === $classification) {
            $classification = $this->collectionClassification->read($root, current: true);
            $metadata->publish($root, $classification, $state);
        }
        $queries = $this->candidateOrderQueries;
        $kind = $queries->sourceKind($root);
        $keys = array_values(
            array_filter([FixedRuleProvider::KEY, RelativeRuleProvider::KEY, RecurrenceRuleProvider::KEY],
                static fn(string $key): bool => (bool) $kind[substr($key, 10) . '_rules']),
        );
        $eligible = $classification['direct'] && !(bool) $kind['custom_rules']
            && ($this->providers->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            === RuleRegistry::FIXED_PREPARATION_IDENTITY;
        $this->pending($root, $window, $state, $keys, $eligible);
        if (!$eligible) {
            return true;
        }
        $preparation = $this->candidateOrderPreparation;
        $identity = $this->providers->preparationIdentity((new TimeDataVersion())->current());
        $contents = $queries->missingContents($root, $window, $identity);
        if ([] !== $contents) {
            $preparation->series($contents, $window);
        }
        if (false !== $queries->missingSeries($root, $window, $identity)
            || !$this->runOccurrencePreparation->ensure($root, $window, $keys)) {
            return true;
        }
        $preparation->rebuild($root, $window, $state, prepareRuns: false);

        return true;
    }

    /** @param list<string> $keys */
    private function pending(
        string $root,
        ReadWindow $window,
        ReadFreshnessState $state,
        array $keys,
        bool $eligible,
    ): void {
        $coverage = $this->candidateCoverage;
        $this->collectionReadMetadata->publishCandidate($root, [
            'ready' => false,
            'runs_ready' => false,
            'relative' => \in_array(RelativeRuleProvider::KEY, $keys, true),
            'providers' => $keys,
            'building' => $eligible,
            'disposition' => $eligible ? 'building' : 'ineligible',
            'reason' => $eligible ? 'coverage_missing' : 'source_not_supported',
            'date_from' => (string) $window->dateFrom,
            'date_until' => (string) $window->dateUntil,
            'utc_from' => $window->utcFrom->format('Y-m-d H:i:s.u'),
            'utc_until' => $window->utcUntil->format('Y-m-d H:i:s.u'),
            'environment' => $coverage->environment($keys),
            'recovery_environment' => $coverage->environment(array_keys($this->providers->preparationVersions())),
        ], $state);
    }
}
