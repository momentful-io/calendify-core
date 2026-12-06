<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use PHPUnit\Framework\TestCase;

final class CatalogueCalendarTest extends TestCase
{
    private PublicationScenario $s;
    private CatalogueReaderInterface $reader;

    public function testOccurrenceTitleSearchWithoutCatalogueTextUsesNativeAdmission(): void
    {
        $s = $this->s;
        $one = $s->event('local-orchard')->id;
        $two = $s->event('local-harbour')->id;
        $entries = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $entries->update($s->owner, $one, $s->version($one), EntryPatch::in('en')->withTitle('Orchard'));
        $entries->update($s->owner, $two, $s->version($two), EntryPatch::in('en')->withTitle('Harbour'));
        $page = $this->reader->occurrences(
            null,
            new CatalogueQuery(kind: 'content'),
            new OccurrenceQuery('2026-11-01', '2026-11-02', text: 'Orchard'),
        );
        self::assertSame([(string) $one],
            array_map(static fn($item): string => (string) $item->target->publication, $page->items));
        self::assertSame('Orchard', $page->items[0]->publication->title);
    }

    public function testVerifiedCatalogueCalendarRepairsMissingDocumentsBeforeNativeExclusion(): void
    {
        $s = $this->s;
        $target = $s->event('verified-calendar-document')->id;
        $version = $s->version($target);
        $s->connection->delete('publication_search_document', ['publication_id' => $s->internal($target)]);
        $verified = SyntheticDatabase::withReadPolicy(
            $s->connection,
            new ReadPolicy(FreshnessPolicy::VerifyOnRead),
        );
        try {
            $reader = (new CoreFactory($verified, $s->accounts->clock))->catalogueReader(
                str_repeat('verified-calendar-recovery-', 3),
            );
            $page = $reader->occurrences(
                null,
                new CatalogueQuery('Invented', kind: 'content'),
                new OccurrenceQuery('2026-11-01', '2026-11-02'),
            );
            self::assertSame([(string) $target],
                array_map(static fn($item): string => (string) $item->target->publication, $page->items));
            self::assertTrue(
                $verified->transactional(
                    fn(): array => InjectedServices::make(SearchDocumentQueries::class, [$verified])->verifyMany(
                        [$s->internal($target)],
                    ),
                )['clean'],
            );
            self::assertSame($version, $s->version($target));
        } finally {
            $verified->close();
        }
    }

