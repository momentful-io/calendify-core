<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Preparation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Persistence\UnitPreparationQueries;
use Calendify\Core\Module\Calendar\Preparation\UnitAvailability;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Doctrine\DBAL\Connection;

/** Admit current owner reasons and roots before selecting indexed temporal candidates.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalSourceAdmission
{
    public function __construct(
        private Connection $connection,
        private RuleRegistry $providers,
        private TypeRegistry $types,
        private ReadFreshness $readFreshness,
        private CollectionReadMetadata $collectionReadMetadata,
        private CandidateCoverage $candidateCoverage,
        private UnitAvailability $unitAvailability,
        private UnitPreparationQueries $unitPreparationQueries,
        private PublicationAccess $publicationAccess,
        private PublicationReadRows $publicationReadRowsForCompact,
        private PersonalSourceQueries $personalSourceQueries,
        private CandidateOrderQueries $candidateOrderQueries,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
    ) {}

    public function capture(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        CalendarPageRequest $page,
        ?ReadPolicy $policies,
        ?StreamProfile $profile,
    ): ?PersonalPreparation {
        $freshness = $this->readFreshness->acquire($policies);
        if (!$this->eligible($page, $freshness)) {
            return null;
        }
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            compact: true,
            sourceContext: false,
            policies: $freshness->view(),
            streamProfile: $profile,
        );
        $context->bind($actor, $source->owner);
        [$ignores, $positive, $contents, $rootIds] = $this->reasons($source);
        $metadata = $this->roots($source, $rootIds, $ignores, $context);
        $roots = array_map(strval(...), array_keys($metadata));
        $follows = $this->follows($source, $metadata);
        $runs = $this->runs($source, $metadata);
        [$coverage, $sourceBounds] = $this->coverage($roots, $page, $profile, $runs);
        $readyFollows = array_intersect_key($follows, $coverage);
        $readyRuns = array_values(
            array_filter(
                $runs,
                static fn(PersonalRunSource $run): bool => $coverage[$run->collectionKey]['runs_ready'] ?? false,
            ),
        );
        $missing = array_diff_key($metadata, $coverage);
        foreach ($runs as $run) {
            if (!($coverage[$run->collectionKey]['runs_ready'] ?? false)) {
                $missing[$run->collectionKey] = $metadata[$run->collectionKey];
            }
        }
        $plan = new PersonalReadPlan([],
            [],
            $source->selections,
            $runs,
            [],
            $ignores,
            $context,
            $this->connection,
            directFollows: array_values($follows));
        $selections = !$this->supported(
            $coverage,
            $contents,
            array_map(strval(...), array_keys($coverage)),
            $page,
            $profile,
        );

        return new PersonalPreparation(
            $plan, array_values($readyFollows),
            array_map(static fn(PersonalRunSource $run): string => $run->key, $readyRuns),
            $selections ? [] : $contents, $positive, $missing, $selections,
            array_any($coverage, static fn(array $prepared): bool => $prepared['unit_facts'] ?? false), $sourceBounds,
        );
    }

    private function eligible(CalendarPageRequest $page, ReadFreshnessState $freshness): bool
    {
        return !$page->completeWindow && !$freshness->checks->source()
            && PaginationPolicy::LiveKeyset === $freshness->pagination
            && ClassificationCacheMode::OnWrite === $this->collectionReadMetadata->mode();
    }

    /** @return array{PersonalIgnoreSet,PersonalIgnoreSet,list<string>,list<string>} */
    private function reasons(PersonalSourceSnapshot $source): array
    {
        $ignored = $positive = $contents = $roots = [];
        foreach ($source->selections as $selection) {
            if ('ignore' === $selection->kind) {
                $ignored[] = $selection->target;
            } elseif ('follow' === $selection->kind) {
                $roots[$selection->publicationKey] = $selection->publicationKey;
            } elseif (null === $selection->runKey && \in_array($selection->kind, ['like', 'agenda'], true)) {
                $positive[] = $selection->target;
                $contents[$selection->publicationKey] = $selection->publicationKey;
            }
        }
        foreach ($source->runs as $run) {
            $roots[$run->collectionKey] = $run->collectionKey;
        }

        return [
            new PersonalIgnoreSet($ignored),
            new PersonalIgnoreSet($positive),
            array_values($contents),
            array_values($roots),
        ];
    }

    /** @param list<string> $rootIds
     * @return array<string,array<string,mixed>>
     */
    private function roots(
        PersonalSourceSnapshot $source,
        array $rootIds,
        PersonalIgnoreSet $ignores,
        CalendarReadContext $context,
    ): array {
        sort($rootIds, \SORT_NATURAL);
        $scope = $source->scope;
        $access = $this->publicationAccess;
        $metadata = [];
        foreach (array_chunk($rootIds, 500) as $batch) {
            $rows = $this->publicationReadRowsForCompact->load($batch);
            foreach ($access->readableBatch($rows, $source->owner, $scope) as $row) {
                if (!$this->rootIncluded($row, $context->streamProfile, $ignores)) {
                    continue;
                }
                $scope->recordContext($row, $context, true);
                $metadata[(string) $row['id']] = $row;
            }
        }
        if ([] !== $metadata
            && false !== $this->personalSourceQueries->unavailableRoot(
                array_map(strval(...), array_keys($metadata)),
            )) {
            throw new OperationFailed(
                'installation.read_freshness_maintenance',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }

        return $metadata;
    }

    /** @param array<string,mixed> $row */
    private function rootIncluded(array $row, ?StreamProfile $profile, PersonalIgnoreSet $ignores): bool
    {
        return 'collection' === $row['kind'] && (null === $profile || $profile->collection((string) $row['type_key']))
            && !$ignores->publication(Identity::fromBytes((string) $row['public_uuid']));
    }

    /** @param array<string,array<string,mixed>> $metadata
     * @return array<string,string>
     */
    private function follows(PersonalSourceSnapshot $source, array $metadata): array
    {
        $follows = [];
        foreach ($source->selections as $selection) {
            if ('follow' === $selection->kind && isset($metadata[$selection->publicationKey])) {
                $follows[$selection->publicationKey] = $selection->publicationKey;
            }
        }

        return $follows;
    }

    /** @param array<string,array<string,mixed>> $metadata
     *
     * @return list<PersonalRunSource>
     */
    private function runs(PersonalSourceSnapshot $source, array $metadata): array
    {
        $runs = [];
        foreach ($source->runs as $run) {
            if (!isset($metadata[$run->collectionKey])) {
                continue;
            }
            if (!$this->types->definition((string) $metadata[$run->collectionKey]['type_key'])->personallyStartable) {
                throw new OperationFailed(
                    'time.run_capability_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $runs[] = $run;
        }

        return $runs;
    }

    /** @param list<string> $roots
     * @param list<PersonalRunSource> $runs
     *
     * @return array{array<string,array<string,mixed>>,array<string,array<string,mixed>>}
     */
    private function coverage(array $roots, CalendarPageRequest $page, ?StreamProfile $profile, array $runs): array
    {
        [$coverage, $sourceBounds] = $this->candidateCoverage->inspect($roots, $page->window->evaluation);
        $unprepared = array_values(array_diff($roots, array_map(strval(...), array_keys($coverage))));
        $allProviders = null === $profile?->providers
            || [] === array_diff(
                array_keys($this->providers->preparationVersions()),
                array_keys($profile->providers),
            );
        if ([] !== $unprepared && $allProviders && !$this->preferCanonical($unprepared, $runs, $sourceBounds)) {
            // The unit selector covers this whole admitted set. Prove every root,
            // including roots whose ordering header remains valid: a surviving
            // header alone does not prove the conservative generation identity.
            $coverage = $this->unitAvailability
                ->available($roots, $page->window->evaluation);
        }
        foreach ($coverage as $key => $prepared) {
            if (null !== $profile?->providers
                && (!isset($prepared['providers'])
                    || [] !== array_diff(
                        $prepared['providers'],
                        array_keys($profile->providers),
                    ))) {
                unset($coverage[$key]);
            }
        }

        return [$coverage, $sourceBounds];
    }

    /** Fixed-only missing follows use the existing native prefix/remainder instead of
     * proving every ready root again. A small other follow retains the measured
     * canonical work hint. These choices never certify completeness or authority.
     *
     * @param list<string> $missing
     * @param list<PersonalRunSource> $runs
     * @param array<string,array<string,mixed>> $bounds
     */
    private function preferCanonical(array $missing, array $runs, array $bounds): bool
    {
        if (array_any($runs, static fn(PersonalRunSource $run): bool => \in_array($run->collectionKey, $missing, true),
        )) {
            return false;
        }
        if (array_all(
            $missing,
            static fn(string $root): bool => isset($bounds[$root]) && self::fixedOnlyBounds($bounds[$root]),
        )) {
            return true;
        }
        if (1 !== \count($missing)) {
            return false;
        }
        $work = $this->unitPreparationQueries->rootWork($missing[0]);

        return $work['members'] <= 2000 && $work['estimated_rules'] >= 200000;
    }

    /** @param array<string,mixed> $bounds */
    private static function fixedOnlyBounds(array $bounds): bool
    {
        return $bounds['direct'] && $bounds['native'] && !$bounds['relative'] && !$bounds['other']
            && null === $bounds['recurrenceDays'];
    }

    /** @param array<string,array<string,mixed>> $coverage
     * @param list<string> $contents
     * @param list<string> $roots
     */
    private function supported(
        array $coverage,
        array $contents,
        array $roots,
        CalendarPageRequest $page,
        ?StreamProfile $profile,
    ): bool {
        if (false !== $this->candidateOrderQueries->missingSelection($contents, $roots, $page->window->evaluation)) {
            return false;
        }
        if (null === $profile?->providers) {
            return true;
        }
        foreach ($coverage as $prepared) {
            if (!isset($prepared['providers'])
                || [] !== array_diff(
                    $prepared['providers'],
                    array_keys($profile->providers),
                )) {
                return false;
            }
        }

        return [] === $contents || $this->selectedProviders($contents, $profile);
    }

    /** Unknown required providers retain canonical admission, including units with empty output.
     * @param list<string> $contents
     */
    private function selectedProviders(array $contents, StreamProfile $profile): bool
    {
        $kind = $this->candidateOrderQueries->changedKind($contents);
        if ((bool) $kind['custom_rules']) {
            return false;
        }
        foreach (['fixed', 'relative', 'recurrence'] as $capability) {
            if ((bool) $kind[$capability . '_rules'] && !isset($profile->providers['calendify.' . $capability])) {
                return false;
            }
        }

        return true;
    }
}
