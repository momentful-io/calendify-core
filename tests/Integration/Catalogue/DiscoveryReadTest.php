<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Tests\Fixtures\Catalogue\DiscoveryRankingProvider;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\TypedTextPatch;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DiscoveryReadTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;

    public function testDefaultSectionsKeepIndependentCurrentPolicyPaginationAndProgrammeSelection(): void
    {
        $s = $this->scenario;
        $s->calendar('one');
        $s->calendar('two');
        $s->calendar('hidden', 'private');
        $s->event();
        $reader = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2));
        self::assertSame(['popular', 'new', 'random', 'programmes', 'owned', 'subscriptions', 'favorites'],
            array_column($reader->sections(), 'key'));
        $first = $reader->read(null, 'new', pageSize: 1);
        self::assertSame(2, $first->total);
        self::assertCount(1, $first->items);
        self::assertNotNull($first->nextCursor);
        $next = $reader->read(null, 'new', pageSize: 1, cursor: $first->nextCursor);
        self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
        self::assertNull($next->nextCursor);
        self::assertSame(3, $reader->read($s->owner, 'new')->total);
        $programme = $this->factory->resources()->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.programme', 'en', 'Invented programme', 'discovered-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        self::assertSame((string) $programme->id, (string) $reader->read(null, 'programmes')->items[0]->id);
        self::assertSame(2, $reader->read(null, 'new')->total);
        self::assertSame(2, $reader->read(null, 'popular')->total);
        self::assertSame(0, $reader->read(null, 'random', seed: 'example-seed-0001')->total);
    }

    public function testOperatorMayChooseNoGroupsSubsetOrCollectionCategoryGroups(): void
    {
        $s = $this->scenario;
        $key = str_repeat('invented-discovery-key-', 2);
        $none = $this->factory->discoveryReader($key, []);
        self::assertSame([], $none->sections());
        $this->refuses(fn() => $none->read(null, 'new'), 'discovery.section_unavailable');
        $chosen = [
            new DiscoverySection('new', 'recent', ['en' => 'Newest']),
            new DiscoverySection('popular', 'popular', ['en' => 'Popular']),
        ];
        $reader = $this->factory->discoveryReader($key, $chosen);
        self::assertSame(['new', 'popular'], array_column($reader->sections(), 'key'));
        $this->refuses(fn() => $reader->read(null, 'random'), 'discovery.section_unavailable');
        $category = $this->factory->categories()->create(
            $s->owner,
            $s->publisher,
            new CategoryDetails('topic', 'Invented topic'),
        );
        $public = $s->calendar('configured-category-public');
        $private = $s->calendar('configured-category-private', 'private');
        $s->calendar('configured-category-other');
        foreach ([$public, $private] as $collection) {
            $this->factory->resources()->collections->update(
                $s->owner,
                $collection->id,
                $s->version($collection->id),
                CollectionPatch::in('en')->withCategories(new CategorySelection([$category->id])),
            );
        }
        $topic = DiscoverySection::fromArray([
            'key' => 'topic',
            'provider' => 'recent',
            'titles' => ['en' => 'Topic'],
            'filters' => ['category' => (string) $category->id],
        ]);
        $reader = $this->factory->discoveryReader($key, [$topic]);
        $visitor = $reader->read(null, 'topic');
        self::assertSame(1, $visitor->total);
        self::assertSame([(string) $public->id],
            array_map(static fn($item): string => (string) $item->id, $visitor->items));
        self::assertSame(2, $reader->read($s->owner, 'topic')->total);
        self::assertSame('collection', $topic->query('en')->kind);
    }

    private function refuses(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testRandomRequiresReadableUpcomingOrdinaryCollectionsAndStableCanonicalExclusions(): void
    {
        $s = $this->scenario;
        $a = $this->groupedCalendar('random-future-a', 'en', true);
        $b = $this->groupedCalendar('random-future-b', 'en', true);
        $c = $this->groupedCalendar('random-current', 'en', false, time: FixedTimeDefinition::date('2026-10-25'));
        $this->groupedCalendar('random-past', 'en', false);
        $this->groupedCalendar('random-private-only', 'en', true, true);
        $this->groupedCalendar('random-empty', 'en', false, empty: true);
        $api = $this->factory->resources();
        $programme = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.programme', 'en', 'Invented future programme', 'random-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $event = $s->event('random-programme-event');
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($programme->id, $event->id),
            $s->version($programme->id),
        );
        $reader = $this->factory->discoveryReader(str_repeat('invented-random-current-key-', 2));
        $all = $reader->read(null, 'random', seed: 'example-seed-0001');
        self::assertSame(3, $all->total);
        self::assertEqualsCanonicalizing(array_map(strval(...), [$a, $b, $c]),
            array_map(static fn($item): string => (string) $item->id, $all->items));
        self::assertSame(6, $reader->read(null, 'new')->total);
        self::assertSame(6, $reader->read(null, 'popular')->total);
        self::assertSame([(string) $programme->id],
            array_map(static fn($item): string => (string) $item->id, $reader->read(null, 'programmes')->items));
        $unknown = Identity::create();
        $first = $reader->read(null, 'random', pageSize: 1, seed: 'example-seed-0001', exclude: [$a, $unknown]);
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read(
            null,
            'random',
            pageSize: 1,
            cursor: $first->nextCursor,
            seed: 'example-seed-0001',
            exclude: [$unknown, $a, $a],
        );
        self::assertSame(2, $second->total);
        self::assertNull($second->nextCursor);
        self::assertEqualsCanonicalizing(array_map(strval(...), [$b, $c]),
            [(string) $first->items[0]->id, (string) $second->items[0]->id]);
        $this->refuses(
            fn() => $reader->read(
                null,
                'random',
                pageSize: 1,
                cursor: $first->nextCursor,
                seed: 'example-seed-0002',
                exclude: [$a, $unknown],
            ),
            'cursor.context_changed',
        );
        $this->refuses(
            fn() => $reader->read(
                null,
                'random',
                pageSize: 1,
                cursor: $first->nextCursor,
                seed: 'example-seed-0001',
                exclude: [$a],
            ),
            'cursor.context_changed',
        );
        $typed = $this->factory->discoveryReader(
            str_repeat('invented-random-current-key-', 2),
            [
                new DiscoverySection(
                    'typed-programme',
                    'recent',
                    ['en' => 'Typed programmes'],
                    filters: ['type' => 'calendify.programme'],
                ),
            ],
        );
        self::assertSame([(string) $programme->id],
            array_map(static fn($item): string => (string) $item->id, $typed->read(null, 'typed-programme')->items));
    }

    private function groupedCalendar(
        string $slug,
        string $locale,
        bool $future,
        bool $privateChild = false,
        bool $empty = false,
        ?FixedTimeDefinition $time = null,
    ): Identity {
        $s = $this->scenario;
        $s->accounts->clock->sleep(1);
        $api = $this->factory->resources();
        $calendar = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.calendar', $locale, 'Invented ' . $slug, $slug,
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        if (!$empty) {
            $event = $api->entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Invented appointment ' . $slug,
                    'appointment-' . $slug,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    $privateChild ? 'private' : 'public',
                    'published',
                    $time ?? FixedTimeDefinition::date($future ? '2030-01-01' : '1999-01-01'),
                ),
            );
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $s->version($calendar->id),
            );
        }

        return $calendar->id;
    }

    public function testRecentAndPopularUseSixMainLanguageAndReadableAppointmentGroupsBeforePaging(): void
    {
        $s = $this->scenario;
        $configured = new CoreFactory(
            $s->connection, $s->accounts->clock, configuration: new CoreConfiguration(
                defaultLocale: 'fr',
            ),
        );
        $a = $this->groupedCalendar('de-future', 'de-DE', true);
        $b = $this->groupedCalendar('fr-future', 'fr-FR', true);
        $c = $this->groupedCalendar('en-future', 'en', true);
        InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
            $s->owner,
            $c,
            $s->version($c),
            TypedTextPatch::entry(new PublicationText('de', 'Deutsche Übersetzung, englische Hauptsprache')),
        );
        $d = $this->groupedCalendar('de-past', 'de', false);
        $e = $this->groupedCalendar('fr-private-future', 'fr', true, true);
        $f = $this->groupedCalendar('en-empty', 'en', false, empty: true);
        $newestA = $this->groupedCalendar('de-future-newest', 'de', true);
        for ($index = 0; $index < 4; ++$index) {
            $follower = $s->accounts->active('RankFollower' . $index, 'rank-follower-' . $index . '@example.invalid');
            $this->factory->personalMarks()->set($follower, $f, 'follow', true);
            if ($index < 2) {
                $this->factory->personalMarks()->set($follower, $a, 'follow', true);
            }
        }
        $key = str_repeat('invented-discovery-six-tiers-', 2);
        $reader = $configured->discoveryReader($key);
        $expectedNew = array_map(strval(...), [$newestA, $a, $b, $c, $d, $e, $f]);
        $expectedPopular = array_map(strval(...), [$a, $newestA, $b, $c, $d, $e, $f]);
        foreach (['new' => $expectedNew, 'popular' => $expectedPopular] as $section => $expected) {
            $ids = [];
            $page = $reader->read(null, $section, 'de', 2, language: 'de');
            $first = $page;
            do {
                self::assertSame(7, $page->total);
                array_push($ids, ...array_map(static fn($item): string => (string) $item->id, $page->items));
                $cursor = $page->nextCursor;
                if (null !== $cursor) {
                    $page = $reader->read(null, $section, 'de', 2, cursor: $cursor, language: 'de');
                }
            } while (null !== $cursor);
            self::assertSame($expected, $ids);
            self::assertSame('de', $reader->read(null, $section, 'de', 100, language: 'de')->items[3]->titleLocale);
            self::assertSame(
                $expected,
                array_map(static fn($item): string => (string) $item->id,
                    $reader->read(null, $section, 'en', 100, language: 'de')->items),
            );
            $changed = (new CoreFactory(
                $s->connection, $s->accounts->clock, configuration: new CoreConfiguration(
                    defaultLocale: 'en',
                ),
            ))->discoveryReader($key);
            $this->refuses(fn() => $changed->read(null, $section, 'de', 2, cursor: $first->nextCursor, language: 'de'),
                'cursor.context_changed');
            $this->refuses(fn() => $reader->read(null, $section, 'de', 2, cursor: $first->nextCursor, language: 'en'),
                'cursor.context_changed');
        }
        $sameLanguage = (new CoreFactory(
            $s->connection, $s->accounts->clock, configuration: new CoreConfiguration(
                defaultLocale: 'de',
            ),
        ))->discoveryReader($key);
        $same = $sameLanguage->read(null, 'new', language: 'de');
        self::assertSame(7, $same->total);
        self::assertCount(7, array_unique(array_map(static fn($item): string => (string) $item->id, $same->items)));
    }

    public function testRunningAndTodayAllDayPromoteUpcomingGroupsWithoutInventingUnknownDurations(): void
    {
        $live = $this->groupedCalendar(
            'live-group',
            'de',
            false,
            time: FixedTimeDefinition::zoned(
                '2026-10-25T11:00:00',
                '2026-10-25T13:00:00',
                'UTC',
            ),
        );
        $today = $this->groupedCalendar('today-group', 'de', false, time: FixedTimeDefinition::date('2026-10-25'));
        $future = $this->groupedCalendar('future-group', 'de', true);
        $ended = $this->groupedCalendar(
            'ended-group',
            'de',
            false,
            time: FixedTimeDefinition::zoned(
                '2026-10-25T11:00:00',
                '2026-10-25T12:00:00',
                'UTC',
            ),
        );
        $unknown = $this->groupedCalendar(
            'unknown-group',
            'de',
            false,
            time: FixedTimeDefinition::zoned(
                '2026-10-25T11:00:00',
                null,
                'UTC',
            ),
        );
        $reader = $this->factory->discoveryReader(str_repeat('invented-current-group-', 2));
        self::assertSame(array_map(strval(...), [$future, $today, $live, $unknown, $ended]),
            array_map(static fn($item): string => (string) $item->id,
                $reader->read(null, 'new', language: 'de', timezone: 'UTC')->items));
        self::assertSame(array_map(strval(...), [$future, $live, $unknown, $ended, $today]),
            array_map(static fn($item): string => (string) $item->id,
                $reader->read(null, 'new', language: 'de', timezone: 'Pacific/Kiritimati')->items));
        $first = $reader->read(null, 'popular', pageSize: 1, language: 'de', timezone: 'UTC');
        $this->refuses(
            fn() => $reader->read(
                null,
                'popular',
                pageSize: 1,
                cursor: $first->nextCursor,
                language: 'de',
                timezone: 'Pacific/Kiritimati',
            ),
            'cursor.context_changed',
        );
    }

    public function testFeaturedSelectionRequiresCurrentReadableEligibleRootsAndDeduplicatesAbsoluteDescendants(): void
    {
        $s = $this->scenario;
        $a = $this->groupedCalendar('featured-a', 'en', true);
        $b = $this->groupedCalendar('featured-b', 'en', true);
        $hiddenChild = $this->groupedCalendar('featured-private-child', 'en', true, true);
        $past = $this->groupedCalendar('featured-past', 'en', false);
        $unselected = $this->groupedCalendar('featured-unselected', 'en', true);
        $reader = $this->factory->catalogueReader(str_repeat('invented-featured-key-', 2));
        $query = new CatalogueQuery(kind: 'content', sort: 'date', timeState: 'upcoming', featured: true);
        self::assertSame(0, $reader->read(null, $query)->total);
        foreach ([$a, $b, $hiddenChild, $past] as $id) {
            $this->factory
                ->moderation()->setDiscoveryEligibility(
                    $s->admin,
                    $id,
                    $s->version($id),
                    true,
                    'Synthetic editorial choice',
                );
        }
        $visible = $reader->read(null, $query);
        self::assertSame(2, $visible->total);
        self::assertCount(
            2,
            $reader->occurrences(null, $query, new OccurrenceQuery('2030-01-01', '2030-01-02'))->items,
        );
        self::assertSame(3, $reader->read($s->owner, $query)->total);
        self::assertSame(4, $reader->read(null, new CatalogueQuery(kind: 'collection', featured: true))->total);
        $this->factory->resources()->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($a, $visible->items[1]->id),
            $s->version($a),
        );
        self::assertSame(2, $reader->read(null, $query)->total);
        $first = $reader->read(
            null,
            new CatalogueQuery(kind: 'content', sort: 'date', pageSize: 1, timeState: 'upcoming', featured: true),
        );
        self::assertNotNull($first->nextCursor);
        $next = $reader->read(
            null,
            new CatalogueQuery(
                kind: 'content',
                sort: 'date',
                pageSize: 1,
                cursor: $first->nextCursor,
                timeState: 'upcoming',
                featured: true,
            ),
        );
        self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
        $this->factory
            ->moderation()->setDiscoveryEligibility($s->admin, $a, $s->version($a), false, 'Remove synthetic choice');
        $this->refuses(
            fn() => $reader->read(
                null,
                new CatalogueQuery(
                    kind: 'content',
                    sort: 'date',
                    pageSize: 1,
                    cursor: $first->nextCursor,
                    timeState: 'upcoming',
                    featured: true,
                ),
            ),
            'cursor.context_changed',
        );
        self::assertSame(1, $reader->read(null, $query)->total);
        self::assertFalse($this->factory->moderationInspection()->status($s->owner, $unselected)->discoveryEligible);
    }

    public function testFeaturedFlagNeverGrantsReadAccessThroughAPrivateRootOrModeratedChild(): void
    {
        $s = $this->scenario;
        $root = $s->calendar('featured-hidden-root', 'private');
        $event = $s->event('featured-public-event');
        $this->factory->resources()->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($root->id, $event->id),
            $s->version($root->id),
        );
        $this->factory
            ->moderation()->setDiscoveryEligibility(
                $s->admin,
                $root->id,
                $s->version($root->id),
                true,
                'Private root stays private',
            );
        $reader = $this->factory->catalogueReader(str_repeat('invented-featured-key-', 2));
        $query = new CatalogueQuery(kind: 'content', featured: true);
        self::assertSame(0, $reader->read(null, $query)->total);
        self::assertSame(1, $reader->read($s->owner, $query)->total);
        $this->factory->moderation()->hold($s->admin, $event->id, $s->version($event->id), 'Synthetic moderation');
        self::assertSame(0, $reader->read($s->owner, $query)->total);
        $this->refuses(fn() => $this->factory
            ->moderation()->setDiscoveryEligibility(
                $s->owner,
                $root->id,
                $s->version($root->id),
                true,
                'Owner cannot feature',
            ), 'access.denied');
        $this->refuses(fn() => $this->factory
            ->moderation()->setDiscoveryEligibility($s->admin, $root->id, '1', false, 'Stale choice'),
            'write.precondition_failed');
        self::assertTrue($this->factory->moderationInspection()->status($s->owner, $root->id)->discoveryEligible);
    }

    public function testFixedFiltersCannotWidenAndSectionOrConfigurationChangesRestartContinuation(): void
    {
        $s = $this->scenario;
        $s->calendar('one');
        $s->calendar('two');
        $s->event();
        $sections = [
            new DiscoverySection('first', 'recent', ['en' => 'First']),
            new DiscoverySection('second', 'recent', ['en' => 'Second']),
            new DiscoverySection('hidden', 'recent', ['en' => 'Disabled'], false),
        ];
        $reader = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2), $sections);
        self::assertSame(['first', 'second'], array_column($reader->sections(), 'key'));
        $page = $reader->read(null, 'first', pageSize: 1);
        self::assertSame(2, $page->total);
        self::assertNotNull($page->nextCursor);
        $this->refuses(fn() => $reader->read(null, 'second', pageSize: 1, cursor: $page->nextCursor),
            'cursor.context_changed');
        $changed = $this->factory->discoveryReader(
            str_repeat('invented-discovery-key-', 2),
            [new DiscoverySection('first', 'recent', ['en' => 'Changed'])],
        );
        $this->refuses(fn() => $changed->read(null, 'first', pageSize: 1, cursor: $page->nextCursor),
            'cursor.context_changed');
        $this->refuses(fn() => $reader->read(null, 'hidden'), 'discovery.section_unavailable');
        $this->refuses(fn() => $reader->read(null, 'missing'), 'discovery.section_unavailable');
        $filtered = $this->factory->discoveryReader(
            str_repeat('invented-discovery-key-', 2),
            [
                new DiscoverySection('events', 'recent', ['en' => 'Events'], filters: [
                    'kind' => 'content',
                    'type' => 'calendify.event',
                ]),
            ],
        );
        self::assertSame(1, $filtered->read(null, 'events')->total);
        self::assertSame('calendify.event', $filtered->read(null, 'events')->items[0]->type);
    }

    public function testPublicCardCaptionsNeverInferPrivatePublisherOrPreferenceIdentities(): void
    {
        $s = $this->scenario;
        $privatePublisherCalendar = $s->calendar('private-publisher-calendar');
        $publishingAccounts = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock]);
        $publisher = $publishingAccounts->createManaged($s->owner, 'Public display provider', 'public');
        $calendar = $this->factory->resources()->collections->create(
            $s->owner,
            new PublicationDraft(
                $publisher->id, 'calendify.calendar', 'en', 'Public display calendar', 'public-display-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        $readerAccount = $s->accounts->active('Subscriber', 'discovery-subscriber@example.invalid');
        $marks = $this->factory->personalMarks();
        $marks->set($readerAccount, $calendar->id, 'follow', true);
        $reader = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2));
        $views = [];
        foreach ($reader->read(null, 'new')->items as $item) {
            $views[(string) $item->id] = $item;
        }
        self::assertNull($views[(string) $privatePublisherCalendar->id]->publisher);
        self::assertSame('Public display provider', $views[(string) $calendar->id]->publisher?->name);
        self::assertSame(2, $views[(string) $calendar->id]->subscriberCount);
        $first = $reader->read(null, 'new', pageSize: 1);
        $publishingAccounts->update(
            $s->owner,
            $s->publisher,
            '1',
            AccountPatch::empty()->withDisplayName('Private renamed provider'),
        );
        self::assertCount(1, $reader->read(null, 'new', pageSize: 1, cursor: $first->nextCursor)->items);
        $marks->set($readerAccount, $calendar->id, 'follow', false);
        $found = array_find(
            $reader->read(null, 'new')->items,
            static fn($item): bool => (string) $item->id === (string) $calendar->id,
        );
        self::assertSame(1, $found?->subscriberCount);
    }

    public function testUnsupportedConfiguredProvidersRefuseInsteadOfReportingSuccessfulEmpty(): void
    {
        $reader = $this->factory->discoveryReader(
            str_repeat('invented-discovery-key-', 2),
            [new DiscoverySection('optional', 'example.absent', ['en' => 'Optional'])],
        );
        self::assertCount(1, $reader->sections());
        $this->expectExceptionMessage('discovery.provider_unavailable');
        $reader->read(null, 'optional');
    }

    public function testExternalPermutationSeesOnlyCurrentAuthorizedMinimalCandidatesBeforePaging(): void
    {
        $s = $this->scenario;
        $ids = [(string) $s->calendar('one')->id, (string) $s->calendar('two')->id, (string) $s->calendar('three')->id];
        $private = $s->calendar('hidden', 'private');
        $s->event();
        $provider = new DiscoveryRankingProvider();
        $section = new DiscoverySection('external', 'fixture.reverse', ['en' => 'External'], pageSize: 1);
        $reader = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2), [$section], [$provider]);
        self::assertFalse($reader->requiresSeed('external'));
        $first = $reader->read(null, 'external');
        self::assertSame(3, $first->total);
        self::assertCount(3, $provider->seen);
        foreach ($provider->seen as $candidate) {
            self::assertSame(['id', 'kind', 'type'], array_keys(get_object_vars($candidate)));
            self::assertSame('collection', $candidate->kind);
            self::assertNotSame((string) $private->id, (string) $candidate->id);
        }
        rsort($ids, SORT_STRING);
        self::assertSame($ids[0], (string) $first->items[0]->id);
        $s->calendar('another-hidden', 'private');
        $second = $reader->read(null, 'external', cursor: $first->nextCursor);
        self::assertSame($ids[1], (string) $second->items[0]->id);
        $third = $reader->read(null, 'external', cursor: $second->nextCursor);
        self::assertSame($ids[2], (string) $third->items[0]->id);
        self::assertNull($third->nextCursor);
        self::assertSame(5, $reader->read($s->owner, 'external')->total);
        $s->calendar('new-public');
        $this->refuses(fn() => $reader->read(null, 'external', cursor: $first->nextCursor), 'cursor.context_changed');
    }

    public function testProviderCannotWidenScopeOmitDuplicateOrFabricatePages(): void
    {
        $s = $this->scenario;
        $s->calendar('one');
        $s->calendar('two');
        $private = $s->calendar('hidden', 'private');
        $section = new DiscoverySection('external', 'fixture.reverse', ['en' => 'External']);
        foreach (['omit', 'duplicate', 'foreign', 'not-list', 'fabricate', 'clone'] as $mode) {
            $provider = new DiscoveryRankingProvider($mode, foreignKey: 'collection:' . $private->id);
            $reader = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2), [$section], [$provider],
            );
            $this->refuses(fn() => $reader->read(null, 'external'), 'discovery.provider_scope_violation');
        }
        self::assertSame(
            2,
            $this->factory
                ->discoveryReader(str_repeat('invented-discovery-key-', 2))->read(null, 'new')->total,
        );
    }

    public function testProviderVersionActualOrderAndDeclaredSeedBindContinuationWhileDisablePreservesData(): void
    {
        $s = $this->scenario;
        $s->calendar('one');
        $s->calendar('two');
        $section = new DiscoverySection('external', 'fixture.reverse', ['en' => 'External'], pageSize: 1);
        $provider = new DiscoveryRankingProvider(requiresSeed: true);
        $reader = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2), [$section], [$provider]);
        self::assertTrue($reader->requiresSeed('external'));
        try {
            $reader->read(null, 'external');
            self::fail('A declared seed requirement must be enforced in Core.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('catalogue.invalid_random_seed', $error->getMessage());
        }
        $first = $reader->read(null, 'external', seed: 'example-seed-0001');
        self::assertNotNull($first->nextCursor);
        $this->refuses(fn() => $reader->read(null, 'external', cursor: $first->nextCursor, seed: 'example-seed-0002'),
            'cursor.context_changed');
        $changed = $this->factory->discoveryReader(
            str_repeat('invented-discovery-key-', 2),
            [$section],
            [new DiscoveryRankingProvider(version: '2', requiresSeed: true)],
        );
        $this->refuses(fn() => $changed->read(null, 'external', cursor: $first->nextCursor, seed: 'example-seed-0001'),
            'cursor.context_changed');
        $provider->mode = 'ascending';
        $this->refuses(fn() => $reader->read(null, 'external', cursor: $first->nextCursor, seed: 'example-seed-0001'),
            'cursor.context_changed');
        $disabled = $this->factory->discoveryReader(str_repeat('invented-discovery-key-', 2), [$section]);
        $this->refuses(fn() => $disabled->read(null, 'external'), 'discovery.provider_unavailable');
        self::assertSame(
            2,
            $this->factory
                ->discoveryReader(str_repeat('invented-discovery-key-', 2))->read(null, 'new')->total,
        );
    }

    public function testDuplicateProviderCannotReplaceBuiltInRegistration(): void
    {
        $this->expectExceptionMessage('discovery.duplicate_provider');
        $this->factory->discoveryReader(
            str_repeat('invented-discovery-key-', 2),
            providers: [new DiscoveryRankingProvider(key: 'calendify.recent')],
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