    public function testCurrentIdentityAndWindowCriteriaAlsoConstrainEveryEmittedOccurrence(): void
    {
        $s = $this->s;
        $s->accounts->clock->modify('2026-11-08 10:00:00');
        $calendar = $s->calendar('clock-state-calendar');
        $event = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Invented recurring state',
                'clock-state-series',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01')->repeating('WEEKLY', count: 3),
            ),
        );
        (new CoreFactory($s->connection, $s->accounts->clock))->resources()->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $s->version($calendar->id),
        );
        $window = new OccurrenceQuery('2026-11-01', '2026-11-16', pageSize: 1);
        $current = $this->reader->occurrences(
            null,
            new CatalogueQuery(kind: 'collection', timeState: 'current'),
            $window,
        );
        self::assertSame(1, $current->matchedIdentities);
        self::assertCount(1, $current->items);
        self::assertSame('2026-11-08', $current->items[0]->time->startDate);
        self::assertNull($current->nextCursor);
        $future = $this->reader->occurrences(
            null,
            new CatalogueQuery(kind: 'collection', timeState: 'future'),
            $window,
        );
        self::assertCount(1, $future->items);
        self::assertSame('2026-11-15', $future->items[0]->time->startDate);
        $liveWindow = new OccurrenceQuery('2026-11-01', '2026-11-16', filters: new OccurrenceFilters(temporal: 'live'));
        self::assertSame([],
            $this->reader->occurrences(
                null,
                new CatalogueQuery(kind: 'collection', timeState: 'future'),
                $liveWindow,
            )->items);
    }

    public function testPublisherIdentityScopePreservesReadableCrossPublisherCollectionMembers(): void
    {
        $s = $this->s;
        $publisher = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->createManaged(
            $s->owner,
            'Public collection publisher',
            'public',
        )->id;
        $calendar = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $publisher, 'calendify.calendar', 'en', 'Scoped calendar', 'scoped-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        $event = $s->event('foreign-publisher-event');
        (new CoreFactory($s->connection, $s->accounts->clock))->resources()->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $s->version($calendar->id),
        );
        $page = $this->reader->occurrences(
            null,
            new CatalogueQuery(kind: 'collection', publisher: $publisher),
            new OccurrenceQuery('2026-11-01', '2026-11-02'),
        );
        self::assertSame(1, $page->matchedIdentities);
        self::assertCount(1, $page->items);
        self::assertSame((string) $event->id, (string) $page->items[0]->target->publication);
        self::assertSame([],
            $this->reader->read(null, new CatalogueQuery(kind: 'content', publisher: $publisher))->items);
        $this->expectExceptionMessage('resource.not_found');
        $this->reader->occurrences(
            null,
            new CatalogueQuery(publisher: $s->publisher),
            new OccurrenceQuery('2026-11-01', '2026-11-02'),
        );
    }

    public function testCompleteMatchingScopePrecedesOccurrencePagingAndDeduplicatesOverlappingCollections(): void
    {
        $s = $this->s;
        $one = $s->calendar('search-calendar-one');
        $two = $s->calendar('search-calendar-two');
        $event = $s->event('search-shared');
        $private = $s->event('search-private', 'private');
        foreach ([$one, $two] as $calendar) {
            foreach ([$event, $private] as $content) {
                (new CoreFactory($s->connection, $s->accounts->clock))->resources()->collections->attach(
                    $s->owner,
                    Identity::create(),
                    new MembershipDraft($calendar->id, $content->id),
                    $s->version($calendar->id),
                );
            }
        }
        $later = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Invented later',
                'search-later',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $selection = new CatalogueQuery('invented', pageSize: 1);
        $page = $this->reader->occurrences(
            null,
            $selection,
            new OccurrenceQuery('2026-11-01', '2026-11-04', pageSize: 1),
        );
        self::assertCount(1, $page->items);
        self::assertSame((string) $event->id, (string) $page->items[0]->target->publication);
        self::assertNotNull($page->nextCursor);
        $next = $this->reader->occurrences(
            null,
            $selection,
            new OccurrenceQuery('2026-11-01', '2026-11-04', pageSize: 1, after: $page->nextCursor),
        );
        self::assertSame((string) $later->id, (string) $next->items[0]->target->publication);
        self::assertNull($next->nextCursor);
        self::assertSame(
            4,
            $page->matchedIdentities,
            'Matching collections/contents count independently; an identity page limit never clips occurrence sources.',
        );
        self::assertCount(
            3,
            $this->reader->occurrences($s->owner, $selection, new OccurrenceQuery('2026-11-01', '2026-11-04'))->items,
        );
        $onlyCollection = $this->reader->occurrences(
            null,
            new CatalogueQuery(kind: 'collection'),
            new OccurrenceQuery('2026-11-01', '2026-11-04'),
        );
        self::assertCount(1, $onlyCollection->items);
        self::assertSame((string) $event->id, (string) $onlyCollection->items[0]->target->publication);
    }

    public function testDateCriteriaAlsoConstrainEmittedAppointmentsAndPreserveCivilDateTruth(): void
    {
        $s = $this->s;
        $one = $s->event('search-day-one');
        $two = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Day two',
                'search-day-two',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $calendar = $s->calendar();
        foreach ([$one, $two] as $event) {
            (new CoreFactory($s->connection, $s->accounts->clock))->resources()->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $s->version($calendar->id),
            );
        }
        $query = new CatalogueQuery(
            kind: 'collection', dates: new CatalogueDateFilter(
                '2026-11-02',
                '2026-11-02',
                'Pacific/Honolulu',
            ),
        );
        $page = $this->reader->occurrences(
            null,
            $query,
            new OccurrenceQuery('2026-11-01', '2026-11-04', 'Pacific/Honolulu'),
        );
        self::assertCount(1, $page->items);
        self::assertSame((string) $two->id, (string) $page->items[0]->target->publication);
        self::assertSame('2026-11-02', $page->items[0]->time->startDate);
        self::assertSame(1, $page->matchedIdentities);
        $empty = $this->reader->occurrences(
            null,
            new CatalogueQuery(kind: 'collection', dates: new CatalogueDateFilter('2026-11-03', '2026-11-03')),
            new OccurrenceQuery('2026-11-01', '2026-11-04'),
        );
        self::assertSame(0, $empty->matchedIdentities);
        self::assertSame([], $empty->items);
    }

    public function testCurrentRightsAndBothPaginationPoliciesRemainIndependentOfHiddenChanges(): void
    {
        $s = $this->s;
        $first = $s->event('search-first');
        $second = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Invented second',
                'search-second',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $hidden = $s->event('search-hidden', 'private');
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        foreach (['live_keyset', 'strict_restart'] as $policy) {
            $configured = SyntheticDatabase::withReadPolicy(
                $s->connection,
                new ReadPolicy(pagination: PaginationPolicy::from($policy)),
            );
            $this->reader = (new CoreFactory($configured, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-catalogue-calendar-', 2),
            );
            $page = $this->reader->occurrences(
                null,
                new CatalogueQuery(kind: 'content'),
                new OccurrenceQuery('2026-11-01', '2026-11-04', pageSize: 1),
            );
            $api->entries->update(
                $s->owner,
                $hidden->id,
                $s->version($hidden->id),
                EntryPatch::in('en')->withTitle('Hidden ' . $policy),
            );
            $next = $this->reader->occurrences(
                null,
                new CatalogueQuery(kind: 'content'),
                new OccurrenceQuery('2026-11-01', '2026-11-04', pageSize: 1, after: $page->nextCursor),
            );
            self::assertSame((string) $second->id, (string) $next->items[0]->target->publication);
            $api->entries->update(
                $s->owner,
                $first->id,
                $s->version($first->id),
                EntryPatch::in('en')->withTitle('Changed ' . $policy),
            );
            if ('strict_restart' === $policy) {
                $this->expectExceptionMessage('cursor.restart_required');
            }
            $next = $this->reader->occurrences(
                null,
                new CatalogueQuery(kind: 'content'),
                new OccurrenceQuery('2026-11-01', '2026-11-04', pageSize: 1, after: $page->nextCursor),
            );
            self::assertSame((string) $second->id, (string) $next->items[0]->target->publication);
        }
    }

    public function testCompleteHundredItemPagesIncludeRecurrencesBeyondTwoIdentityBatches(): void
    {
        $s = $this->s;
        for ($index = 0; $index < 200; ++$index) {
            $s->event('calendar-batch-' . $index);
        }
        $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Invented repeating',
                'calendar-repeating',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02')->repeating('DAILY', count: 3),
            ),
        );
        $query = new CatalogueQuery(kind: 'content', pageSize: 1);
        $items = [];
        $after = null;
        do {
            $page = $this->reader->occurrences(
                null,
                $query,
                new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100, after: $after),
            );
            self::assertSame(201, $page->matchedIdentities);
            self::assertCount(null === $page->nextCursor ? 3 : 100, $page->items);
            array_push($items, ...$page->items);
            $after = $page->nextCursor;
        } while (null !== $after);
        self::assertCount(203, $items);
        self::assertCount(203, array_unique(array_map(static fn($item): string => $item->target->key(), $items)));
        self::assertSame(['2026-11-02', '2026-11-03', '2026-11-04'],
            array_map(static fn($item): ?string => $item->time->startDate, array_slice($items, -3)));
    }

    public function testUnanchoredProgrammesAndLostRightsStayCorrectUnderBothFreshnessPolicies(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $programme = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.programme', 'en', 'Invented relative programme', 'search-relative-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $api->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.entry',
                'en',
                'Invented relative entry',
                'search-relative-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(1),
                context: $programme->id,
                contextVersion: $s->version($programme->id),
            ),
        );
        $factory->programmeRuns()->start($s->owner, Identity::create(), $programme->id, '2026-11-01', 'UTC');
        $window = new OccurrenceQuery('2026-11-01', '2026-11-08');
        foreach (['controlled_writes', 'verify_on_read'] as $freshness) {
            $configured = SyntheticDatabase::withReadPolicy(
                $s->connection,
                new ReadPolicy(FreshnessPolicy::from($freshness)),
            );
            $factory = new CoreFactory($configured, $s->accounts->clock);
            $this->reader = $factory->catalogueReader(str_repeat('invented-catalogue-calendar-', 2));
            $page = $this->reader->occurrences($s->owner, new CatalogueQuery('relative'), $window);
            self::assertSame([], $page->items, 'A global search cannot choose an own or foreign personal anchor.');
            self::assertSame(2, $page->matchedIdentities);
            self::assertCount(
                1,
                $factory
                    ->personalStreamReader(str_repeat('invented-personal-search-', 2))->read($s->owner, $window)->items,
            );
        }
        $first = $s->event('search-rights-first');
        $second = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Invented private later',
                'search-rights-second',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $page = $this->reader->occurrences(
            null,
            new CatalogueQuery(type: 'calendify.event'),
            new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1),
        );
        self::assertSame((string) $first->id, (string) $page->items[0]->target->publication);
        $api->entries->update(
            $s->owner,
            $second->id,
            $s->version($second->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $next = $this->reader->occurrences(
            null,
            new CatalogueQuery(type: 'calendify.event'),
            new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $page->nextCursor),
        );
        self::assertSame([], $next->items, 'A valid live cursor never preserves lost resource read rights.');
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->reader = (new CoreFactory($this->s->connection, $this->s->accounts->clock))->catalogueReader(
            str_repeat('invented-catalogue-calendar-', 2),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
