<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Preparation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Fixed\RelativeMembershipCandidates;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\IndexedOccurrenceSelection;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Persistence\UnitPreparationQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Read\CollectionReadMembers;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Persistence\PersonalRemainderQueries;
use Calendify\Core\Module\Personal\Source\PersonalReadDiscovery;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Personal\Source\PersonalSelectionSource;
use Calendify\Core\Module\Personal\Source\PersonalSourcePolicy;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Time\RelativeUnitMemo;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;

/** Bounded current evaluation of unavailable personal sources, merged with the valid indexed prefix.
 * Reuses canonical graph, rule, run and permission contracts; never publishes source-filtered caches.
 * The graph/run/selection DTOs meet at this request-local composition boundary; splitting it
 * by source type would duplicate the common authority, page merge and time-evaluation protocol.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final class MissingPersonalSources
{
    /** @var array<string,array{OccurrenceOrderKey,TemporalOccurrence,array<string,mixed>}> */
    private array $kept = [];
    /** @var array<string,string> */
    private array $nativeFollows = [];
    /** @var array<string,array{string,string}> */
    private array $seen = [];
    /** @var array<string,array<string,mixed>> */
    private array $pendingRoots = [];
    /** @var array<string,array<string,array<string,mixed>>> */
    private array $pendingGraphs = [];
    /** @var array<string,PersonalRunSource> */
    private array $pendingRuns = [];
    /** @var array<string,true> */
    private array $pendingFollows = [];
    private int $pendingCount = 0;
    private RelativeUnitMemo $units;

    public function __construct(
        private PersonalReadDiscovery $readDiscovery,
        private readonly PersonalEvaluation $evaluation,
        private readonly RuleRegistry $providers,
        private readonly ?ReadPolicy $policies,
        private readonly ?StreamProfile $profile,
        private readonly IndexedOccurrenceSelection $indexedOccurrenceSelection,
        private readonly UnitPreparationQueries $unitPreparationQueries,
        private readonly PersonalRemainderQueries $personalRemainderQueries,
        private readonly RoleGrants $roleGrants,
        private readonly PublicationAccess $publicationAccess,
        private readonly OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private readonly CalendarMemberships $calendarMembershipsForCompact,
    ) {}

    /** @param list<TemporalOccurrence> $indexed
     *
     * @return array{list<TemporalOccurrence>,?OccurrenceOrderKey}
     */
    public function select(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        PersonalPreparation $admitted,
        array $indexed,
        CalendarPageRequest $page,
    ): array {
        $plan = $admitted->plan;
        $this->units = $this->evaluation->fallbackUnits($page->window->evaluation);
        $this->offer($indexed, $plan->context, $page);
        $scope = $source->scope;
        $readyRoots = array_fill_keys($admitted->roots, true);
        $readyRuns = array_fill_keys($admitted->runs, true);
        [$marks, $follows] = $this->reasons($source);
        $this->nativePrefix(admitted: $admitted, page: $page, follows: $follows);
        $empty = $this->emptyRemainder($source, $admitted, $page);

        foreach (array_chunk(array_diff_key($admitted->missing, $empty), 128, true) as $missing) {
            $this->roots($actor, $source, $plan, $missing, $readyRuns, $readyRoots, $follows, $marks, $scope, $page);
        }
        $this->flush($actor, $source, $plan, $marks, $page);
        if ($admitted->selections) {
            $selections = array_values(
                array_filter(
                    $source->selections,
                    static fn(PersonalSelectionSource $selection): bool => 'follow' !== $selection->kind
                        && null === $selection->runKey,
                ),
            );
            $explicit = new PersonalSourceSnapshot(
                owner: $source->owner,
                selections: $selections,
                runs: [],
                connection: $source->connection,
                roleGrants: $this->roleGrants,
            );
            $selected = $this->readDiscovery
                ->discover(
                    $actor,
                    $explicit,
                    true,
                    $page->window->evaluation,
                    $this->evaluation->relativeUnitReaders(),
                    policies: $this->policies,
                    profile: $this->profile,
                );
            $this->offer(
                $this->evaluation->page($selected, $page, retainExtra: true, memo: $this->units)[0],
                $selected->context,
                $page,
            );
        }
        $rows = array_values($this->kept);
        $more = \count($rows) > $page->size;
        $rows = \array_slice($rows, 0, $page->size);
        $metadata = array_column($rows, 2);
        $plan->context->preparedMetadata($metadata, array_map(strval(...), array_column($metadata, 'publisher_id')));

        return [array_column($rows, 1), $more ? $rows[$page->size - 1][0] : null];
    }

    /** @param list<TemporalOccurrence> $items */
    private function offer(array $items, CalendarReadContext $context, CalendarPageRequest $page): void
    {
        $order = new ViewerOrder($page->window->zone);
        foreach ($items as $item) {
            $target = $item->target->key();
            $tuple = hash('sha256', json_encode($item->target->tuple(), \JSON_THROW_ON_ERROR));
            $time = hash('sha256', json_encode($item->time->columns(), \JSON_THROW_ON_ERROR));
            if (isset($this->seen[$target])) {
                if ($this->seen[$target][0] !== $tuple) {
                    throw new OperationFailed('selection.hash_collision');
                }
                if ($this->seen[$target][1] !== $time) {
                    throw new OperationFailed(
                        'evaluation.context_changed',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                continue;
            }
            $this->seen[$target] = [$tuple, $time];
            $this->kept[$target] = [
                OccurrenceOrderKey::create($item->time, $item->target, $order),
                $item,
                $context->metadata($item->target->publication),
            ];
            uasort($this->kept, static fn(array $left, array $right): int => $left[0]->compare($right[0]));
            if (\count($this->kept) > $page->size + 1) {
                array_pop($this->kept);
            }
        }
    }

    /** @return array{array<string,list<PersonalSelectionSource>>,array<string,true>} */
    private function reasons(PersonalSourceSnapshot $source): array
    {
        $marks = $follows = [];
        foreach ($source->selections as $selection) {
            if ('follow' === $selection->kind) {
                $follows[$selection->publicationKey] = true;
            } elseif (\in_array($selection->kind, ['like', 'agenda'], true)) {
                $marks['p' . $selection->publicationKey][] = $selection;
            }
        }

        return [$marks, $follows];
    }

    /** @param array<string,true> $follows */
    private function nativePrefix(PersonalPreparation $admitted, CalendarPageRequest $page, array $follows): void
    {
        $plan = $admitted->plan;
        $readyRoots = array_fill_keys($admitted->roots, true);
        foreach (array_keys($admitted->missing) as $root) {
            if (isset($follows[$root]) && !isset($readyRoots[$root])
                && !array_any(
                    $plan->runs,
                    static fn(PersonalRunSource $run): bool => $run->collectionKey === (string) $root,
                )) {
                $this->nativeFollows[(string) $root] = (string) $root;
            }
        }
        if ([] !== $this->nativeFollows) {
            $native = $this->indexedOccurrenceSelection->select(
                array_values($this->nativeFollows),
                [],
                $plan->context,
                $page,
                $plan->ignores,
                retainExtra: true,
                nativeOnly: true,
            );
            $this->offer($native[0], $plan->context, $page);
        }
    }

    /** A page bound can prove a simple source has no required canonical candidate before its lookahead.
     * @return array<string,true>
     */
    private function emptyRemainder(
        PersonalSourceSnapshot $source,
        PersonalPreparation $admitted,
        CalendarPageRequest $page,
    ): array {
        $date = $this->lookaheadDate($page);
        if (null === $date) {
            return [];
        }
        $roots = array_map(strval(...), array_keys($admitted->missing));
        $complex = $this->unitPreparationQueries->complexRoots($roots);
        $simple = array_values(array_diff($roots, $complex));
        if ([] === $simple) {
            return [];
        }
        $queries = $this->personalRemainderQueries;
        $current = $queries->currentRevisions($simple);
        $gap = CivilDate::fromString((string) $date->plusDays(1))->daysUntil($page->window->evaluation->dateFrom);
        $recurrence = ($this->providers->preparationVersions()[RecurrenceRuleProvider::KEY] ?? null)
            === [RuleRegistry::RECURRENCE_PREPARATION_IDENTITY, '1', '0.1', 'urn:calendify:payload:time-recurrence:1'];
        $relativeUntil = (string) $date->plusDays(2);
        [$minimumAnchor, $relative] = $this->relativeBound($source, $relativeUntil);
        [$empty, $pending, $native] = $this->maintainedPartition(
            $simple,
            $current,
            $admitted->sourceBounds,
            $gap,
            $recurrence,
            $relative,
        );
        if ([] === $pending) {
            return $empty;
        }
        $proved = $queries->emptyRoots(
            $pending,
            $native,
            $page->window->evaluation,
            (string) $date->plusDays(1),
            $relativeUntil,
            $minimumAnchor,
            $recurrence,
            array_keys($this->evaluation->relativeUnitReaders()),
        );

        return $empty + $proved;
    }

    private function lookaheadDate(CalendarPageRequest $page): ?CivilDate
    {
        if (\count($this->kept) <= $page->size) {
            return null;
        }
        $lookahead = end($this->kept);
        if (false === $lookahead) {
            return null;
        }
        $date = CivilDate::fromString($lookahead[0]->position()['date']);

        return (string) $date >= '9999-12-30' ? null : $date;
    }

    /** Current anchor lower bound for the installed built-in relative layout; keep the SQL proof's civil slack.
     * @return array{?string,bool}
     */
    private function relativeBound(PersonalSourceSnapshot $source, string $relativeUntil): array
    {
        $anchors = array_map(static fn(PersonalRunSource $run): string => (string) $run->anchor, $source->runs);
        $minimumAnchor = [] === $anchors ? null : min($anchors);
        $installed = ($this->providers->preparationVersions()[RelativeRuleProvider::KEY] ?? null)
            === [RuleRegistry::RELATIVE_PREPARATION_IDENTITY, '1', '0.1', 'urn:calendify:payload:time-relative:1'];

        return [$minimumAnchor, $installed && null !== $minimumAnchor && $minimumAnchor >= $relativeUntil];
    }

    /** @param list<string> $simple
     * @param array<string,string> $current
     * @param array<string,array<string,mixed>> $sourceBounds
     *
     * @return array{array<string,true>,list<string>,list<string>}
     */
    private function maintainedPartition(
        array $simple,
        array $current,
        array $sourceBounds,
        int $gap,
        bool $recurrence,
        bool $relative,
    ): array {
        $empty = $pending = $native = [];
        foreach ($simple as $root) {
            $bounds = $this->currentBounds($sourceBounds[$root] ?? null, (string) ($current[$root] ?? ''));
            $requiresNative = !isset($this->nativeFollows[$root]) && (null === $bounds || $bounds['native']);
            if ($this->boundedEmpty($bounds, $gap, $recurrence, $relative, $requiresNative)) {
                $empty[$root] = true;
            } else {
                $pending[] = $root;
                if ($requiresNative) {
                    $native[] = $root;
                }
            }
        }

        return [$empty, $pending, $native];
    }

    /** @param array<string,mixed>|null $bounds
     * @return array<string,mixed>|null
     */
    private function currentBounds(?array $bounds, string $revision): ?array
    {
        return null !== $bounds && $bounds['revision'] === $revision && $bounds['direct'] ? $bounds : null;
    }

    /** @param array<string,mixed>|null $bounds */
    private function boundedEmpty(
        ?array $bounds,
        int $gap,
        bool $recurrence,
        bool $relative,
        bool $requiresNative,
    ): bool {
        return null !== $bounds && !$bounds['other'] && !$requiresNative
            && (!$bounds['relative'] || $relative)
            && (null === $bounds['recurrenceDays'] || ($recurrence && $bounds['recurrenceDays'] <= $gap));
    }

    /** @param array<string,array<string,mixed>> $missing
     * @param array<string,true> $readyRuns
     * @param array<string,true> $readyRoots
     * @param array<string,true> $follows
     * @param array<string,list<PersonalSelectionSource>> $marks
     */
    private function roots(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        PersonalReadPlan $plan,
        array $missing,
        array $readyRuns,
        array $readyRoots,
        array $follows,
        array $marks,
        PublicationReadScope $scope,
        CalendarPageRequest $page,
    ): void {
        $runs = array_values(
            array_filter(
                $plan->runs,
                static fn(PersonalRunSource $run): bool => isset($missing[$run->collectionKey])
                    && !isset($readyRuns[$run->key]),
            ),
        );
        $runRoots = array_fill_keys(array_map(static fn(PersonalRunSource $run): string => $run->collectionKey, $runs),
            true);
        $relative = RelativeMembershipCandidates::forRead(
            $source->owner->id,
            $runs,
            $plan->context,
            $page->window->evaluation,
            $this->evaluation->relativeUnitReaders(),
        );
        $window = $page->window->evaluation;
        $groups = array_chunk(array_intersect_key($missing, $runRoots), 8, true);
        $followRoots = array_diff_key($missing, $runRoots);
        if ([] !== $followRoots) {
            array_unshift($groups, $followRoots);
        }
        foreach ($groups as $group) {
            $bounded = null === $relative ? $window : $this->discoveryWindow($page, $window);
            if ($bounded !== $window) {
                $window = $bounded;
                $relative = RelativeMembershipCandidates::forRead(
                    $source->owner->id,
                    $runs,
                    $plan->context,
                    $window,
                    $this->evaluation->relativeUnitReaders(),
                );
            }
            $runMembers = new CollectionReadMembers(
                connection: $source->connection,
                publicationAccess: $this->publicationAccess,
                calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
                relative: $relative,
            );
            $followMembers = new CollectionReadMembers(
                connection: $source->connection,
                publicationAccess: $this->publicationAccess,
                calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
                deferred: array_keys(
                    $this->nativeFollows,
                ),
                fixedWindow: $page->window->evaluation,
            );
            $runMembers->prime(array_map(strval(...), array_keys(array_intersect_key($group, $runRoots))));
            $followMembers->prime(array_map(strval(...), array_keys(array_diff_key($group, $runRoots))));
            $runMembers->expand($source->owner, $scope, bounded: true);
            $followMembers->expand($source->owner, $scope, bounded: true);
            foreach ($group as $root => $row) {
                $currentRuns = array_values(
                    array_filter(
                        $runs,
                        static fn(PersonalRunSource $run): bool => $run->collectionKey === (string) $root,
                    ),
                );
                $follow = isset($follows[$root]) && !isset($readyRoots[$root]);
                $this->root(
                    $actor,
                    $source,
                    $plan,
                    $row,
                    $currentRuns,
                    $follow,
                    $marks,
                    $scope,
                    $page,
                    isset($runRoots[$root]) ? $runMembers : $followMembers,
                );
            }
        }
    }

    /** The existing conservative relative predicate needs no source starting after the current lookahead day.
     * Evaluation and cursor binding retain the complete requested window. Reuse a bound until it tightens.
     */
    private function discoveryWindow(CalendarPageRequest $page, ReadWindow $current): ReadWindow
    {
        $date = $this->lookaheadDate($page);
        if (null === $date) {
            return $current;
        }
        $until = max((string) $date->plusDays(1), (string) $current->dateFrom->plusDays(1));
        if (strcmp($until, (string) $current->dateUntil) >= 0) {
            return $current;
        }

        return ViewerWindow::create(
            $current->dateFrom,
            CivilDate::fromString($until),
            $page->window->zone,
            $page->window->evaluation->dateFrom->daysUntil($page->window->evaluation->dateUntil),
        )->evaluation;
    }

    /** @param array<string,mixed> $root
     * @param list<PersonalRunSource> $runs
     * @param array<string,list<PersonalSelectionSource>> $marks
     */
    private function root(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        PersonalReadPlan $outer,
        array $root,
        array $runs,
        bool $follow,
        array $marks,
        PublicationReadScope $scope,
        CalendarPageRequest $page,
        CollectionReadMembers $members,
    ): void {
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            compact: true,
            sourceContext: false,
            policies: $outer->context->policies,
            streamProfile: $this->profile,
        );
        $context->bind($actor, $source->owner);
        $context->preparedMetadata([$root], [(string) $root['publisher_id']]);
        $walker = new CollectionDiscovery(
            connection: $source->connection,
            publicationAccess: $this->publicationAccess,
            compact: true,
            anchored: true,
            preloaded: $members,
        );
        $pending = [];
        foreach ($walker->fromRoot($root, $source->owner, $scope, $context) as $batch) {
            foreach ($batch as $row) {
                $path = (string) $row['placement_path'];
                if (isset($pending[$path])) {
                    throw new OperationFailed('reader.duplicate_placement_path');
                }
                $pending[$path] = $row;
                if (500 === \count($pending)) {
                    $this->batch($actor, $source, $outer, $root, $pending, $runs, $follow, $marks, $page);
                    $pending = [];
                    $context->releaseBatchMetadata();
                    $context->preparedMetadata([$root], [(string) $root['publisher_id']]);
                }
            }
        }
        if ([] !== $pending) {
            $this->batch($actor, $source, $outer, $root, $pending, $runs, $follow, $marks, $page);
        }
    }

    /** @param array<string,mixed> $root
     * @param array<string,array<string,mixed>> $leaves
     * @param list<PersonalRunSource> $runs
     * @param array<string,list<PersonalSelectionSource>> $marks
     */
    private function batch(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        PersonalReadPlan $outer,
        array $root,
        array $leaves,
        array $runs,
        bool $follow,
        array $marks,
        CalendarPageRequest $page,
    ): void {
        $key = 'p' . $root['id'];
        foreach ($leaves as $path => $row) {
            $this->pendingRoots[$key] = $root;
            $this->pendingGraphs[$key][$path] = $row;
            foreach ($runs as $run) {
                $this->pendingRuns['r' . $run->key] = $run;
            }
            if ($follow) {
                $this->pendingFollows[$key] = true;
            }
            if (500 === ++$this->pendingCount) {
                $this->flush($actor, $source, $outer, $marks, $page);
            }
        }
    }

    /** @param array<string,list<PersonalSelectionSource>> $marks */
    private function flush(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        PersonalReadPlan $outer,
        array $marks,
        CalendarPageRequest $page,
    ): void {
        if (0 === $this->pendingCount) {
            return;
        }
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            compact: true,
            sourceContext: false,
            policies: $outer->context->policies,
            streamProfile: $this->profile,
        );
        $context->bind($actor, $source->owner);
        $metadata = $this->pendingRoots;
        $choices = [];
        foreach ($this->pendingGraphs as $leaves) {
            foreach ($leaves as $row) {
                $metadata['p' . $row['id']] = $row;
                array_push($choices, ...($marks['p' . $row['id']] ?? []));
            }
        }
        $context->preparedMetadata(
            array_values($metadata),
            array_map(strval(...), array_column($metadata, 'publisher_id')),
        );
        $policy = new PersonalSourcePolicy();
        $selected = $policy->selected($choices, $this->pendingRuns, $this->pendingGraphs, $metadata, $outer->ignores);
        [$public, $whole] = $policy->publicContents(
            $this->pendingFollows,
            $this->pendingGraphs,
            $outer->ignores,
            $selected,
            $metadata,
        );
        if (null !== $this->profile) {
            $public = array_filter($public, fn(array $row): bool => $this->profile->content((string) $row['type_key']));
            $whole = array_intersect_key($whole, $public);
        }
        $plan = new PersonalReadPlan(
            $public,
            $whole,
            $selected,
            array_values($this->pendingRuns),
            $this->pendingGraphs,
            $outer->ignores,
            $context,
            $source->connection,
        );
        $this->offer($this->evaluation->page($plan, $page, retainExtra: true, memo: $this->units)[0], $context, $page);
        $this->pendingRoots = $this->pendingGraphs = $this->pendingRuns = $this->pendingFollows = [];
        $this->pendingCount = 0;
    }
}
