<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationContextResource;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\TypedTextPatch;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use PHPUnit\Framework\TestCase;

/** Actual authored canonical/membership relations and independent current read policy. */
final class PublicationContextTest extends TestCase
{
    private PublicationScenario $s;
    private CoreFactory $factory;
    private Identity $event;
    private Identity $schedule;
    private Identity $session;

    public function testContextTimezoneUsesOnlyAnIndependentlyReadableFixedZonedParent(): void
    {
        $api = $this->factory->resources();
        self::assertNull($api->collections->context(null, $this->schedule)->contextTimezone);
        $event = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Zoned context',
                'zoned-context',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T08:00:00', '2026-11-01T12:00:00', 'Europe/Berlin'),
            ),
        );
        $schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Zoned schedule',
                'zoned-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: $event->version,
            ),
        );
        $context = $api->collections->context(null, $schedule->id);
        self::assertSame('Europe/Berlin', $context->contextTimezone);
        self::assertSame('Europe/Berlin', PublicationContextResource::from($context)->contextTimezone);
        $api->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withVisibility('private'),
        );
        self::assertNull($api->collections->context(null, $schedule->id)->contextTimezone);
        self::assertSame('Europe/Berlin', $api->collections->context($this->s->owner, $schedule->id)->contextTimezone);
        self::assertSame([], $api->collections->context(null, $schedule->id)->parents);
        // A second valid authored series makes a single-context-zone hint ambiguous.
        (new RuleQueries($this->s->connection))->insertAuthoredRule(
            FixedTimeDefinition::zoned('2026-11-02T10:00:00', '2026-11-02T11:00:00', 'America/New_York'),
            Identity::create(),
            $this->s->internal($event->id),
            (string) $this->s->connection->fetchOne('SELECT time_data_version FROM core_installation WHERE id=1'),
        );
        self::assertNull($api->collections->context($this->s->owner, $schedule->id)->contextTimezone);
    }

    public function testCurrentContextAndDistinctCollectionsHydrateOnlyAdmittedFallbackTitles(): void
    {
        $api = $this->factory->resources();
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            TypedTextPatch::entry(
                new PublicationText('de', 'Erfundene Veranstaltung', null, 'Parent body must not be hydrated.'),
            ),
        );
        $first = $this->s->calendar();
        $second = $this->s->calendar('calendar-two');
        $private = $this->s->calendar('private-calendar', 'private');
        $this->attach($first, $this->event);
        $this->attach($first, $this->session);
        $this->attach($second, $this->event);
        $this->attach($private, $this->event);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $view = (new CoreFactory($connection, $this->s->accounts->clock))->resources()->entries->context(
                null,
                $this->session,
                'de-AT',
            );
            self::assertSame([(string) $this->schedule, (string) $this->event],
                array_map(static fn($link): string => (string) $link->id, $view->parents));
            self::assertSame(['Public schedule', 'Erfundene Veranstaltung'],
                array_map(static fn($link): ?string => $link->title, $view->parents));
            self::assertSame(['en', 'de'], array_map(static fn($link): ?string => $link->titleLocale, $view->parents));
            $expected = [(string) $first->id, (string) $second->id];
            sort($expected);
            self::assertSame($expected, array_map(static fn($link): string => (string) $link->id, $view->collections));
            self::assertNull($view->publisher);
            self::assertNull($view->nextAfter);
            self::assertSame('de-at', $view->locale);
            $encoded = json_encode(PublicationContextResource::from($view), \JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString((string) $private->id, $encoded);
            self::assertStringNotContainsString('Parent body must not be hydrated.', $encoded);
            self::assertFalse(
                array_any(
                    $recording->statements,
                    static fn(string $sql): bool => (str_contains($sql, 'FROM time_rule')
                            && !str_starts_with(
                                $sql,
                                'SELECT provider_key,shape,timezone FROM time_rule ',
                            ))
                        || str_contains($sql, 'SELECT attributes')
                        || str_contains($sql, 'summary,body'),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with(
                        $sql,
                        'SELECT provider_key,shape,timezone FROM time_rule ',
                    ),
                ),
            );
            self::assertCount(
                2,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT publication_id,locale,title FROM publication_text',
                    ),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    private function attach(PublicationRevision $calendar, Identity $child): void
    {
        $this->factory->resources()->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $child),
            $this->s->version($calendar->id),
        );
    }

    public function testAnonymousReadHintUsesCurrentAnonymousPolicyWithoutGrantingIt(): void
    {
        $api = $this->factory->resources();
        $api->entries->update(
            $this->s->owner,
            $this->session,
            $this->s->version($this->session),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        self::assertTrue($api->entries->context($this->s->owner, $this->event)->publiclyReadable);
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withVisibility('registered')->withState('published'),
        );
        self::assertFalse($api->entries->context($this->s->owner, $this->event)->publiclyReadable);
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertFalse($api->entries->context($this->s->owner, $this->event)->publiclyReadable);
        // Independent public children retain their own audience under private context.
        self::assertTrue($api->entries->context($this->s->owner, $this->session)->publiclyReadable);
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withVisibility('public')->withState('published'),
        );
        self::assertTrue($api->entries->context(null, $this->event)->publiclyReadable);
    }

    public function testMainCollectionLinkRequiresItsOwnCurrentReadAccessAndKeepsTheEntryIndependent(): void
    {
        $api = $this->factory->resources();
        $calendar = $this->s->calendar('main-context-calendar');
        $this->attach($calendar, $this->event);
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $api->collections->update(
            $this->s->owner,
            $calendar->id,
            $this->s->version($calendar->id),
            TypedTextPatch::collection(new PublicationText('de', 'Erfundener Hauptkalender')),
        );
        $view = $api->entries->context(null, $this->event, 'de-AT');
        self::assertNotNull($view->mainCollection);
        self::assertSame((string) $calendar->id, (string) $view->mainCollection->id);
        self::assertSame('Erfundener Hauptkalender', $view->mainCollection->title);
        self::assertSame('de', $view->mainCollection->titleLocale);
        self::assertSame('calendify.calendar', $view->mainCollection->type);
        self::assertSame([], $view->parents);
        $resource = PublicationContextResource::from($view);
        self::assertNotNull($resource->mainCollection);
        self::assertSame((string) $calendar->id, $resource->mainCollection['id']);
        self::assertTrue($view->publiclyReadable);

        // The child's public audience must not reveal its private grouping or lose its own access.
        $api->collections->update(
            $this->s->owner,
            $calendar->id,
            $this->s->version($calendar->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $private = $api->entries->context(null, $this->event, 'de-AT');
        self::assertNull($private->mainCollection);
        self::assertNull(PublicationContextResource::from($private)->mainCollection);
        self::assertTrue($private->publiclyReadable);
        self::assertStringNotContainsString(
            (string) $calendar->id,
            json_encode(PublicationContextResource::from($private), \JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            (string) $calendar->id,
            (string) $api->entries->context($this->s->owner, $this->event)->mainCollection?->id,
        );

        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withoutMainCollection(),
        );
        self::assertNull($api->entries->context($this->s->owner, $this->event)->mainCollection);
    }

    public function testPrivateIntermediateDoesNotRevealItsPublicEventOrEventCollections(): void
    {
        $api = $this->factory->resources();
        $eventCalendar = $this->s->calendar('event-calendar');
        $sessionCalendar = $this->s->calendar('session-calendar');
        $this->attach($eventCalendar, $this->event);
        $this->attach($sessionCalendar, $this->session);
        $api->entries->update(
            $this->s->owner,
            $this->session,
            $this->s->version($this->session),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $api->collections->update(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $view = $api->entries->context(null, $this->session);
        self::assertSame([], $view->parents);
        self::assertSame([(string) $sessionCalendar->id],
            array_map(static fn($link): string => (string) $link->id, $view->collections));
        self::assertCount(2, $api->entries->context($this->s->owner, $this->session)->parents);
        self::assertNull($view->publisher);
        $api->entries->update(
            $this->s->owner,
            $this->session,
            $this->s->version($this->session),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->expectExceptionMessage('resource.not_found');
        $api->entries->context(null, $this->session);
    }

    public function testHiddenPrefixesDoNotSizeVisiblePagesAndContinuationRechecksCurrentMembershipVisibility(): void
    {
        $api = $this->factory->resources();
        $api->entries->update(
            $this->s->owner,
            $this->event,
            $this->s->version($this->event),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $calendars = [];
        for ($index = 0; $index < 105; ++$index) {
            $calendar = $this->s->calendar('page-calendar-' . $index, 'private');
            $this->attach($calendar, $this->event);
            $calendars[(string) $calendar->id] = $calendar;
        }
        ksort($calendars);
        $visible = \array_slice(array_values($calendars), -2);
        foreach ($visible as $calendar) {
            $api->collections->update(
                $this->s->owner,
                $calendar->id,
                $this->s->version($calendar->id),
                CollectionPatch::in('en')->withVisibility('public')->withState('published'),
            );
        }
        $first = $api->entries->context(null, $this->event, limit: 1);
        self::assertSame((string) $visible[0]->id, (string) $first->collections[0]->id);
        self::assertSame((string) $visible[0]->id, (string) $first->nextAfter);
        $second = $api->entries->context(null, $this->event, after: $first->nextAfter, limit: 1);
        self::assertSame((string) $visible[1]->id, (string) $second->collections[0]->id);
        self::assertNull($second->nextAfter);
        $api->collections->update(
            $this->s->owner,
            $visible[1]->id,
            $this->s->version($visible[1]->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $current = $api->entries->context(null, $this->event, after: $first->nextAfter, limit: 1);
        self::assertSame([], $current->collections);
        self::assertNull($current->nextAfter);
    }

    public function testPublicPublisherIsIndependentAndContextRetainsTheOutermostBoundary(): void
    {
        $api = $this->factory->resources();
        $publisher = $api->accounts->createManaged($this->s->owner, 'Public context publisher', Visibility::Public);
        $event = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $publisher->id,
                'calendify.event',
                'en',
                'Other public event',
                'public-publisher-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $view = $api->entries->context(null, $event->id);
        self::assertNotNull($view->publisher);
        self::assertSame((string) $publisher->id, (string) $view->publisher->id);
        self::assertSame('Public context publisher', $view->publisher->name);
        self::assertSame('Public context publisher', $api->accounts->profile(null, $view->publisher->id)?->displayName);
        $this->s->connection->beginTransaction();
        try {
            $this->expectExceptionMessage('transaction.requires_outermost');
            $api->entries->context(null, $event->id);
        } finally {
            $this->s->connection->rollBack();
        }
    }

    public function testReverseContextCollectionsExposeOnlyCurrentAdmittedSchedulesAndMaintainedPeriods(): void
    {
        $api = $this->factory->resources();
        $page = $api->entries->contextCollections(null, $this->event);
        self::assertCount(1, $page->items);
        self::assertSame((string) $this->schedule, (string) $page->items[0]->collection->id);
        self::assertSame((string) $this->event, (string) $page->items[0]->context->id);
        self::assertNotNull($page->items[0]->period);
        self::assertTrue($page->items[0]->period->complete);
        self::assertSame('2026-11-01 10:00:00.000000', $page->items[0]->period->startUtc);
        $api->collections->update(
            $this->s->owner,
            $this->schedule,
            $this->s->version($this->schedule),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame([], $api->entries->contextCollections(null, $this->event)->items);
        self::assertCount(1, $api->entries->contextCollections($this->s->owner, $this->event)->items);
    }

    public function testCollectionContextSchedulesDeduplicateRepeatedEventsAndDoNotTraversePrivateSources(): void
    {
        $api = $this->factory->resources();
        $calendar = $this->s->calendar('schedule-root');
        $this->attach($calendar, $this->event);
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Repeated event context', 'context-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $this->attach($programme, $this->event);
        $this->attach($programme, $this->event);
        self::assertCount(1, $api->collections->contextCollections(null, $programme->id)->items);
        self::assertCount(1, $api->collections->contextCollections(null, $calendar->id)->items);
        $otherEvent = $this->s->event('second-context-event');
        $otherSchedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Other public schedule',
                'other-context-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $otherEvent->id,
                contextVersion: $this->s->version($otherEvent->id),
            ),
        );
        $this->attach($calendar, $otherEvent->id);
        $first = $api->collections->contextCollections(null, $calendar->id, limit: 1);
        self::assertCount(1, $first->items);
        self::assertNotNull($first->nextAfter);
        $next = $api->collections->contextCollections(null, $calendar->id, after: $first->nextAfter, limit: 1);
        self::assertCount(1, $next->items);
        self::assertNotSame((string) $first->items[0]->collection->id, (string) $next->items[0]->collection->id);
        self::assertNull($next->nextAfter);
        $api->collections->update(
            $this->s->owner,
            $otherSchedule->id,
            $this->s->version($otherSchedule->id),
            CollectionPatch::in('en')->withInheritanceMode('locked'),
        );
        $api->entries->update(
            $this->s->owner,
            $otherEvent->id,
            $this->s->version($otherEvent->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $current = $api->collections->contextCollections(null, $calendar->id);
        self::assertSame([(string) $this->schedule],
            array_map(static fn($item): string => (string) $item->collection->id, $current->items));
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
        $api = $this->factory->resources();
        $this->event = $this->s->event()->id;
        $this->schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Public schedule',
                'context-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $this->event,
                contextVersion: $this->s->version($this->event),
            ),
        )->id;
        $this->session = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.session',
                'en',
                'Public session',
                'context-session',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                context: $this->schedule,
                contextVersion: $this->s->version($this->schedule),
            ),
        )->id;
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
