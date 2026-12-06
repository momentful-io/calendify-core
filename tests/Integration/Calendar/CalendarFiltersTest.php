<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Actual authored schedule/session/room/favorite state through Core, never synthetic selection inserts. */
final class CalendarFiltersTest extends TestCase
{
    private PublicationScenario $s;
    private CoreFactory $factory;
    private Identity $schedule;
    private Identity $room;
    /** @var list<Identity> */
    private array $sessions;
    private AuthenticatedAccount $reader;

    public function testAllCriteriaApplyBeforePagingAndOptionsExcludePrivateCandidates(): void
    {
        $reader = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $filters = new OccurrenceFilters(['Community'], ['Talk'], [(string) $this->room], ['EN'], options: true);
        $page = $reader->read(null, $this->schedule, $this->query($filters));
        self::assertCount(1, $page->items);
        self::assertSame((string) $this->sessions[1], (string) $page->items[0]->target->publication);
        self::assertNull($page->nextCursor);
        self::assertSame(['Community', 'Engineering'], $page->filterOptions['tracks']);
        self::assertSame(['Talk', 'Workshop'], $page->filterOptions['formats']);
        self::assertSame(['de', 'en'], $page->filterOptions['languages']);
        self::assertSame([['id' => (string) $this->room, 'label' => 'Public Hall']], $page->filterOptions['rooms']);
        $both = new OccurrenceFilters(['Community', 'Engineering'], options: true);
        $first = $reader->read(null, $this->schedule, $this->query($both));
        self::assertSame((string) $this->sessions[0], (string) $first->items[0]->target->publication);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read(
            null,
            $this->schedule,
            $this->query(new OccurrenceFilters(['Engineering', 'Community', 'Community'], options: true),
                $first->nextCursor),
        );
        self::assertSame((string) $this->sessions[1], (string) $second->items[0]->target->publication);
        self::assertSame([],
            $reader->read(null, $this->schedule, $this->query(new OccurrenceFilters(['No such track'])))->items);
        $this->expectExceptionMessage('cursor.restart_required');
        $reader->read(
            null,
            $this->schedule,
            $this->query(new OccurrenceFilters(['Community'], options: true), $first->nextCursor),
        );
    }

    private function query(OccurrenceFilters $filters, ?string $after = null): OccurrenceQuery
    {
        return new OccurrenceQuery(
            '2026-11-01',
            '2026-11-03',
            'Europe/Berlin',
            pageSize: 1,
            after: $after,
            filters: $filters,
        );
    }

