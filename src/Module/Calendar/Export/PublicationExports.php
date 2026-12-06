<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Export;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Configuration\ExportPolicy;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\PublicationExportsInterface;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\ExportEvent;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\CalendarTexts;
use Calendify\Core\Module\Calendar\Page\ExportSelection;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Read\CalendarReadSource;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Importing\Persistence\IdentityQueries;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Personal\Read\PersonalOccurrences;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Publishing\Persistence\LocationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Shared\Text\PublicationTexts;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use LogicException;
use Symfony\Component\Uid\Uuid;

/** Capture complete authorized output through the shared source admission, then format the result.
 * Concrete collaborators are the existing shared read/definition/hydration pipeline, not new policy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PublicationExports implements PublicationExportsInterface
{
    public function __construct(
        private SeriesDefinitions $seriesDefinitions,
        private CalendarReadSource $source,
        private TypeRegistry $types,
        private RuleRegistry $rules,
        private PublicationFormatter $formatter,
        private OperationAvailability $operationAvailability,
        private ReadPolicy $readPolicy,
        private PublicationQueries $publicationQueries,
        private TextQueries $textQueries,
        private InstallationGuard $installationGuard,
        private IdentityQueries $identityQueries,
        private CalendarTexts $calendarTexts,
        private LocationQueries $locationQueries,
        private RuleQueries $ruleQueries,
        private PublicationReadRows $publicationReadRowsForCompactForIncludeModified,
        private PublicationAccess $publicationAccess,
        private PublicationFilterMetadata $publicationFilterMetadata,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private PublicationReadRows $publicationReadRowsForCompact,
        private SelectionQueries $selectionQueries,
        private TitleDocumentQueries $titleDocumentQueries,
        private PersonalSourceQueries $personalSourceQueries,
        private RoleGrants $roleGrants,
        private ?CalendarReadSource $contentSource = null,
        private ?PersonalOccurrences $personalSource = null,
        private ?Closure $readGuard = null,
        private ExportPolicy $policy = new ExportPolicy(),
    ) {}

    /** Recheck Core credentials in the successful source read through guarded formatting.
     * Ordinary source reads remain autocommit; this guard does not hold a database snapshot/lock.
     */
    public function guarded(Closure $guard): self
    {
        return new self(
            seriesDefinitions: $this->seriesDefinitions,
            source: $this->source,
            types: $this->types,
            rules: $this->rules,
            formatter: $this->formatter,
            operationAvailability: $this->operationAvailability,
            readPolicy: $this->readPolicy,
            publicationQueries: $this->publicationQueries,
            textQueries: $this->textQueries,
            installationGuard: $this->installationGuard,
            identityQueries: $this->identityQueries,
            calendarTexts: $this->calendarTexts,
            locationQueries: $this->locationQueries,
            ruleQueries: $this->ruleQueries,
            publicationReadRowsForCompactForIncludeModified: $this->publicationReadRowsForCompactForIncludeModified,
            publicationAccess: $this->publicationAccess,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            selectionQueries: $this->selectionQueries,
            titleDocumentQueries: $this->titleDocumentQueries,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
            contentSource: $this->contentSource,
            personalSource: $this->personalSource,
            readGuard: $guard,
            policy: $this->policy,
        );
    }

    public function exportCollection(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication {
        return $this->readUsing($this->source, $actor, $collection, $query, $format);
    }

    private function readUsing(
        CalendarReadSource $source,
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication {
        $this->window($query, $format, ReadWindow::MAX_DAYS);
        $scope = $source->exportScope(
            $actor,
            $collection,
            $query->timezone,
            $query->collectionWindow,
            $query->rollingExport,
            $this->readGuard,
        );
        $requested = $query;
        $guard = fn() => $this->assertScope(
            $scope,
            $source->exportScope(
                $actor,
                $collection,
                $requested->timezone,
                $requested->collectionWindow,
                $requested->rollingExport,
                $this->readGuard,
            ),
        );
        $query = $this->scopeQuery($query, $scope, $format);
        $window = $this->window($query, $format, ReadWindow::MAX_DAYS);
        $selection = new ExportSelection(
            types: $this->types,
            query: $query,
            window: $window,
            format: $format,
            policy: $this->policy,
            type: $scope['type'],
            operationAvailability: $this->operationAvailability,
            readPolicy: $this->readPolicy,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationAccess: $this->publicationAccess,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            selectionQueries: $this->selectionQueries,
            textQueries: $this->textQueries,
            titleDocumentQueries: $this->titleDocumentQueries,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
        );

        try {
            $captured = $source->display(
                $actor,
                fn(): AuthorizedExportSnapshot|FormattedPublication
                    => $source->consume(
                        $actor,
                        $collection,
                        $window->evaluation,
                        fn(CalendarReadSnapshot $snapshot): AuthorizedExportSnapshot
                        |FormattedPublication
                            => $this->capture(
                                $snapshot,
                                $collection,
                                $query,
                                $window,
                                $format,
                                $selection,
                            ),
                        page: new CalendarPageRequest(
                            $window, null, 100, completeWindow: true, now: $scope['now'],
                            exportProjection: true, exportSelection: $selection, readGuard: $guard,
                        ),
                    ),
            );

            return $captured instanceof AuthorizedExportSnapshot ? $this->formatter->format($captured, $format)
                : $captured;
        } catch (DomainException $failure) {
            if ('time.anchor_required' === $failure->getMessage()) {
                throw new OperationFailed(
                    'export.personal_anchor_required',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            throw $failure;
        }
    }

    private function window(OccurrenceQuery $query, string $format, int $maxDays): ViewerWindow
    {
        if (null !== $query->after || 'auto' === $query->filters->temporal
            || !isset($this->formatter->formats()[$format])) {
            throw new InvalidInput('export.invalid_request');
        }

        return ViewerWindow::create(
            CivilDate::fromString($query->dateFrom),
            CivilDate::fromString($query->dateUntil),
            (new LocalTimeResolver())->timezone($query->timezone),
            $maxDays,
        );
    }

    /** @param array{type:string,bounds:array{string,string}|null,kind:string,now:DateTimeImmutable} $expected
     * @param array{type:string,bounds:array{string,string}|null,kind:string,now:DateTimeImmutable} $current
     */
    private function assertScope(array $expected, array $current): void
    {
        if ([$expected['type'], $expected['bounds']] !== [$current['type'], $current['bounds']]) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
    }

    /** @param array{kind:string,type:string,bounds:array{string,string}|null,now:DateTimeImmutable} $scope */
    private function scopeQuery(
        OccurrenceQuery $query,
        array $scope,
        string $format,
        bool $personal = false,
    ): OccurrenceQuery {
        $complete = $query->collectionWindow
            || ($query->rollingExport
                && ($personal
                    || ScheduleType::KEY === $scope['type']));
        if ($complete) {
            [$from, $until] = $scope['bounds'] ?? throw new OperationFailed(
                'export.scope_bounds_required',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'export.scope_bounds_required',
            );

            return new OccurrenceQuery(
                $from,
                $until,
                $query->timezone,
                $query->locale,
                filters: $query->filters,
                text: $query->text,
                sort: $query->sort,
                representation: $query->representation,
            );
        }

        return $this->policy->window($query, $scope['now'], $format);
    }

    private function capture(
        CalendarReadSnapshot $snapshot,
        Identity $root,
        OccurrenceQuery $query,
        ViewerWindow $window,
        string $format,
        ExportSelection $selection,
        ?PersonalReadPlan $plan = null,
        ?Identity $run = null,
    ): AuthorizedExportSnapshot|FormattedPublication {
        $this->readGuard?->__invoke();
        if (!$selection->hasOffered()) {
            $selection->offer($snapshot, $snapshot->selectedPage[0] ?? $snapshot->occurrences);
        }
        $ordered = $selection->items();
        $agenda = null !== $plan && null === $run;
        $title = $agenda ? 'Favorite sessions' : $this->title($snapshot, $root, $query->locale);
        $events = $this->projectEvents($snapshot, $ordered, $query->locale, $window, $plan);
        $updated = null;
        if (!$agenda) {
            $metadata = $this->publicationQueries
                ->readMetadata([$root->bytes()], false, null !== $snapshot->context->authority());
            $updated = new DateTimeImmutable(
                (string) ($metadata[0]['updated_at'] ?? throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                )), new DateTimeZone('UTC'),
            );
        }
        $kind = null === $plan ? (string) $snapshot->context->metadata($root)['kind']
            : ($agenda ? 'agenda' : 'programme_run');
        $output = new AuthorizedExportSnapshot(
            $run ?? $root, $title, $query->dateFrom, $query->dateUntil,
            $window->zone->getName(), $query->locale, $snapshot->referenceTime(), $events, $updated, $kind,
        );

        return null === $this->readGuard ? $output : $this->formatter->format($output, $format);
    }

    private function title(CalendarReadSnapshot $snapshot, Identity $root, string $locale): string
    {
        $snapshot->context->prepareMetadata([$root]);
        $owner = $snapshot->context->metadata($root);
        $texts = $this->textQueries->titles([$owner], $locale);
        [$fields] = (new PublicationTexts())->select(
            $texts['p' . $owner['id']] ?? [],
            $locale,
            (string) $owner['default_locale'],
        );

        return $fields['title'] ?? '';
    }

    /** @param list<TemporalOccurrence> $ordered
     * @return list<ExportEvent>
     */
    private function projectEvents(
        CalendarReadSnapshot $snapshot,
        array $ordered,
        string $locale,
        ViewerWindow $window,
        ?PersonalReadPlan $plan,
    ): array {
        if ($snapshot->fixedOriginals && null === $plan) {
            return $this->fixedEvents($snapshot, $ordered, $locale);
        }
        $snapshot->context->prepareMetadata(
            array_map(static fn(TemporalOccurrence $item): Identity => $item->target->publication, $ordered),
        );
        $owners = $this->owners($snapshot, $ordered);
        $byPublication = [];
        foreach ($ordered as $position => $item) {
            $byPublication[(string) $item->target->publication][$position] = $item;
        }
        $timeVersion = $this->installationGuard->checkTemporal();

        return $this->seriesEvents($snapshot, $owners, $byPublication, $window, $timeVersion, $locale, $plan);
    }

    /** Only a fully direct, override-free built-in fixed source supplies retained current metadata.
     * Export its final fields directly, without allocating calendar display DTOs or rebuilding provider snapshots.
     *
     * @param list<TemporalOccurrence> $items
     *
     * @return list<ExportEvent>
     */
    private function fixedEvents(CalendarReadSnapshot $snapshot, array $items, string $locale): array
    {
        $this->installationGuard->checkTemporal();
        $owners = $byOwner = [];
        foreach ($items as $position => $item) {
            $row = $snapshot->context->metadata($item->target->publication);
            $key = 'p' . $row['id'];
            $owners[$key] = $row;
            $byOwner[$key][$position] = $item;
        }
        $events = [];
        foreach (array_chunk(array_values($owners), 500) as $batch) {
            $events += $this->fixedBatch(batch: $batch, byOwner: $byOwner, locale: $locale);
        }
        ksort($events, \SORT_NUMERIC);

        return array_values($events);
    }

    /** Project one bounded batch using only authorized export fields.
     * @param list<array<string,mixed>> $batch
     * @param array<string,array<int,TemporalOccurrence>> $byOwner
     *
     * @return array<int,ExportEvent> Events keyed by their global selected order
     */
    private function fixedBatch(array $batch, array $byOwner, string $locale): array
    {
        $events = [];
        $texts = $this->calendarTexts->load($batch, $locale, includeBody: false);
        $locations = $this->locationQueries->labelsForContents($batch);
        $eventPlaces = $this->types->supportsPayloadSchema(EventType::KEY, 'urn:calendify:payload:content-event:1')
            ? ($this->locationQueries)->eventPlaces(
                array_values(array_filter($batch, static fn(array $row): bool => EventType::KEY === $row['type_key']),
                ),
            ) : [];
        $uids = $this->identityQueries->feedUids(array_column($batch, 'id'));
        $imported = array_values(array_filter($batch, static fn(array $owner): bool => isset($uids['p' . $owner['id']])),
        );
        $counts = $this->ruleQueries->counts(array_column($imported, 'id'));
        foreach ($batch as $owner) {
            $key = 'p' . $owner['id'];
            if (isset($uids[$key]) && 1 !== ($counts[$key] ?? 0)) {
                throw new OperationFailed(
                    'export.ambiguous_imported_uid',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            [$fields] = (new PublicationTexts())->select(
                $texts[$key] ?? [],
                $locale,
                (string) $owner['default_locale'],
                [],
            );
            $updated = new DateTimeImmutable((string) $owner['updated_at'], new DateTimeZone('UTC'));
            $location = $this->location(
                $locations[(string) $owner['id']] ?? null,
                $eventPlaces[(string) $owner['id']] ?? [],
            );
            foreach ($byOwner[$key] as $position => $item) {
                // SelectionTarget guarantees a series for a key and no path without a run.
                if (null !== $item->target->run || 'unit' !== $item->target->originalKey) {
                    throw new OperationFailed(
                        'evaluation.context_changed',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                $events[$position] = new ExportEvent(
                    $item->target,
                    $item->time,
                    $item->time,
                    $uids[$key] ?? (string) $item->target->series . '@calendify',
                    $fields['title'] ?? '',
                    $fields['summary'],
                    null === $owner['event_status'] ? null : (string) $owner['event_status'],
                    $location,
                    false,
                    null !== $this->types->find((string) $owner['type_key']),
                    $updated,
                );
            }
        }

        return $events;
    }

    /** Plain export caption; preserve the event URL for its public detail page.
     * @param array{locationType?:?string,virtualLocationName?:?string,virtualLocationUrl?:?string} $place
     */
    private function location(?string $physical, array $place): ?string
    {
        $present = static fn(?string $value): bool => null !== $value && '' !== $value;
        $virtual = implode(
            ' ',
            array_filter([$place['virtualLocationName'] ?? null, $place['virtualLocationUrl'] ?? null], $present),
        );
        $combined = implode(' · ', array_filter([$physical, $virtual], $present));

        return match ($place['locationType'] ?? 'physical') {
            'virtual' => '' === $virtual ? null : $virtual,
            'physicalAndVirtual' => '' === $combined ? null : $combined,
            default => $physical,
        };
    }

    /** @param list<TemporalOccurrence> $items
     * @return array<string,array<string,mixed>>
     */
    private function owners(CalendarReadSnapshot $snapshot, array $items): array
    {
        $owners = [];
        foreach ($items as $item) {
            $row = $snapshot->context->metadata($item->target->publication);
            $owners['p' . $row['id']] = $row;
        }
        // Display metadata intentionally omits access-version fields. These already admitted,
        // owners have internal keys: reuse their narrow current metadata loader directly.
        $current = [];
        foreach (array_chunk(array_map(strval(...), array_column($owners, 'id')), 500) as $batch) {
            foreach (($this->publicationReadRowsForCompactForIncludeModified)->load($batch) as $row) {
                $current['p' . $row['id']] = $row + $owners['p' . $row['id']];
            }
        }
        if (\count($current) !== \count($owners)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $owners = $current;

        return $owners;
    }

    /** Canonical provider path for recurrence, exceptions, anchored/personal and general sources.
     * @param array<string,array<string,mixed>> $owners
     * @param array<string,array<int,TemporalOccurrence>> $byPublication
     *
     * @return list<ExportEvent>
     */
    private function seriesEvents(
        CalendarReadSnapshot $snapshot,
        array $owners,
        array $byPublication,
        ViewerWindow $window,
        string $timeVersion,
        string $locale,
        ?PersonalReadPlan $plan,
    ): array {
        $definitions = new BulkSeriesDefinitions(
            connection: $snapshot->connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
            temporalOnly: !($snapshot->context->policies?->checks->source() ?? true),
        );

        $events = [];
        foreach (array_chunk(array_values($owners), 500) as $ownerBatch) {
            $rules = $counts = [];
            $uids = $this->identityQueries->feedUids(array_column($ownerBatch, 'id'));
            foreach (
                $definitions->batches(
                    $ownerBatch,
                    $timeVersion,
                    $window->evaluation,
                    absoluteOnly: null === $plan,
                ) as $batch
            ) {
                foreach ($batch as $definition) {
                    $rules[(string) $definition->rule->series] = $definition;
                    $counts['p' . $definition->contentKey] = ($counts['p' . $definition->contentKey] ?? 0) + 1;
                }
            }
            $display = $this->exportData(
                owners: $ownerBatch,
                byPublication: $byPublication,
                definitions: $rules,
                locale: $locale,
            );
            foreach ($ownerBatch as $owner) {
                $updated = new DateTimeImmutable((string) $owner['updated_at'], new DateTimeZone('UTC'));
                foreach (
                    $byPublication[(string) Identity::fromBytes(
                        (string) $owner['public_uuid'],
                    )] as $position => $item
                ) {
                    $definition = $rules[(string) $item->target->series] ?? throw new OperationFailed(
                        'evaluation.context_changed',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                    $uid = $uids['p' . $definition->contentKey] ?? (string) $item->target->series . '@calendify';
                    if (isset($uids['p' . $definition->contentKey]) && 1 !== $counts['p' . $definition->contentKey]) {
                        throw new OperationFailed(
                            'export.ambiguous_imported_uid',
                            failureKind: FailureKind::Unavailable,
                            failureCode: 'capability.unavailable',
                        );
                    }
                    $events[$position] = $this->event(
                        $item,
                        $definition,
                        $uid,
                        $updated,
                        $this->exportDisplay($owner, $item, $display, $locale),
                        $plan,
                    );
                }
            }
        }
        ksort($events, \SORT_NUMERIC);

        return array_values($events);
    }

    /** @param list<array<string,mixed>> $owners
     * @param array<string,array<int,TemporalOccurrence>> $byPublication
     * @param array<string,SeriesSnapshot> $definitions Current independently captured common exceptions include display-only patches
     *
     * @return array{array<string,array<string,array<string,mixed>>>,array<string,array<string,array<string,string|null>|null>>,array<string,string>,array<string,array{locationType:string,virtualLocationName:?string,virtualLocationUrl:?string}>}
     */
    private function exportData(array $owners, array $byPublication, array $definitions, string $locale): array
    {
        $loader = $this->calendarTexts;
        $texts = $loader->load($owners, $locale, includeBody: false);
        $items = [];
        foreach ($owners as $owner) {
            foreach ($byPublication[(string) Identity::fromBytes((string) $owner['public_uuid'])] as $item) {
                if ([] !== ($definitions[(string) $item->target->series]->exceptions ?? [])) {
                    $items[] = $item;
                }
            }
        }
        $overrides = [];
        foreach (array_chunk($items, 100) as $batch) {
            $overrides += $loader->overrides($batch, $owners, false);
        }
        $locations = $this->locationQueries;
        $labels = $locations->labelsForContents($owners);
        $places = $this->types->supportsPayloadSchema(EventType::KEY, 'urn:calendify:payload:content-event:1')
            ? $locations->eventPlaces(
                array_values(
                    array_filter(
                        $owners,
                        static fn(array $row): bool => EventType::KEY === $row['type_key'],
                    ),
                ),
            ) : [];

        return [$texts, $overrides, $labels, $places];
    }

    /** @param array{title:string,summary:?string,status:?string,location:?string,available:bool} $display */
    private function event(
        TemporalOccurrence $item,
        SeriesSnapshot $definition,
        string $uid,
        DateTimeImmutable $updated,
        array $display,
        ?PersonalReadPlan $plan,
    ): ExportEvent {
        $anchor = $this->anchor($item, $plan);
        if (null !== $anchor) {
            $uid = 'personal-' . hash(
                'sha256',
                json_encode([(string) $item->target->run, (string) $anchor->path, $uid], \JSON_THROW_ON_ERROR),
            ) . '@calendify';
        }
        $key = $item->target->originalKey ?? throw new LogicException('export.occurrence_required');
        $original = $this->original($item, $definition, $anchor, $key);
        $recurring = null !== $definition->rule->fields['rrule'];
        if (null === $original) {
            if (!array_any(
                $definition->exceptions,
                static fn(OccurrenceException $exception): bool => $key === $exception->originalKey
                    && 'include' === $exception->action
                    && null !== $exception->replacement,
            )) {
                throw new OperationFailed(
                    'export.original_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            // An authored additional appointment has no provider original/recurrence-id.
            $uid = 'included-' . hash('sha256', json_encode([$uid, $key], \JSON_THROW_ON_ERROR)) . '@calendify';
            $original = $item->time;
            $recurring = false;
        }

        return new ExportEvent(
            $item->target, $item->time, $original, $uid, $display['title'], $display['summary'],
            $display['status'], $display['location'], $recurring, $display['available'], $updated,
        );
    }

    private function anchor(TemporalOccurrence $item, ?PersonalReadPlan $plan): ?RuleAnchor
    {
        if (null === $item->target->run) {
            return null;
        }
        foreach ($plan->runs ?? [] as $run) {
            if ((string) $run->id === (string) $item->target->run) {
                $path = $item->target->path ?? throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
                $leaf = $plan->graphs['p' . $run->collectionKey][(string) $path] ?? throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );

                return new RuleAnchor(
                    $run->id,
                    $run->collection,
                    $run->anchor,
                    $run->timezone,
                    $path,
                    (int) $leaf['composed_days'],
                    (int) $leaf['composed_seconds'],
                );
            }
        }
        throw new OperationFailed(
            'evaluation.context_changed',
            failureKind: FailureKind::Incomplete,
            failureCode: 'evaluation.incomplete',
        );
    }

    /** The canonical provider already produced unchanged originals. Only common replacements need a separate original lookup. */
    private function original(
        TemporalOccurrence $item,
        SeriesSnapshot $definition,
        ?RuleAnchor $anchor,
        string $key,
    ): ?OccurrenceTime {
        $replaced = array_any(
            $definition->exceptions,
            static fn(OccurrenceException $exception): bool => $key === $exception->originalKey
                && null !== $exception->replacement,
        );
        if (!$replaced) {
            return $item->time;
        }

        return $this->rules->require($definition->rule->provider)->original($definition->rule->anchored($anchor), $key);
    }

    /** @param array<string,mixed> $owner
     * @param array{array<string,array<string,array<string,mixed>>>,array<string,array<string,array<string,string|null>|null>>,array<string,string>,array<string,array{locationType:string,virtualLocationName:?string,virtualLocationUrl:?string}>} $data
     *
     * @return array{title:string,summary:?string,status:?string,location:?string,available:bool}
     */
    private function exportDisplay(array $owner, TemporalOccurrence $item, array $data, string $locale): array
    {
        [$texts, $overrides, $locations, $places] = $data;
        [$fields] = (new PublicationTexts())->select(
            $texts['p' . $owner['id']] ?? [],
            $locale,
            (string) $owner['default_locale'],
            $overrides[bin2hex($item->target->digest())] ?? [],
        );

        return [
            'title' => $fields['title'] ?? '',
            'summary' => $fields['summary'],
            'status' => null === $owner['event_status'] ? null : (string) $owner['event_status'],
            'location' => $this->location(
                $locations[(string) $owner['id']] ?? null,
                $places[(string) $owner['id']] ?? [],
            ),
            'available' => null !== $this->types->find((string) $owner['type_key']),
        ];
    }

    public function exportEntry(
        ?AuthenticatedAccount $actor,
        Identity $entry,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication {
        return $this->readUsing(
            $this->contentSource ?? throw new OperationFailed(
                'export.content_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            ),
            $actor,
            $entry,
            $query,
            $format,
        );
    }

    public function exportProgrammeRun(
        AuthenticatedAccount $actor,
        Identity $run,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication {
        return $this->personal($actor, $query, $format, $run);
    }

    private function personal(
        AuthenticatedAccount $actor,
        OccurrenceQuery $query,
        string $format,
        ?Identity $run = null,
        ?Identity $context = null,
    ): FormattedPublication {
        $this->window($query, $format, ReadWindow::MAX_DAYS);
        $source = $this->personalSource ?? throw new OperationFailed(
            'export.personal_unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );
        if ('' !== $query->text) {
            $source = $source->forSearch();
        }
        $scope = $source->exportScope(
            $actor,
            $run,
            $context,
            $this->rules,
            $query->collectionWindow || $query->rollingExport,
            $query->timezone,
            $this->readGuard,
        );
        $requested = $query;
        $guard = fn() => $this->assertScope(
            $scope,
            $source->exportScope(
                $actor,
                $run,
                $context,
                $this->rules,
                $requested->collectionWindow || $requested->rollingExport,
                $requested->timezone,
                $this->readGuard,
            ),
        );
        $query = $this->scopeQuery($query, $scope, $format, null !== $run || null !== $context);
        $window = $this->window($query, $format, ReadWindow::MAX_DAYS);
        $selection = new ExportSelection(
            types: $this->types,
            query: $query,
            window: $window,
            format: $format,
            policy: $this->policy,
            type: $scope['type'],
            operationAvailability: $this->operationAvailability,
            readPolicy: $this->readPolicy,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationAccess: $this->publicationAccess,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            selectionQueries: $this->selectionQueries,
            textQueries: $this->textQueries,
            titleDocumentQueries: $this->titleDocumentQueries,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
        );
        $page = $this->request($window, $scope['now'], $selection, $guard, null === $run);
        if (null === $run) {
            $source = $source->favoriteSessions();
        }

        $captured = $source->consume(
            $actor,
            $window->evaluation,
            function (CalendarReadSnapshot $snapshot, array $runs, PersonalReadPlan $plan) use (
                $actor,
                $run,
                $query,
                $window,
                $format,
                $context,
                $selection,
            ): AuthorizedExportSnapshot|FormattedPublication {
                $agenda = null === $context
                    ? $actor->id
                    : Identity::fromString(
                        (string) Uuid::v5(Uuid::fromString((string) $actor->id), 'calendify.agenda/1/' . $context),
                    );
                $root = null === $run
                    ? $agenda
                    : ($runs[0]->collection ?? throw new AuthorizationDenied(
                        $snapshot->context->authority(), 'programme.read', $run, 'resource.not_found',
                    ));

                return $this->capture($snapshot, $root, $query, $window, $format, $selection, $plan, $run);
            },
            page: $page,
            run: $run,
            context: $context,
        );

        return $captured instanceof AuthorizedExportSnapshot ? $this->formatter->format($captured, $format) : $captured;
    }

    /** A complete run also needs current path offsets for original ICS identities. */
    private function request(
        ViewerWindow $window,
        DateTimeImmutable $now,
        ExportSelection $selection,
        Closure $guard,
        bool $allowPrefix,
    ): CalendarPageRequest {
        $limit = $selection->simpleLimit();
        $prefix = $allowPrefix && null !== $limit && $limit < PHP_INT_MAX - 2;

        return new CalendarPageRequest(
            $window, null, $prefix ? $limit + 1 : 100,
            completeWindow: !$prefix, now: $now, exportProjection: true, exportSelection: $selection, readGuard: $guard,
        );
    }

    public function exportFavoriteSessions(
        AuthenticatedAccount $actor,
        OccurrenceQuery $query,
        string $format,
        ?Identity $context = null,
    ): FormattedPublication {
        return $this->personal($actor, $query, $format, context: $context);
    }
}
