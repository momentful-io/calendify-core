<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\PersonalMarks;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use LogicException;

/** Current authorized finite-window metadata/favorites filter, before ordering/paging/display hydration.
 * Reuses existing Core mark admission and query batches; no second temporal reader or personal policy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CalendarPageFilters
{
    public function __construct(
        private TypeRegistry $types,
        private PublicationFilterMetadata $publicationFilterMetadata,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private PublicationAccess $publicationAccess,
        private PublicationReadRows $publicationReadRowsForCompact,
        private PersonalSourceQueries $personalSourceQueries,
        private RoleGrants $roleGrants,
        private string $locale = 'en',
    ) {}

    /** @return array{list<TemporalOccurrence>,array<string,mixed>,?string} */
    public function apply(
        CalendarReadSnapshot $snapshot,
        OccurrenceFilters $filters,
        ViewerWindow $window,
        ?CollectionPeriod $period = null,
    ): array {
        $temporal = $filters->temporal;
        $now = $snapshot->referenceTime();
        if ('auto' === $temporal) {
            $temporal = $period?->activeAt($now, $window->zone->getName()) ? 'not_past' : 'all';
            $snapshot->context->append('temporal-policy', [$temporal]);
        }
        if (!$filters->requiresSelection()) {
            return [$snapshot->occurrences, [], $temporal];
        }
        if (null !== $snapshot->selectedPage) {
            throw new LogicException('reader.filters_require_complete_candidates');
        }
        $candidates = [];
        foreach ($snapshot->occurrences as $item) {
            if ('starts' === $filters->dateMode
                ? $window->containsStart($item->time)
                : $window->contains(
                    $item->time,
                )) {
                $candidates[] = $item;
            }
        }
        [$items, $options] = $this->selectMetadata($snapshot, $filters, $candidates);
        $items = $this->selectTime($snapshot, $items, $temporal, $window);
        if ($filters->favoritesOnly) {
            $items = $this->favorites($items, $snapshot);
        }

        return [$items, $options, $temporal];
    }

    /** @param list<TemporalOccurrence> $candidates
     * @return array{list<TemporalOccurrence>,array<string,mixed>}
     */
    private function selectMetadata(
        CalendarReadSnapshot $snapshot,
        OccurrenceFilters $filters,
        array $candidates,
    ): array {
        if (!$filters->needsMetadata()) {
            return [$candidates, []];
        }
        $rows = $this->metadata($snapshot, $candidates, $filters);
        $items = [];
        foreach ($candidates as $item) {
            $row = $rows[$item->target->publication->bytes()] ?? throw new LogicException(
                'reader.missing_filter_metadata',
            );
            $this->requireSessionFields($row, $filters);
            if ($this->matches($row, $filters)) {
                $items[] = $item;
            }
        }

        return [$items, $filters->options ? $this->options($rows) : []];
    }

    /** @param list<TemporalOccurrence> $items
     * @return array<string,array<string,mixed>>
     */
    private function metadata(CalendarReadSnapshot $snapshot, array $items, OccurrenceFilters $filters): array
    {
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$item->target->publication->bytes()] = $item->target->publication;
        }
        $rows = [];
        $queries = $this->publicationFilterMetadata;
        foreach (array_chunk($wanted, 100, true) as $batch) {
            $snapshot->context->prepareMetadata(array_values($batch));
            $keys = [];
            foreach ($batch as $uuid => $id) {
                $keys[(string) $snapshot->context->metadata($id)['id']] = $uuid;
            }
            $ids = array_map('strval', array_keys($keys));
            $categories = $filters->options || [] !== $filters->categories
                ? ($this->publicationCategoryQueries)->forPublications(
                    array_map($snapshot->context->metadata(...), array_values($batch)),
                ) : [];
            foreach ($queries->metadata($ids) as $row) {
                $row['room'] = null === $row['room_uuid']
                    ? null
                    : (string) Identity::fromBytes(
                        (string) $row['room_uuid'],
                    );
                $row['language'] = null === $row['spoken_locale'] ? null : strtolower((string) $row['spoken_locale']);
                $row['categories'] = $this->categoryLabels(
                    $categories[(string) $row['id']] ?? [],
                    $snapshot,
                    (string) $row['id'],
                );
                $rows[$keys[(string) $row['id']]] = $row;
                $snapshot->context->append(
                    'filter-metadata',
                    [
                        (string) $row['id'],
                        $row['track'],
                        $row['format'],
                        $row['room'],
                        $row['room_label'],
                        $row['language'],
                    ],
                );
            }
        }

        return $rows;
    }

    /** @param list<Category> $categories
     * @return array<string,string> Localized current choices with strict-page dependencies
     */
    private function categoryLabels(array $categories, CalendarReadSnapshot $snapshot, string $owner): array
    {
        $labels = [];
        foreach ($categories as $category) {
            $labels[(string) $category->id] = $category->details->labelFor($this->locale);
            $snapshot->context->append(
                'filter-category',
                [$owner, (string) $category->id, $category->version, $labels[(string) $category->id]],
            );
        }

        return $labels;
    }

    /** @param array<string,mixed> $row */
    private function requireSessionFields(array $row, OccurrenceFilters $filters): void
    {
        if (SessionType::KEY !== $row['type_key']
            || (!$filters->options && [] === $filters->tracks
                && [] === $filters->formats)) {
            return;
        }
        $definition = $this->types->definition(SessionType::KEY);
        if ('urn:calendify:payload:content-session:1' !== $definition->payloadSchema
            || $row['payload_schema'] !== $definition->payloadSchema) {
            throw new OperationFailed(
                'type.unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    /** @param array<string,mixed> $row */
    private function matches(array $row, OccurrenceFilters $filters): bool
    {
        foreach (
            [
                [$row['track'], $filters->tracks],
                [$row['format'], $filters->formats],
                [$row['room'], $filters->rooms],
                [$row['language'], $filters->languages],
                [$row['room'], $filters->locations],
            ] as [$actual, $values]
        ) {
            if ([] !== $values && !\in_array($actual, $values, true)) {
                return false;
            }
        }

        return [] === $filters->categories
            || [] !== array_intersect(
                array_keys($row['categories']),
                $filters->categories,
            );
    }

    /** @param array<string,array<string,mixed>> $rows
     * @return array<string,mixed> choices come from the complete authorized window, not the selected page
     */
    private function options(array $rows): array
    {
        $options = ['tracks' => [], 'formats' => [], 'rooms' => [], 'languages' => [], 'categories' => []];
        foreach ($rows as $row) {
            foreach (['track' => 'tracks', 'format' => 'formats', 'language' => 'languages'] as $field => $key) {
                if (null !== $row[$field] && '' !== $row[$field]) {
                    $options[$key][(string) $row[$field]] = (string) $row[$field];
                }
            }
            if (null !== $row['room']) {
                $options['rooms'][(string) $row['room']] = [
                    'id' => (string) $row['room'],
                    'label' => (string) $row['room_label'],
                ];
            }
            foreach ($row['categories'] as $id => $label) {
                $options['categories'][$id] = ['id' => $id, 'label' => $label];
            }
        }
        foreach (['tracks', 'formats', 'languages'] as $key) {
            sort($options[$key], \SORT_STRING);
        }
        foreach (['rooms', 'categories'] as $key) {
            uasort(
                $options[$key],
                static fn(array $left, array $right): int => [$left['label'], $left['id']]
                    <=> [$right['label'], $right['id']],
            );
            $options[$key] = array_values($options[$key]);
        }
        $options['locations'] = $options['rooms'];

        return $options;
    }

    /** @param list<TemporalOccurrence> $candidates
     * @return list<TemporalOccurrence>
     */
    private function selectTime(
        CalendarReadSnapshot $snapshot,
        array $candidates,
        ?string $temporal,
        ViewerWindow $window,
    ): array {
        if (null === $temporal || 'all' === $temporal) {
            return $candidates;
        }
        $items = [];
        $now = $snapshot->referenceTime();
        foreach ($candidates as $item) {
            $state = $item->time->stateAt($now, $window->zone->getName());
            $matches = match ($temporal) {
                'not_past' => 'past' !== $state,
                'past' => 'past' === $state,
                'live' => 'live' === $state,
                default => throw new LogicException('reader.invalid_filter'),
            };
            $snapshot->context->append('temporal-selection', [$item->target->key(), $matches]);
            if ($matches) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @param list<TemporalOccurrence> $items
     * @return list<TemporalOccurrence>
     */
    private function favorites(array $items, CalendarReadSnapshot $snapshot): array
    {
        $account = $snapshot->context->authority() ?? throw new AuthorizationDenied(null, 'selection.personal');
        if ([] === $items) {
            PersonalMarks::currentStates(
                account: $account,
                targets: [],
                publicationAccess: $this->publicationAccess,
                publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
                personalSourceQueries: $this->personalSourceQueries,
                roleGrants: $this->roleGrants,
            );
        }
        $result = [];
        foreach (array_chunk($items, 100) as $batch) {
            $states = PersonalMarks::currentStates(
                account: $account,
                targets: array_map(
                    static fn(TemporalOccurrence $item) => $item->target,
                    $batch,
                ),
                publicationAccess: $this->publicationAccess,
                publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
                personalSourceQueries: $this->personalSourceQueries,
                roleGrants: $this->roleGrants,
            );
            foreach ($batch as $item) {
                $state = $states[$item->target->key()];
                $snapshot->context->append(
                    'filter-favorite',
                    [$item->target->key(), $state->favorite, $state->publicationFavorite],
                );
                if ($state->favorite || $state->publicationFavorite) {
                    $result[] = $item;
                }
            }
        }

        return $result;
    }

    /** History has already selected completed times; metadata/mark semantics stay the same.
     * @return array{list<TemporalOccurrence>,array<string,mixed>}
     */
    public function history(CalendarReadSnapshot $snapshot, OccurrenceFilters $filters): array
    {
        [$items, $options] = $this->selectMetadata($snapshot, $filters, $snapshot->occurrences);
        if ($filters->favoritesOnly) {
            $items = $this->favorites($items, $snapshot);
        }

        return [$items, $options];
    }
}