    public function testStartingWindowExcludesOlderOngoingBeforeCollectionAndPersonalPagination(): void
    {
        $api = $this->factory->resources();
        $old = $api->find($this->s->owner, $this->sessions[0]);
        self::assertNotNull($old);
        $api->entries->update(
            $this->s->owner,
            $old->id,
            $this->s->version($old->id),
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::zoned('2026-10-31T08:00:00', '2026-11-02T18:00:00', 'Europe/Berlin'),
                series: Identity::fromString((string) $old->rules[0]['id']),
            ),
        );
        $this->factory->personalMarks()->set($this->reader, $this->schedule, 'follow', true);
        foreach ([PaginationPolicy::StrictRestart, PaginationPolicy::LiveKeyset] as $policy) {
            $reader = $this->factory->collectionOccurrences(
                str_repeat('synthetic-filter-key-', 3),
                new ReadPolicy(pagination: $policy),
            );
            $default = $reader->read(null, $this->schedule, $this->query(new OccurrenceFilters()));
            self::assertSame((string) $this->sessions[0], (string) $default->items[0]->target->publication);
            $filters = new OccurrenceFilters(dateMode: 'starts');
            $first = $reader->read(null, $this->schedule, $this->query($filters));
            self::assertSame((string) $this->sessions[1], (string) $first->items[0]->target->publication);
            self::assertNotNull($first->nextCursor);
            $last = $reader->read(null, $this->schedule, $this->query($filters, $first->nextCursor));
            self::assertSame((string) $this->sessions[2], (string) $last->items[0]->target->publication);
            self::assertNull($last->nextCursor);
            $personal = $this->factory->personalStreamReader(
                str_repeat('synthetic-filter-key-', 3),
                new ReadPolicy(pagination: $policy),
            );
            $one = $personal->read($this->reader, $this->query($filters));
            self::assertSame((string) $this->sessions[1], (string) $one->items[0]->publication->id);
            self::assertNotNull($one->nextCursor);
            $two = $personal->read($this->reader, $this->query($filters, $one->nextCursor));
            self::assertSame((string) $this->sessions[2], (string) $two->items[0]->publication->id);
            self::assertNull($two->nextCursor);
            self::assertSame(
                (string) $this->sessions[0],
                (string) $personal->read(
                    $this->reader,
                    $this->query($filters->withDateMode('overlap')),
                )->items[0]->publication->id,
            );
            try {
                $reader->read(
                    null,
                    $this->schedule,
                    $this->query($filters->withDateMode('overlap'), $first->nextCursor),
                );
                self::fail('Changed date matching reused a cursor.');
            } catch (DomainException $failure) {
                self::assertSame('cursor.restart_required', $failure->getMessage());
            }
        }
    }

    public function testDayCountsCoverCompleteReadableFilteredWindowBeforePaging(): void
    {
        $expected = [['date' => '2026-11-01', 'count' => 3], ['date' => '2026-11-02', 'count' => 0]];
        $this->factory->personalMarks()->set($this->reader, $this->schedule, 'follow', true);
        $this->factory->personalMarks()->set($this->reader, $this->sessions[1], 'like', true);
        foreach ([PaginationPolicy::StrictRestart, PaginationPolicy::LiveKeyset] as $policy) {
            $reader = $this->factory->collectionOccurrences(
                str_repeat('synthetic-filter-key-', 3),
                new ReadPolicy(pagination: $policy),
            );
            self::assertNull($reader->read(null, $this->schedule, $this->query(new OccurrenceFilters()))->dayCounts);
            $filters = new OccurrenceFilters(dayCounts: true);
            $first = $reader->read(null, $this->schedule, $this->query($filters));
            self::assertCount(1, $first->items);
            self::assertSame($expected, $first->dayCounts);
            self::assertNotNull($first->nextCursor);
            self::assertSame(
                $expected,
                $reader->read(null, $this->schedule, $this->query($filters, $first->nextCursor))->dayCounts,
            );
            $selected = $reader->read(
                null,
                $this->schedule,
                $this->query(new OccurrenceFilters(tracks: ['Community'], dayCounts: true)),
            );
            self::assertSame(2, $selected->dayCounts[0]['count'] ?? null);
            $empty = $reader->read(
                null,
                $this->schedule,
                $this->query(new OccurrenceFilters(tracks: ['No such track'], dayCounts: true)),
            );
            self::assertSame([['date' => '2026-11-01', 'count' => 0], ['date' => '2026-11-02', 'count' => 0]],
                $empty->dayCounts);
            $personal = $this->factory->personalStreamReader(
                str_repeat('synthetic-filter-key-', 3),
                new ReadPolicy(pagination: $policy),
            );
            self::assertSame($expected, $personal->read($this->reader, $this->query($filters))->dayCounts);
            $favorites = $personal->read($this->reader, $this->query($filters->withFavorites()));
            self::assertSame(1, $favorites->dayCounts[0]['count'] ?? null);
            self::assertSame((string) $this->sessions[1], (string) $favorites->items[0]->publication->id);
            try {
                $reader->read(null, $this->schedule, $this->query($filters->withDayCounts(false), $first->nextCursor));
                self::fail('Changed metadata selection reused a cursor.');
            } catch (DomainException $failure) {
                self::assertSame('cursor.restart_required', $failure->getMessage());
            }
        }
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $this->sessions[0],
            $this->s->version($this->sessions[0]),
            EntryPatch::in('en')->withVisibility('private'),
        );
        self::assertSame(
            2,
            $reader->read(null, $this->schedule, $this->query($filters))->dayCounts[0]['count'] ?? null,
        );
        self::assertSame(
            4,
            $reader->read($this->s->owner, $this->schedule, $this->query($filters))->dayCounts[0]['count'] ?? null,
        );
    }

    public function testOwnExactAndWholeFavoritesFilterBeforePagingAndStrictChangesRestart(): void
    {
        $marks = $this->factory->personalMarks();
        $view = $this->factory->resources()->find($this->reader, $this->sessions[1]);
        self::assertNotNull($view);
        $target = SelectionTarget::occurrence($view->id, Identity::fromString((string) $view->rules[0]['id']), 'unit');
        $marks->set($this->reader, $target, 'like', true);
        $marks->set($this->reader, $this->sessions[2], 'like', true);
        $reader = $this->factory->collectionOccurrences(
            str_repeat('synthetic-filter-key-', 3),
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $filters = new OccurrenceFilters(favoritesOnly: true);
        $first = $reader->read($this->reader, $this->schedule, $this->query($filters));
        self::assertSame((string) $this->sessions[1], (string) $first->items[0]->target->publication);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read($this->reader, $this->schedule, $this->query($filters, $first->nextCursor));
        self::assertSame((string) $this->sessions[2], (string) $second->items[0]->target->publication);
        $other = $this->s->accounts->active('FilterOther', 'filter-other@example.invalid');
        self::assertSame([], $reader->read($other, $this->schedule, $this->query($filters))->items);
        $stream = $this->factory
            ->personalStreamReader(str_repeat('synthetic-filter-key-', 3))->read(
                $this->reader,
                $this->query(new OccurrenceFilters(formats: ['Workshop'])),
            );
        self::assertCount(1, $stream->items);
        self::assertSame((string) $this->sessions[2], (string) $stream->items[0]->target->publication);
        $marks->set($this->reader, $target, 'like', false);
        $this->expectExceptionMessage('cursor.restart_required');
        $reader->read($this->reader, $this->schedule, $this->query($filters, $first->nextCursor));
    }

    public function testCategoryAndLocationSetsIntersectBeforePagesAndExposeOnlyReadableChoices(): void
    {
        $categories = $this->categoryFixture();
        $other = $this->factory
            ->locations()->create($this->s->owner, $this->s->publisher, new LocationDetails('Other public place'))->id;
        $hidden = $this->factory
            ->locations()->create(
                $this->s->owner,
                $this->s->publisher,
                new LocationDetails('Hidden private place'),
            )->id;
        $api = $this->factory->resources();
        $api->entries->update(
            $this->s->owner,
            $this->sessions[2],
            $this->s->version($this->sessions[2]),
            EntryPatch::in('en')->withExistingLocation($other),
        );
        $api->entries->update(
            $this->s->owner,
            $this->sessions[3],
            $this->s->version($this->sessions[3]),
            EntryPatch::in('en')->withExistingLocation($hidden),
        );
        $reader = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $filter = new OccurrenceFilters(options: true, categories: [
            (string) $categories['visible']->id,
            (string) $categories['alternate']->id,
        ], locations: [(string) $this->room]);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03', 'Europe/Berlin', 'de-CH', 1, filters: $filter);
        $first = $reader->read(null, $this->schedule, $query);
        self::assertSame((string) $this->sessions[0], (string) $first->items[0]->target->publication);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read(
            null,
            $this->schedule,
            new OccurrenceQuery(
                $query->dateFrom,
                $query->dateUntil,
                $query->timezone,
                $query->locale,
                1,
                $first->nextCursor,
                $filter,
            ),
        );
        self::assertSame((string) $this->sessions[1], (string) $second->items[0]->target->publication);
        self::assertNull($second->nextCursor);
        self::assertSame(['Andere Kategorie', 'Sichtbare Kategorie'],
            array_column($first->filterOptions['categories'], 'label'));
        self::assertCount(
            2,
            $first->filterOptions['locations'],
            'Options cover the complete readable window, not the selected page or filters.',
        );
        self::assertSame($first->filterOptions['rooms'], $first->filterOptions['locations']);
        self::assertStringNotContainsString((string) $hidden, serialize($first));
        self::assertStringNotContainsString((string) $categories['private']->id, serialize($first));
        $combined = new OccurrenceFilters(tracks: ['Community'],
            categories: [(string) $categories['visible']->id],
            locations: [(string) $this->room]);
        self::assertSame(
            (string) $this->sessions[1],
            (string) $reader->read(null, $this->schedule, $this->query($combined))->items[0]->target->publication,
        );
        foreach ([$categories['private']->id, $categories['root']->id, Identity::create()] as $id) {
            self::assertSame([],
                $reader->read(
                    null,
                    $this->schedule,
                    $this->query(new OccurrenceFilters(categories: [(string) $id])),
                )->items);
        }
        self::assertSame([],
            $reader->read(
                null,
                $this->schedule,
                $this->query(new OccurrenceFilters(rooms: [(string) $this->room], locations: [(string) $other])),
            )->items);
        $this->expectExceptionMessage('cursor.restart_required');
        $reader->read(
            null,
            $this->schedule,
            new OccurrenceQuery(
                $query->dateFrom,
                $query->dateUntil,
                after: $first->nextCursor,
                filters: new OccurrenceFilters(categories: [(string) $categories['visible']->id]),
            ),
        );
    }

    /** @return array<string,Category> */
    private function categoryFixture(): array
    {
        $categories = [];
        foreach (
            [
                'visible' => 'Sichtbare Kategorie',
                'alternate' => 'Andere Kategorie',
                'private' => 'Geheime Kategorie',
                'root' => 'Nur Sammlung',
            ] as $key => $label
        ) {
            $categories[$key] = $this->factory->categories()->create(
                $this->s->owner,
                $this->s->publisher,
                new CategoryDetails($key, 'Category ' . $key, ['de' => $label]),
            );
        }
        foreach ([0 => 'alternate', 1 => 'visible', 2 => 'visible', 3 => 'private'] as $index => $key) {
            $this->factory->resources()->entries->update(
                $this->s->owner,
                $this->sessions[$index],
                $this->s->version($this->sessions[$index]),
                EntryPatch::in('en')->withCategories(new CategorySelection([$categories[$key]->id])),
            );
        }
        $this->factory->resources()->collections->update(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            CollectionPatch::in('en')->withCategories(new CategorySelection([$categories['root']->id])),
        );

        return $categories;
    }

    public function testCurrentCategoryChangesBindStrictPagesAndPersonalFiltersShareTheRule(): void
    {
        $categories = $this->categoryFixture();
        $filter = new OccurrenceFilters(categories: [(string) $categories['visible']->id],
            locations: [(string) $this->room]);
        $reader = $this->factory->collectionOccurrences(
            str_repeat('synthetic-filter-key-', 3),
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $first = $reader->read(null, $this->schedule, $this->query($filter));
        self::assertSame((string) $this->sessions[1], (string) $first->items[0]->target->publication);
        $vocabulary = $this->factory->categories();
        $private = $categories['private'];
        $vocabulary->update(
            $this->s->owner,
            $private->id,
            $private->version,
            new CategoryDetails('private', 'Changed hidden category'),
        );
        $next = $reader->read(null, $this->schedule, $this->query($filter, $first->nextCursor));
        self::assertSame((string) $this->sessions[2], (string) $next->items[0]->target->publication);
        $this->factory->personalMarks()->set($this->reader, $this->schedule, 'follow', true);
        $personal = $this->factory
            ->personalStreamReader(str_repeat('synthetic-filter-key-', 3))->read($this->reader, $this->query($filter));
        self::assertSame((string) $this->sessions[1], (string) $personal->items[0]->target->publication);
        $visible = $categories['visible'];
        $vocabulary->update(
            $this->s->owner,
            $visible->id,
            $visible->version,
            new CategoryDetails('visible', 'Changed visible category'),
        );
        $this->expectExceptionMessage('cursor.restart_required');
        $reader->read(null, $this->schedule, $this->query($filter, $first->nextCursor));
    }

    public function testFavoriteSessionAgendaIgnoresFollowsAndOtherContentAndPagesExactWholeMarks(): void
    {
        $marks = $this->factory->personalMarks();
        $view = $this->factory->resources()->find($this->reader, $this->sessions[1]);
        self::assertNotNull($view);
        $marks->set(
            $this->reader,
            SelectionTarget::occurrence($view->id, Identity::fromString((string) $view->rules[0]['id']), 'unit'),
            'like',
            true,
        );
        $marks->set($this->reader, $this->sessions[2], 'like', true);
        $marks->set($this->reader, $this->schedule, 'follow', true);
        $other = $this->s->event('agenda-other-content')->id;
        $marks->set($this->reader, $other, 'like', true);
        $this->s->connection->update(
            'time_rule',
            ['provider_key' => 'example.unavailable'],
            ['content_id' => $this->s->internal($other)],
        );
        $reader = $this->factory->personalStreamReader(str_repeat('synthetic-filter-key-', 3));
        $first = $reader->favoriteSessions($this->reader, $this->query(new OccurrenceFilters()));
        self::assertSame((string) $this->sessions[1], (string) $first->items[0]->publication->id);
        self::assertTrue($first->query?->filters->favoritesOnly);
        self::assertSame('favorite-sessions/1', $first->profile?->name);
        self::assertNotNull($first->nextCursor);
        $second = $reader->favoriteSessions($this->reader, $this->query(new OccurrenceFilters(), $first->nextCursor));
        self::assertSame((string) $this->sessions[2], (string) $second->items[0]->publication->id);
        self::assertNull($second->nextCursor);
        self::assertSame([], $second->programmeRuns);
    }

    public function testFavoriteSessionAgendaRechecksIgnoresRemovalPrivacyAndConfiguredTypeExclusion(): void
    {
        $marks = $this->factory->personalMarks();
        foreach ([$this->sessions[1], $this->sessions[2]] as $session) {
            $marks->set($this->reader, $session, 'like', true);
        }
        $reader = $this->factory->personalStreamReader(str_repeat('synthetic-filter-key-', 3));
        $query = new OccurrenceQuery('2026-11-01', '2026-11-02');
        self::assertCount(2, $reader->favoriteSessions($this->reader, $query)->items);
        $marks->set($this->reader, $this->sessions[1], 'ignore', true);
        self::assertSame(
            (string) $this->sessions[2],
            (string) $reader->favoriteSessions($this->reader, $query)->items[0]->publication->id,
        );
        $marks->set($this->reader, $this->sessions[2], 'like', false);
        self::assertSame([], $reader->favoriteSessions($this->reader, $query)->items);
        $marks->set($this->reader, $this->sessions[1], 'ignore', false);
        $restricted = $this->factory->personalStreamReader(
            str_repeat('synthetic-filter-key-', 3),
            profile: new StreamProfile('operator-events-only/1', ['calendify.event']),
        );
        self::assertSame([], $restricted->favoriteSessions($this->reader, $query)->items);
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $this->sessions[1],
            $this->s->version($this->sessions[1]),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame([], $reader->favoriteSessions($this->reader, $query)->items);
    }

    public function testFavoriteSessionAgendaCursorsBindCurrentActorAndDistinctViewInBothPolicies(): void
    {
        $marks = $this->factory->personalMarks();
        foreach ([$this->sessions[1], $this->sessions[2]] as $session) {
            $marks->set($this->reader, $session, 'like', true);
        }
        $other = $this->s->accounts->active('AgendaOther', 'agenda-other@example.invalid');
        foreach ([PaginationPolicy::LiveKeyset, PaginationPolicy::StrictRestart] as $policy) {
            $reader = $this->factory->personalStreamReader(
                str_repeat('synthetic-filter-key-', 3),
                new ReadPolicy(pagination: $policy),
            );
            $first = $reader->favoriteSessions($this->reader, $this->query(new OccurrenceFilters()));
            self::assertNotNull($first->nextCursor);
            $continued = $this->query(new OccurrenceFilters(favoritesOnly: true), $first->nextCursor);
            foreach (['other', 'ordinary'] as $mismatch) {
                try {
                    'other' === $mismatch
                        ? $reader->favoriteSessions($other, $continued)
                        : $reader->read(
                            $this->reader,
                            $continued,
                        );
                    self::fail('A different actor/view must not accept the agenda cursor.');
                } catch (DomainException $failure) {
                    self::assertSame('cursor.restart_required', $failure->getMessage());
                }
            }
        }
    }

    public function testPublicSavedStateStillRequiresItsOwnOutermostTransaction(): void
    {
        $this->s->connection->beginTransaction();
        try {
            $this->expectExceptionMessage('transaction.requires_outermost');
            $this->factory->personalMarks()->states($this->reader, []);
        } finally {
            $this->s->connection->rollBack();
        }
    }

    public function testAutomaticCollectionWindowAndCurrentSelectionUseTheMaintainedPeriod(): void
    {
        $this->s->accounts->clock->modify('2026-11-01 10:30:00 UTC');
        $reader = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $query = OccurrenceQuery::upcoming($this->s->accounts->clock->now(), 'Europe/Berlin')->withCollectionWindow();
        $page = $reader->read(null, $this->schedule, $query);
        self::assertSame(['2026-11-01', '2026-11-02', 'not_past'],
            [$page->dateFrom, $page->dateUntil, $page->temporalFilter]);
        self::assertSame([(string) $this->sessions[1], (string) $this->sessions[2]],
            array_map(static fn($item): string => (string) $item->target->publication, $page->items));
        self::assertSame(['live', 'future'],
            array_map(static fn($item): ?string => $item->temporalState, $page->items),
        );
        $all = $reader->read(null, $this->schedule, $query->withFilters(new OccurrenceFilters(temporal: 'all')));
        self::assertCount(3, $all->items);
        self::assertSame('past', $all->items[0]->temporalState);
        $past = $reader->read(null, $this->schedule, $query->withFilters(new OccurrenceFilters(temporal: 'past')));
        self::assertCount(1, $past->items);
        self::assertSame((string) $this->sessions[0], (string) $past->items[0]->target->publication);
        $live = $reader->read(null, $this->schedule, $query->withFilters(new OccurrenceFilters(temporal: 'live')));
        self::assertCount(1, $live->items);
        self::assertSame((string) $this->sessions[1], (string) $live->items[0]->target->publication);
        $this->s->accounts->clock->modify('2026-11-01 13:00:00 UTC');
        $archive = $reader->read(null, $this->schedule, $query);
        self::assertSame('all', $archive->temporalFilter);
        self::assertCount(3, $archive->items);
        self::assertSame(['past', 'past', 'past'],
            array_map(static fn($item): ?string => $item->temporalState, $archive->items));
    }

    public function testTimeBoundariesRetainLiveKeysetAndRestartStrictRelevantSelection(): void
    {
        $this->s->accounts->clock->modify('2026-11-01 10:59:59 UTC');
        $live = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $strict = $this->factory->collectionOccurrences(
            str_repeat('synthetic-filter-key-', 3),
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $filters = new OccurrenceFilters(temporal: 'not_past');
        $firstLive = $live->read(null, $this->schedule, $this->query($filters));
        $firstStrict = $strict->read(null, $this->schedule, $this->query($filters));
        self::assertSame((string) $this->sessions[1], (string) $firstLive->items[0]->target->publication);
        self::assertSame('live', $firstLive->items[0]->temporalState);
        self::assertNotNull($firstLive->nextCursor);
        self::assertNotNull($firstStrict->nextCursor);
        $this->s->accounts->clock->modify('2026-11-01 11:00:00 UTC');
        $next = $live->read(null, $this->schedule, $this->query($filters, $firstLive->nextCursor));
        self::assertSame((string) $this->sessions[2], (string) $next->items[0]->target->publication);
        self::assertSame('live', $next->items[0]->temporalState);
        $this->expectExceptionMessage('cursor.restart_required');
        $strict->read(null, $this->schedule, $this->query($filters, $firstStrict->nextCursor));
    }

    public function testStoredWindowPreparationIsScalarAndDoesNotGrantLaterReadAuthority(): void
    {
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $source = InjectedServices::make(
                CalendarOccurrences::class,
                [$connection, $this->s->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
            );
            [$resolved] = $source->prepareQuery(
                $this->reader,
                $this->schedule,
                OccurrenceQuery::upcoming($this->s->accounts->clock->now())->withCollectionWindow(),
            );
            self::assertSame(['2026-11-01', '2026-11-02'], [$resolved->dateFrom, $resolved->dateUntil]);
            self::assertFalse(
                array_any(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM time_rule')
                        || str_contains(
                            $sql,
                            'SELECT i.id placement_id',
                        )
                        || str_contains($sql, 'publication_text'),
                ),
            );
        } finally {
            $connection->close();
        }
        $this->factory->resources()->collections->update(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->expectExceptionMessage('resource.not_found');
        $this->factory
            ->collectionOccurrences(str_repeat('synthetic-filter-key-', 3))->read(
                $this->reader,
                $this->schedule,
                $resolved,
            );
    }

    public function testCurrentRoomStreamTracksTheCanonicalAssociationAndCurrentAssignedLocation(): void
    {
        $api = $this->factory->resources();
        $url = 'https://stream.example.invalid/hall';
        $api->collections->setRoom(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            $this->room,
            $url,
        );
        $view = $api->find(null, $this->sessions[0]);
        self::assertSame($url, $view?->liveStreamUrl);
        self::assertSame('Public Hall', $view->location?->details->label);
        $page = $this->factory
            ->collectionOccurrences(str_repeat('synthetic-filter-key-', 3))->read(
                null,
                $this->schedule,
                $this->query(new OccurrenceFilters()),
            );
        self::assertSame($url, $page->items[0]->publication->liveStreamUrl);
        self::assertSame((string) $this->room, (string) $page->items[0]->publication->location?->id);
        $other = $this->factory
            ->locations()->create($this->s->owner, $this->s->publisher, new LocationDetails('Second Hall'))->id;
        $api->entries->update(
            $this->s->owner,
            $this->sessions[0],
            $this->s->version($this->sessions[0]),
            EntryPatch::in('en')->withExistingLocation($other),
        );
        self::assertNull($api->find(null, $this->sessions[0])?->liveStreamUrl);
        $api->collections->setRoom(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            $other,
            'https://stream.example.invalid/second',
        );
        self::assertSame('https://stream.example.invalid/second', $api->find(null, $this->sessions[0])?->liveStreamUrl);
        $api->collections->setRoom(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            $other,
            remove: true,
        );
        self::assertNull($api->find(null, $this->sessions[0])?->liveStreamUrl);
    }

    public function testReadableSessionDoesNotExposeTheStreamOfItsPrivateCanonicalSchedule(): void
    {
        $api = $this->factory->resources();
        $url = 'https://private-stream.example.invalid/protected';
        $api->collections->setRoom(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            $this->room,
            $url,
        );
        $api->entries->update(
            $this->s->owner,
            $this->sessions[0],
            $this->s->version($this->sessions[0]),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $this->factory
            ->personalMarks()->set($this->reader, SelectionTarget::publication($this->sessions[0]), 'like', true);
        $api->collections->update(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $view = $api->find(null, $this->sessions[0]);
        self::assertNotNull($view);
        self::assertSame('Public Hall', $view->location?->details->label);
        self::assertNull($view->liveStreamUrl);
        self::assertSame($url, $api->find($this->s->owner, $this->sessions[0])?->liveStreamUrl);
        $personal = $this->factory->personalStreamReader(str_repeat('synthetic-filter-key-', 3));
        $page = $personal->read($this->reader, $this->query(new OccurrenceFilters()));
        self::assertSame((string) $this->sessions[0], (string) $page->items[0]->target->publication);
        self::assertSame('Public Hall', $page->items[0]->publication->location?->details->label);
        self::assertNull($page->items[0]->publication->liveStreamUrl);
        $encoded = (new JsonOccurrencePageEncoder())->encode($page);
        self::assertStringNotContainsString($url, $encoded);
        $roles = InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock]);
        $role = $roles->named($this->s->admin, 'calendify.publisher_owner');
        $grant = $roles->assign(
            $this->s->admin,
            $this->reader->id,
            $role['id'],
            $role['version'],
            RoleScope::publication($this->schedule),
        );
        $reader = $this->s->accounts->login->password(
            'FilterReader',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        self::assertSame(
            $url,
            $personal->read($reader, $this->query(new OccurrenceFilters()))->items[0]->publication->liveStreamUrl,
        );
        $roles->revoke($this->s->admin, $grant);
        try {
            $personal->read($reader, $this->query(new OccurrenceFilters()));
            self::fail('Revoked authority must invalidate the prior login.');
        } catch (AuthenticationFailed $failure) {
            self::assertSame('authentication.no_longer_valid', $failure->getMessage());
        }
        $reader = $this->s->accounts->login->password(
            'FilterReader',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        self::assertNull(
            $personal->read($reader, $this->query(new OccurrenceFilters()))->items[0]->publication->liveStreamUrl,
        );
    }

    public function testSelectedRoomAndStreamReadsAreBatchedAndDoNotHydrateAnUnselectedLocation(): void
    {
        $this->factory->resources()->collections->setRoom(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            $this->room,
            'https://stream.example.invalid/hall',
        );
        $private = $this->factory
            ->locations()->create($this->s->owner, $this->s->publisher, new LocationDetails('Private room label'))->id;
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $this->sessions[3],
            $this->s->version($this->sessions[3]),
            EntryPatch::in('en')->withExistingLocation($private),
        );
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $factory = new CoreFactory($connection, $this->s->accounts->clock);
            $page = $factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3))->read(
                null,
                $this->schedule,
                new OccurrenceQuery('2026-11-01', '2026-11-03', 'Europe/Berlin', pageSize: 100),
            );
            self::assertCount(3, $page->items);
            self::assertSame(['Public Hall', 'Public Hall', 'Public Hall'],
                array_map(static fn($item): ?string => $item->publication->location?->details->label, $page->items));
            self::assertStringNotContainsString('Private room label', (new JsonOccurrencePageEncoder())->encode($page));
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'SELECT c.id content_id,l.*'),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'SELECT c.id,r.live_stream_url'),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'SELECT DISTINCT p.public_uuid FROM content c'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testNativeTitleOverridesReplaceTheBaseAndEmptyTitlesRemainEmpty(): void
    {
        $api = $this->factory->resources();
        foreach ([0, 1] as $index) {
            $api->entries->update(
                $this->s->owner,
                $this->sessions[$index],
                $this->s->version($this->sessions[$index]),
                EntryPatch::in('en')->withTitle('Orchard'),
            );
        }
        $publication = $this->s->internal($this->sessions[0]);
        $rule = $this->s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$publication]);
        $this->s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'replace',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":{"en":{"title":"Harbour"}}}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $reader = $this->factory->collectionOccurrences(
            str_repeat('native-title-replacements-', 3),
            new ReadPolicy(FreshnessPolicy::VerifyOnRead),
        );
        $search = static fn(string $text): OccurrenceQuery => new OccurrenceQuery(
            '2026-11-01',
            '2026-11-03',
            text: $text,
            sort: 'relevance',
        );
        $ids = static fn($page): array => array_map(static fn($item): string => (string) $item->target->publication,
            $page->items);
        self::assertSame([(string) $this->sessions[0]], $ids($reader->read(null, $this->schedule, $search('Harbo'))));
        self::assertSame([(string) $this->sessions[1]], $ids($reader->read(null, $this->schedule, $search('Orchard'))));
        $this->s->connection->executeStatement(
            'UPDATE occurrence_override SET patch=? WHERE rule_id=?',
            ['{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":{"en":{"title":""}}}}', $rule],
        );
        self::assertSame([], $ids($reader->read(null, $this->schedule, $search('Harbour'))));
        self::assertSame([(string) $this->sessions[1]], $ids($reader->read(null, $this->schedule, $search('Orchard'))));
        $this->s->connection->executeStatement('DELETE FROM occurrence_override WHERE rule_id=?', [$rule]);
        self::assertEqualsCanonicalizing(array_map(strval(...), [$this->sessions[0], $this->sessions[1]]),
            $ids($reader->read(null, $this->schedule, $search('Orchard'))));
        self::assertFalse($this->s->connection->isTransactionActive());
    }

    public function testNativeTitleAssuranceRepairsMissingBaseAndOrphanVariantsBeforeMatching(): void
    {
        $api = $this->factory->resources();
        foreach ([0, 1] as $index) {
            $api->entries->update(
                $this->s->owner,
                $this->sessions[$index],
                $this->s->version($this->sessions[$index]),
                EntryPatch::in('en')->withTitle('Titlebaseproof ' . $index),
            );
        }
        $api->entries->update(
            $this->s->owner,
            $this->sessions[0],
            $this->s->version($this->sessions[0]),
            EntryPatch::in('de')->withTitle('Wolkenanker'),
        );
        $ids = array_map(fn(Identity $id): string => $this->s->internal($id), [$this->sessions[0], $this->sessions[1]]);
        $versions = array_map(fn(Identity $id): string => $this->s->version($id),
            [$this->sessions[0], $this->sessions[1]]);
        $documents = new TitleDocumentQueries($this->s->connection);
        foreach (FreshnessPolicy::cases() as $freshness) {
            foreach (PaginationPolicy::cases() as $pagination) {
                $this->s->connection->transactional(function () use ($documents, $ids): void {
                    foreach ($ids as $id) {
                        $documents->rebuild($id);
                    }
                });
                $this->s->connection->executeStatement(
                    'DELETE FROM publication_search_title WHERE publication_id=? AND override_id=0 AND locale=?',
                    [$ids[0], 'en'],
                );
                $this->s->connection->insert(
                    'publication_search_title',
                    [
                        'publication_id' => $ids[1],
                        'override_id' => 999999,
                        'locale' => 'en',
                        'title' => 'Ghosttitleproof',
                    ],
                );
                self::assertSame($ids, $documents->differences($ids));
                $reader = $this->factory->collectionOccurrences(
                    str_repeat('native-base-assurance-', 3),
                    new ReadPolicy($freshness, $pagination),
                );
                $page = $reader->read(
                    null,
                    $this->schedule,
                    new OccurrenceQuery(
                        '2026-11-01',
                        '2026-11-03',
                        locale: 'de-CH',
                        text: 'Titlebaseproof',
                        sort: 'relevance',
                    ),
                );
                $expected = FreshnessPolicy::VerifyOnRead === $freshness ? [$this->sessions[0], $this->sessions[1]]
                    : [$this->sessions[1]];
                self::assertEqualsCanonicalizing(
                    array_map(strval(...), $expected),
                    array_map(static fn($item): string => (string) $item->target->publication, $page->items),
                );
                self::assertSame(
                    FreshnessPolicy::VerifyOnRead === $freshness ? [] : $ids,
                    $documents->differences($ids),
                );
                self::assertSame(
                    $versions,
                    array_map(fn(Identity $id): string => $this->s->version($id),
                        [$this->sessions[0], $this->sessions[1]]),
                );
                self::assertFalse($this->s->connection->isTransactionActive());
            }
        }
    }

    public function testTitleRelevanceUsesCurrentLocaleAndOccurrenceTitlesBeforePaging(): void
    {
        $publications = $this->factory->resources();
        foreach (
            [
                'Workshop basic',
                'Workshop Workshop advanced',
                'Other',
                'Workshop Workshop Workshop private',
            ] as $index => $title
        ) {
            $publications->entries->update(
                $this->s->owner,
                $this->sessions[$index],
                $this->s->version($this->sessions[$index]),
                EntryPatch::in('en')->withTitle($title),
            );
        }
        $reader = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03', pageSize: 1, text: 'WORKSHOP', sort: 'relevance');
        $first = $reader->read(null, $this->schedule, $query);
        self::assertSame((string) $this->sessions[1], (string) $first->items[0]->target->publication);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read(
            null,
            $this->schedule,
            new OccurrenceQuery(
                $query->dateFrom,
                $query->dateUntil,
                pageSize: 1,
                after: $first->nextCursor,
                text: $query->text,
                sort: $query->sort,
            ),
        );
        self::assertSame((string) $this->sessions[0], (string) $second->items[0]->target->publication);
        self::assertNull($second->nextCursor);
        self::assertSame([],
            $reader->read(
                null,
                $this->schedule,
                new OccurrenceQuery($query->dateFrom, $query->dateUntil, text: '%', sort: 'relevance'),
            )->items);
        $publications->entries->update(
            $this->s->owner,
            $this->sessions[2],
            $this->s->version($this->sessions[2]),
            EntryPatch::in('de')->withTitle('Werkstatt Werkstatt'),
        );
        $german = $reader->read(
            null,
            $this->schedule,
            new OccurrenceQuery(
                $query->dateFrom,
                $query->dateUntil,
                locale: 'de-CH',
                text: 'werkstatt',
                sort: 'relevance',
            ),
        );
        self::assertSame((string) $this->sessions[2], (string) $german->items[0]->target->publication);
        $rule = $this->s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->s->internal($this->sessions[0])],
        );
        $this->s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'replace',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":{"en":{"title":"Unique occurrence title"}}}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $verified = $this->factory->collectionOccurrences(
            str_repeat('synthetic-filter-key-', 3),
            new ReadPolicy(FreshnessPolicy::VerifyOnRead),
        );
        $patched = $verified->read(
            null,
            $this->schedule,
            new OccurrenceQuery($query->dateFrom, $query->dateUntil, text: 'unique occurrence', sort: 'relevance'),
        );
        self::assertCount(1, $patched->items);
        self::assertSame('Unique occurrence title', $patched->items[0]->publication->title);
        $marks = $this->factory->personalMarks();
        $marks->set($this->reader, $this->schedule, 'follow', true);
        $personal = $this->factory
            ->personalStreamReader(str_repeat('synthetic-filter-key-', 3))->read($this->reader, $query);
        self::assertSame((string) $this->sessions[1], (string) $personal->items[0]->target->publication);
    }

    public function testPopularityCountsDistinctActiveHumansAcrossWholeAndExactFavorites(): void
    {
        $marks = $this->factory->personalMarks();
        $alice = $this->s->accounts->active('RankAlice', 'rank.alice@example.invalid');
        $blocked = $this->s->accounts->active('RankBlocked', 'rank.blocked@example.invalid');
        $marks->set($this->s->owner, $this->sessions[0], 'like', true);
        $marks->set($blocked, $this->sessions[0], 'like', true);
        $marks->set($this->reader, $this->sessions[1], 'like', true);
        $view = $this->factory->resources()->find($this->reader, $this->sessions[1]);
        self::assertNotNull($view);
        $marks->set(
            $this->reader,
            SelectionTarget::occurrence($view->id, Identity::fromString((string) $view->rules[0]['id']), 'unit'),
            'like',
            true,
        );
        $marks->set($alice, $this->sessions[1], 'like', true);
        $marks->set($this->reader, $this->sessions[2], 'agenda', true);
        $marks->set($this->reader, $this->sessions[2], 'like', true);
        $admin = $this->factory->accountAdministration();
        $state = $admin->account($this->s->admin, $blocked->id);
        $admin->state($this->s->admin, $blocked->id, $state->version, false, 'Synthetic ranking account block');
        $reader = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03', sort: 'popular');
        $page = $reader->read(null, $this->schedule, $query);
        self::assertSame(array_map(strval(...), [$this->sessions[1], $this->sessions[0], $this->sessions[2]]),
            array_map(static fn($item): string => (string) $item->target->publication, $page->items));
        foreach ([$alice->id, $blocked->id, $this->reader->id] as $private) {
            self::assertStringNotContainsString((string) $private, serialize($page));
        }
        $marks->set($this->s->owner, $this->sessions[3], 'like', true);
        self::assertSame(
            (string) $this->sessions[1],
            (string) $reader->read(null, $this->schedule, $query)->items[0]->target->publication,
        );
    }

    public function testRankedCursorsBindTheQueryAndCurrentVisibleCounts(): void
    {
        $marks = $this->factory->personalMarks();
        $marks->set($this->s->owner, $this->sessions[0], 'like', true);
        $marks->set($this->reader, $this->sessions[1], 'like', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03', pageSize: 1, sort: 'popular');
        $strict = $this->factory->collectionOccurrences(
            str_repeat('synthetic-filter-key-', 3),
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $first = $strict->read(null, $this->schedule, $query);
        self::assertNotNull($first->nextCursor);
        $marks->set($this->s->owner, $this->sessions[3], 'like', true);
        $continued = new OccurrenceQuery(
            $query->dateFrom,
            $query->dateUntil,
            pageSize: 1,
            after: $first->nextCursor,
            sort: 'popular',
        );
        self::assertSame(
            (string) $this->sessions[1],
            (string) $strict->read(null, $this->schedule, $continued)->items[0]->target->publication,
        );
        $marks->set($this->s->owner, $this->sessions[2], 'like', true);
        try {
            $strict->read(null, $this->schedule, $continued);
            self::fail('A changed current visible rank requires strict restart.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.restart_required', $failure->getMessage());
        }
        $live = $this->factory->collectionOccurrences(str_repeat('synthetic-filter-key-', 3));
        $first = $live->read(null, $this->schedule, $query);
        $marks->set($this->reader, $this->sessions[2], 'like', true);
        $continued = new OccurrenceQuery(
            $query->dateFrom,
            $query->dateUntil,
            pageSize: 1,
            after: $first->nextCursor,
            sort: 'popular',
        );
        self::assertSame(
            (string) $this->sessions[1],
            (string) $live->read(null, $this->schedule, $continued)->items[0]->target->publication,
        );
        $this->expectExceptionMessage('cursor.restart_required');
        $live->read(
            null,
            $this->schedule,
            new OccurrenceQuery(
                $query->dateFrom,
                $query->dateUntil,
                pageSize: 1,
                after: $first->nextCursor,
                sort: 'date',
            ),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $this->reader = $this->s->accounts->active('FilterReader', 'filter-reader@example.invalid');
        $api = $this->factory->resources();
        $event = $this->s->event();
        $schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Filter schedule',
                'filter-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: '1',
            ),
        );
        $this->schedule = $schedule->id;
        $this->room = $this->factory
            ->locations()->create($this->s->owner, $this->s->publisher, new LocationDetails('Public Hall'))->id;
        $api->collections->setRoom($this->s->owner, $this->schedule, '1', $this->room);
        $this->sessions = [];
        foreach (['Engineering', 'Community', 'Community', 'Private track'] as $index => $track) {
            $session = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.session',
                    'en',
                    'Filtered session ' . $index,
                    'filtered-session-' . $index,
                    json_encode(
                        [
                            'schema' => 'urn:calendify:payload:content-session:1',
                            'data' => ['track' => $track, 'format' => 2 === $index ? 'Workshop' : 'Talk'],
                        ],
                        \JSON_THROW_ON_ERROR,
                    ),
                    3 === $index ? 'private' : 'public',
                    'published',
                    FixedTimeDefinition::zoned(
                        '2026-11-01T' . (10 + $index) . ':00:00',
                        '2026-11-01T' . (11 + $index) . ':00:00',
                        'Europe/Berlin',
                    ),
                    details: new ContentDetails(spokenLocale: 2 === $index ? 'de' : 'en'),
                    context: $this->schedule,
                    contextVersion: $this->s->version($this->schedule),
                ),
            );
            $this->sessions[] = $session->id;
            $api->entries->update(
                $this->s->owner,
                $session->id,
                '1',
                EntryPatch::in('en')->withExistingLocation($this->room),
            );
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
