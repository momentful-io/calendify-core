<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Read\CollectionReadMembers;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Catalogue\Persistence\CatalogueQueries;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/** Request-local identity predicate over current authorized source, with no derived-cache writes.
 * The common graph walker and rule/exception evaluator own semantics; search owns only existential
 * selection/earliest-date ordering. Explicit collaborators keep this bounded read together without per-result API calls.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final class CatalogueDates
{
    private readonly ViewerWindow $window;
    private readonly ?CatalogueDateFilter $filter;
    private readonly DateTimeImmutable $now;
    private readonly string $timeVersion;
    private readonly SeriesEvaluator $evaluator;
    private readonly BulkSeriesDefinitions $definitions;
    /** @var array<string,?OccurrenceTime> */
    private array $times = [];
    private readonly ViewerOrder $order;
    private readonly bool $fixedTimePrefilter;
    private readonly bool $maintainedFixedTimes;

    public function __construct(
        private SeriesDefinitions $seriesDefinitions,
        private readonly Connection $connection,
        RuleRegistry $rules,
        private readonly CatalogueQuery $query,
        private readonly ReadFreshness $readFreshness,
        private readonly InstallationGuard $installationGuard,
        private readonly CatalogueQueries $catalogueQueries,
        private readonly RuleQueries $ruleQueries,
        private readonly PublicationAccess $publicationAccess,
        private readonly CalendarMemberships $calendarMembershipsForCompact,
        private readonly FreshnessQueries $freshnessQueries,
        private readonly bool $sorting = false,
        ?DateTimeImmutable $now = null,
    ) {
        $freshness = $this->readFreshness->acquire();
        $this->maintainedFixedTimes = !$freshness->checks->source()
            && ($rules->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            === RuleRegistry::FIXED_PREPARATION_IDENTITY;
        $this->fixedTimePrefilter = $this->maintainedFixedTimes
            && ((null !== $query->dates && !$query->dates->oneSided())
                || \in_array(
                    $query->timeState,
                    ['current', 'upcoming'],
                    true,
                ));
        $this->timeVersion = $this->installationGuard->checkTemporal();
        $zone = (new LocalTimeResolver())->timezone($query->timezone);
        $this->now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $today = $this->now->setTimezone($zone)->format('Y-m-d');
        $this->filter = $query->dates ?? (null === $query->timeState
            ? null
            : new CatalogueDateFilter(
                $today,
                'current' === $query->timeState ? $today : null,
                $query->timezone,
            ));
        // Source/fingerprint capture only. Open search below is never clipped to this day.
        $this->window = $this->filter?->boundaryWindow() ?? ViewerWindow::create(
            CivilDate::fromString('2000-01-01'),
            CivilDate::fromString('2000-01-02'),
            $zone,
        );
        $this->order = new ViewerOrder($zone);
        $this->evaluator = new SeriesEvaluator($rules);
        $this->definitions = new BulkSeriesDefinitions(
            connection: $connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
        );
    }

    /** @param list<array<string,mixed>> $rows Current independently admitted identities, at most 500
     * @return list<array<string,mixed>>
     */
    public function select(array $rows, ?AccountAuthority $account, PublicationReadScope $scope): array
    {
        $roots = array_values(array_filter($rows, static fn(array $row): bool => 'collection' === $row['kind']));
        // Existence checks must remain lazy: preloading the whole graph defeats the
        // first matching appointment exit below. Sorting still needs the complete graph.
        $members = $this->sorting ? new CollectionReadMembers(
            connection: $this->connection,
            publicationAccess: $this->publicationAccess,
            calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
            fixedWindow: $this->fixedDateWindow(),
            fixedDateMode: $this->query->dates->mode ?? 'overlap',
        ) : null;
        if (null !== $members) {
            $members->load(array_map(static fn(array $row): string => (string) $row['id'], $roots));
            $members->expand($account, $scope);
        }
        $this->remember(array_values(array_filter($rows, static fn(array $row): bool => 'content' === $row['kind'])));
        $walker = new CollectionDiscovery(
            connection: $this->connection,
            publicationAccess: $this->publicationAccess,
            compact: true,
            anchored: true,
            preloaded: $members,
        );
        $selected = [];
        foreach ($rows as $row) {
            $time = 'collection' === $row['kind'] ? $this->collectionTime($row, $account, $scope, $walker)
                : ($this->times['p' . $row['id']] ?? null);
            if (null !== $time || null === $this->filter) {
                if ($this->sorting) {
                    $row['date_time'] = $time;
                    $row['date_order'] = null === $time ? null : $this->order->key($time);
                }
                $selected[] = $row;
            }
        }

        return $selected;
    }

    private function fixedDateWindow(): ?ReadWindow
    {
        return $this->fixedTimePrefilter && null !== $this->query->dates && !$this->query->dates->oneSided()
            ? $this->window->evaluation : null;
    }

    /** @param list<array<string,mixed>> $contents Already authorized metadata, at most 500 */
    private function remember(array $contents, bool $prefiltered = false): void
    {
        $pending = [];
        foreach ($contents as $row) {
            $key = 'p' . $row['id'];
            if (!\array_key_exists($key, $this->times)) {
                $pending[$key] = $row;
            }
        }
        $pending = $this->rememberFixed($prefiltered ? $pending : $this->fixedCandidates($pending));
        foreach (array_keys($pending) as $key) {
            $this->times[$key] = null;
        }
        foreach (
            $this->definitions->batches(
                array_values($pending),
                $this->timeVersion,
                $this->window->evaluation,
                absoluteOnly: true,
            ) as $batch
        ) {
            foreach ($batch as $snapshot) {
                $this->rememberUnit($snapshot);
            }
        }
    }

    /** @param array<string,array<string,mixed>> $pending
     * @return array<string,array<string,mixed>> Definitions still requiring canonical evaluation
     */
    private function rememberFixed(array $pending): array
    {
        if ([] === $pending || !$this->maintainedFixedTimes) {
            return $pending;
        }
        $ids = array_map(static fn(array $row): string => (string) $row['id'], array_values($pending));
        foreach (($this->catalogueQueries)->singleFixedTimes($ids) as $row) {
            $key = 'p' . $row['content_id'];
            $time = OccurrenceTime::fromColumns($row);
            $this->times[$key] = $this->matches($time) ? $time : null;
            unset($pending[$key]);
        }

        return $pending;
    }

    private function matches(OccurrenceTime $time): bool
    {
        return ($this->filter?->matches($time, $this->window) ?? true) && $this->query->matchesTime($time, $this->now);
    }

    /** @param array<string,array<string,mixed>> $pending
     * @return array<string,array<string,mixed>> unknown units and possible matches still require canonical evaluation
     */
    private function fixedCandidates(array $pending): array
    {
        if ([] !== $pending && $this->fixedTimePrefilter) {
            $store = $this->catalogueQueries;
            $contents = array_values(array_map(static fn(array $row): string => (string) $row['id'], $pending));
            $nonmatches = null !== $this->query->dates && !$this->query->dates->oneSided()
                ? $store->fixedDateNonmatches($contents, $this->window->evaluation, $this->query->dates->mode)
                : $store->fixedTimeNonmatches(
                    $contents,
                    (string) $this->query->timeState,
                    $this->now
                        ->setTimezone($this->window->zone)->format('Y-m-d'),
                    $this->now
                        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                );
            foreach ($nonmatches as $id) {
                $key = 'p' . $id;
                $this->times[$key] = null;
                unset($pending[$key]);
            }
        }

        return $pending;
    }

    private function rememberUnit(SeriesSnapshot $snapshot): void
    {
        $key = 'p' . $snapshot->contentKey;
        if (!$this->sorting && null !== $this->times[$key]) {
            return;
        }
        $time = $this->unitTime($snapshot);
        if (null !== $time) {
            $this->times[$key] = $this->earlier($this->times[$key], $time);
        }
    }

    private function unitTime(SeriesSnapshot $snapshot): ?OccurrenceTime
    {
        if (null === $this->filter || $this->filter->oneSided()) {
            $before = $this->filter?->before;

            return $this->evaluator->matchingBefore(
                $snapshot->rule,
                $snapshot->exceptions,
                null === $before ? null : CivilDate::fromString($before),
                null === $before ? null : $this->filter->boundaryInstant($this->window),
                $this->matches(...),
                $this->sorting ? $this->order : null,
            );
        }
        $first = null;
        foreach (
            $this->evaluator->evaluate(
                $snapshot->rule,
                $snapshot->exceptions,
                $this->window->evaluation,
            ) as $slot
        ) {
            if ($this->matches($slot->time)) {
                $first = $this->earlier($first, $slot->time);
                if (!$this->sorting) {
                    return $first;
                }
            }
        }

        return $first;
    }

    private function earlier(?OccurrenceTime $first, OccurrenceTime $time): OccurrenceTime
    {
        return null === $first || $this->order->key($time) < $this->order->key($first) ? $time : $first;
    }

    /** @param array<string,mixed> $root */
    private function collectionTime(
        array $root,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        CollectionDiscovery $walker,
    ): ?OccurrenceTime {
        CalendarPreparationScope::maintenance(parent: (string) $root['id'], freshnessQueries: $this->freshnessQueries);
        $first = null;
        foreach ($walker->fromRoot($root, $account, $scope) as $batch) {
            // Global editorial search has no personal anchor. Relative placements cannot invent one.
            $absolute = array_values(array_filter($batch, static fn(array $row): bool => !$row['requires_anchor']));
            $absolute = $this->possibleContents($absolute);
            // Existence needs a small prefix, while date ordering needs every admitted member.
            foreach ($this->sorting ? [$absolute] : array_chunk($absolute, 8) as $chunk) {
                $this->remember($chunk, prefiltered: !$this->sorting && $this->fixedTimePrefilter);
                foreach ($chunk as $row) {
                    $time = $this->times['p' . $row['id']];
                    if (null !== $time) {
                        $first = $this->earlier($first, $time);
                        if (!$this->sorting) {
                            return $first;
                        }
                    }
                }
            }
        }

        return $first;
    }

    /** Reject fixed nonmatches once per already admitted batch; only the small possible-match
     * prefix below needs canonical snapshots. A retained match already proves existence.
     *
     * @param list<array<string,mixed>> $contents
     *
     * @return list<array<string,mixed>>
     */
    private function possibleContents(array $contents): array
    {
        if ($this->sorting || !$this->fixedTimePrefilter) {
            return $contents;
        }
        $pending = [];
        foreach ($contents as $row) {
            $key = 'p' . $row['id'];
            if (isset($this->times[$key])) {
                return [$row];
            }
            if (!\array_key_exists($key, $this->times)) {
                $pending[$key] = $row;
            }
        }

        return array_values($this->fixedCandidates($pending));
    }
}
