<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\RepeatableCollectionType;
use Calendify\Core\Tests\Fixtures\Publishing\TypedTextPatch;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CatalogueReadTest extends TestCase
{
    private PublicationScenario $scenario;
    private CatalogueReaderInterface $reader;
    private PublicationEdits $edits;

    public function testKnownPreviewsBatchTitlesAndPreserveCurrentReadRightsWithoutBodyOrRules(): void
    {
        $s = $this->scenario;
        $one = $s->event('preview-one')->id;
        $two = $s->calendar('preview-two')->id;
        $hidden = $s->event('preview-hidden', 'private')->id;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $api->entries->update(
            $s->owner,
            $one,
            $s->version($one),
            EntryPatch::in('de')->withTitle('Vorschau')->withBody(str_repeat('b', 65536)),
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('preview-key-', 4),
            );
            $items = $reader->previews(null, [$two, $hidden, $one, Identity::create(), $two], 'de-AT');
            self::assertSame([(string) $two, (string) $one],
                array_map(static fn($item): string => (string) $item->id, $items));
            self::assertSame('Vorschau', $items[1]->title);
            self::assertSame('de', $items[1]->titleLocale);
            self::assertTrue($items[1]->typeAvailable);
            self::assertFalse($items[1]->personallyStartable);
            $loads = array_filter(
                $recording->statements,
                static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
            );
            self::assertCount(1, $loads);
            self::assertStringNotContainsString('body', implode(' ', $loads));
            self::assertStringNotContainsString('payload', implode(' ', $recording->statements));
            self::assertStringNotContainsString('FROM time_rule', implode(' ', $recording->statements));
            $recording->statements = [];
            $page = $reader->read(null, new CatalogueQuery(kind: 'content', sort: 'date', locale: 'de-AT'));
            self::assertCount(1, $page->items);
            self::assertSame('Vorschau', $page->items[0]->title);
            self::assertSame('de', $page->items[0]->titleLocale);
            $summaryLoads = array_filter(
                $recording->statements,
                static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
            );
            self::assertCount(1, $summaryLoads);
            self::assertStringNotContainsString('body', implode(' ', $summaryLoads));

            self::assertCount(1, $reader->previews($s->owner, [$hidden]));
            $api->entries->update($s->owner, $one, $s->version($one), EntryPatch::in('en')->withVisibility('private'));
            self::assertSame([], $reader->previews(null, [$one]));
            self::assertSame([], $reader->previews(null, []));
        } finally {
            $connection->close();
        }
    }

    public function testMainCollectionSelectionPrecedesCountAndPagingWithoutMatchingOtherMemberships(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $calendar = $s->calendar('selected-main');
        $other = $s->calendar('other-main');
        $events = [
            $s->event('main-one'),
            $s->event('main-two'),
            $s->event('other-member'),
            $s->event('hidden-main-member', 'private'),
        ];
        foreach ($events as $event) {
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $s->version($calendar->id),
            );
            $api->entries->update(
                $s->owner,
                $event->id,
                $s->version($event->id),
                EntryPatch::in('en')->withMainCollection($calendar->id),
            );
        }
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($other->id, $events[2]->id),
            $s->version($other->id),
        );
        $api->entries->update(
            $s->owner,
            $events[2]->id,
            $s->version($events[2]->id),
            EntryPatch::in('en')->withMainCollection($other->id),
        );
        $first = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'content', pageSize: 1, mainCollection: $calendar->id),
        );
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        self::assertSame((string) $calendar->id, (string) $first->items[0]->mainCollection?->id);
        self::assertSame('Invented calendar', $first->items[0]->mainCollection?->title);
        self::assertSame('public', $first->items[0]->visibility);
        $second = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'content', pageSize: 1, cursor: $first->nextCursor, mainCollection: $calendar->id),
        );
        self::assertSame(2, $second->total);
        self::assertNull($second->nextCursor);
        self::assertEqualsCanonicalizing([(string) $events[0]->id, (string) $events[1]->id],
            [(string) $first->items[0]->id, (string) $second->items[0]->id]);
        self::assertSame(
            3,
            $this->reader->read(
                $s->owner,
                new CatalogueQuery(kind: 'content', personal: 'owned', mainCollection: $calendar->id),
            )->total,
        );
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(kind: 'content', pageSize: 1, cursor: $first->nextCursor, mainCollection: $other->id),
        );
    }

    public function testMainCollectionProjectionAndFilterNeverRevealAnInaccessibleParent(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $calendar = $s->calendar('protected-main', 'private');
        $event = $s->event('independently-public');
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $s->version($calendar->id),
        );
        $api->entries->update(
            $s->owner,
            $event->id,
            $s->version($event->id),
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $api->entries->update(
            $s->owner,
            $event->id,
            $s->version($event->id),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $public = $this->reader->read(null, new CatalogueQuery(kind: 'content'));
        self::assertSame(1, $public->total);
        self::assertSame((string) $event->id, (string) $public->items[0]->id);
        self::assertNull($public->items[0]->mainCollection);
        $own = $this->reader->read($s->owner, new CatalogueQuery(kind: 'content', mainCollection: $calendar->id));
        self::assertSame(1, $own->total);
        self::assertSame((string) $calendar->id, (string) $own->items[0]->mainCollection?->id);
        foreach ([$calendar->id, Identity::create(), $event->id] as $target) {
            try {
                $this->reader->read(null, new CatalogueQuery(kind: 'content', mainCollection: $target));
                self::fail('Unavailable Main selectors must be opaque.');
            } catch (AuthorizationDenied $failure) {
                self::assertSame('resource.not_found', $failure->getMessage());
            }
        }
        $wire = CataloguePageResource::from($public);
        $item = $wire->items[0];
        self::assertSame(['mainCollection' => null], array_intersect_key($item, ['mainCollection' => true]));
        self::assertStringNotContainsString((string) $calendar->id, json_encode($wire, JSON_THROW_ON_ERROR));
    }

    public function testPublisherScopeUsesCurrentRightsBeforeCountPagingAndVersionWitness(): void
    {
        $s = $this->scenario;
        $publishingAccounts = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock]);
        $selected = $publishingAccounts->createManaged($s->owner, 'Selected publisher', 'public')->id;
        $other = $publishingAccounts->createManaged($s->owner, 'Other publisher', 'public')->id;
        $create = fn(Identity $publisher, string $slug, string $visibility = 'public')
            => $s->publications->create(
                $s->owner,
                new PublicationDraft(
                    $publisher,
                    'calendify.event',
                    'en',
                    'Scoped ' . $slug,
                    $slug,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    $visibility,
                    'published',
                    FixedTimeDefinition::date('2026-11-01'),
                ),
            );
        $one = $create($selected, 'one');
        $two = $create($selected, 'two');
        $create($selected, 'hidden', 'private');
        $create($other, 'outside');
        $first = $this->reader->read(null, new CatalogueQuery(pageSize: 1, publisher: $selected));
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $second = $this->reader->read(
            null,
            new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, publisher: $selected),
        );
        self::assertSame(2, $second->total);
        self::assertNull($second->nextCursor);
        $ids = [(string) $first->items[0]->id, (string) $second->items[0]->id];
        self::assertEqualsCanonicalizing([(string) $one->id, (string) $two->id], $ids);
        self::assertSame('content', $first->items[0]->kind);
        self::assertSame((string) $selected, (string) $first->items[0]->publisher?->id);
        self::assertSame(3, $this->reader->read($s->owner, new CatalogueQuery(publisher: $selected))->total);
        try {
            $this->reader->read(null, new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, publisher: $other));
            self::fail('A publisher continuation cannot select another publisher.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.context_changed', $failure->getMessage());
        }
        $publishingAccounts->update(
            $s->owner,
            $selected,
            '1',
            AccountPatch::empty()->withDisplayName('Updated publisher')->withBiography('')->withoutWebsite(),
        );
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(null, new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, publisher: $selected));
    }

    public function testHiddenAndUnknownPublisherScopesAreOpaqueWithoutHidingStandalonePublicContent(): void
    {
        $s = $this->scenario;
        $visible = $s->event('public-under-private-publisher');
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery(kind: 'content'))->total);
        foreach ([$s->publisher, Identity::create()] as $publisher) {
            try {
                $this->reader->read(null, new CatalogueQuery(publisher: $publisher));
                self::fail('Private or missing publisher context must refuse before disclosure.');
            } catch (AuthorizationDenied $failure) {
                self::assertSame('resource.not_found', $failure->getMessage());
            }
        }
        $page = $this->reader->read($s->owner, new CatalogueQuery(publisher: $s->publisher));
        self::assertSame(1, $page->total);
        self::assertSame((string) $visible->id, (string) $page->items[0]->id);
    }

    public function testCurrentPolicyAndRankingPrecedeTheVisiblePageAndCountAcrossKinds(): void
    {
        $s = $this->scenario;
        $event = $s->event('event');
        $collection = $s->calendar('collection');
        $private = $s->event('hidden', 'private');
        $this->edits->update(
            $s->owner,
            $event->id,
            '1',
            TypedTextPatch::entry(new PublicationText('en', 'Needle event')),
        );
        $this->edits->update(
            $s->owner,
            $collection->id,
            '1',
            TypedTextPatch::entry(new PublicationText('en', 'Calendar', 'Needle summary')),
        );
        $this->edits->update(
            $s->owner,
            $private->id,
            '1',
            TypedTextPatch::entry(new PublicationText('en', 'Needle hidden')),
        );
        $publisher = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->createManaged(
            $s->owner,
            'Needle publisher',
            'public',
        );
        $page = $this->reader->read(null, new CatalogueQuery('needle', pageSize: 1));
        self::assertSame(3, $page->total);
        self::assertCount(1, $page->items);
        self::assertNotNull($page->nextCursor);
        $items = $page->items;
        while (null !== $page->nextCursor) {
            $page = $this->reader->read(null, new CatalogueQuery('needle', pageSize: 1, cursor: $page->nextCursor));
            self::assertGreaterThanOrEqual(\count($page->items), $page->total);
            self::assertLessThanOrEqual(3, $page->total);
            self::assertTrue($page->totalIsLowerBound);
            array_push($items, ...$page->items);
        }
        // Strict and live policies share the same native relevance order.
        $strict = SyntheticDatabase::withReadPolicy(
            $s->connection,
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        try {
            $old = (new CoreFactory($strict, $s->accounts->clock))
                ->catalogueReader(str_repeat('invented-catalogue-key-', 2))->read(null, new CatalogueQuery('needle'));
            self::assertSame(array_map(static fn($item): string => $item->kind, $items),
                array_map(static fn($item): string => $item->kind, $old->items));
            self::assertSame(array_map(static fn($item): string => (string) $item->id, $items),
                array_map(static fn($item): string => (string) $item->id, $old->items));
        } finally {
            $strict->close();
        }
        // Independently rank the complete admitted fixture in SQL, without candidate limits or Core's merge.
        $ranked = $s->connection->fetchAllAssociative(
            "SELECT p.public_uuid,p.kind,
            MATCH(d.title,d.summary,d.body) AGAINST('+needle*' IN BOOLEAN MODE) score
            FROM publication_search_document d JOIN publication p ON p.id=d.publication_id
            WHERE d.locale='en' AND p.visibility='public' AND p.state='published' AND p.moderation_state='clear'
                AND MATCH(d.title,d.summary,d.body) AGAINST('+needle*' IN BOOLEAN MODE)
            UNION ALL SELECT a.public_uuid,'publisher' kind,MATCH(a.display_name) AGAINST('+needle*' IN BOOLEAN MODE) score
            FROM account a WHERE a.profile_visibility='public' AND MATCH(a.display_name) AGAINST('+needle*' IN BOOLEAN MODE)
            ORDER BY score DESC,public_uuid,kind",
        );
        self::assertSame(array_column($ranked, 'kind'), array_map(static fn($item): string => $item->kind, $items));
        self::assertSame(
            array_map(static fn(array $row): string => (string) Identity::fromBytes($row['public_uuid']), $ranked),
            array_map(static fn($item): string => (string) $item->id, $items),
        );
        self::assertSame(4, $this->reader->read($s->owner, new CatalogueQuery('needle'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('needle', kind: 'collection'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('needle', kind: 'publisher'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('needle', type: 'calendify.event'))->total);
        $this->edits->update(
            $s->owner,
            $event->id,
            '2',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(2, $this->reader->read(null, new CatalogueQuery('needle'))->total);
        foreach (['draft', 'archived'] as $state) {
            $this->edits->update(
                $s->owner,
                $event->id,
                $s->version($event->id),
                EntryPatch::in('en')->withVisibility('public')->withState($state),
            );
            self::assertSame(2, $this->reader->read(null, new CatalogueQuery('needle'))->total);
            self::assertSame(4, $this->reader->read($s->owner, new CatalogueQuery('needle'))->total);
        }
    }

    public function testWordPrefixesRequireEveryTermAndRejectInteriorFragments(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $public = $api->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Programme builder',
                'prefix-programme',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                summary: 'Build a schedule',
            ),
        );
        $api->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Programme secret',
                'prefix-private',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        foreach (
            [
                'prog' => 1,
                'gram' => 0,
                'prog sched' => 1,
                'prog missing' => 0,
                'prog -sched' => 1,
                'prog +sched' => 1,
            ] as $text => $total
        ) {
            $page = $this->reader->read(null, new CatalogueQuery($text, kind: 'content'));
            self::assertSame($total, $page->total, $text);
            if (1 === $total) {
                self::assertSame((string) $public->id, (string) $page->items[0]->id);
            }
        }
        self::assertSame(2, $this->reader->read($s->owner, new CatalogueQuery('prog', kind: 'content'))->total);
    }

    public function testWordPrefixesUseNativeShortNumericUnicodeAndUnderscoreSemantics(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $api->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                "Programme alpha_beta;ax -the don't ___ ___alpha " . str_repeat('z', 100),
                'unicode-prefixes',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                summary: 'École 12 日本語',
                body: 'Σχολείο',
            ),
        );
        foreach (
            [
                'pro',
                'gram',
                'alpha_',
                '_beta',
                '12',
                '2',
                '日',
                '本',
                'éco',
                'eco',
                'σχο',
                'χολ',
                '*',
                '12 日',
                '12 missing',
                'ax',
                'the',
                'don',
                't',
                str_repeat('z', 90),
                'alpha b',
                '___',
                '___a',
            ] as $text
        ) {
            $expression = '*' === $text
                ? ''
                : implode(
                    ' ',
                    array_map(static fn(string $word): string => '+' . $word . '*', explode(' ', $text)),
                );
            $expected = (int) $s->connection->fetchOne(
                'SELECT COUNT(*) FROM publication_search_document WHERE MATCH(title,summary,body) AGAINST(? IN BOOLEAN MODE)>0',
                [$expression],
            );
            self::assertSame(
                $expected,
                $this->reader->read(null, new CatalogueQuery($text, kind: 'content'))->total,
                $text,
            );
        }
    }

    public function testNativeCandidatesPreserveAccessAndUseEngineTokenization(): void
    {
        $s = $this->scenario;
        foreach (['Lantern ordinary', 'Préface Lantern', "don'tlantern", str_repeat('z', 100)] as $index => $title) {
            $event = $s->event('indexed-special-' . $index);
            $this->edits->update($s->owner, $event->id, '1', TypedTextPatch::entry(new PublicationText('en', $title)));
        }
        $hidden = $s->event('indexed-private', 'private');
        $this->edits->update($s->owner, $hidden->id, '1', EntryPatch::in('en')->withTitle('Lantern private'));
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-indexed-search-', 2),
            );
            foreach (['lantern', 'tlan', 'zzzzz', 'éco'] as $term) {
                $total = (int) $s->connection->fetchOne(
                    "SELECT COUNT(DISTINCT d.publication_id) FROM publication_search_document d JOIN publication p ON p.id=d.publication_id WHERE p.visibility='public' AND MATCH(d.title,d.summary,d.body) AGAINST(? IN BOOLEAN MODE)>0",
                    ['+' . $term . '*'],
                );
                $query = new CatalogueQuery($term, kind: 'content');
                $indexed = $reader->read(null, $query);
                self::assertSame($total, $indexed->total, $term);
            }
            self::assertTrue(
                array_any(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'MATCH(')
                        && str_contains(
                            $sql,
                            'FROM publication_search_document',
                        ),
                ),
            );
            self::assertSame(3, $reader->read($s->owner, new CatalogueQuery('lantern', kind: 'content'))->total);
        } finally {
            $connection->close();
        }
    }

    public function testCurrentAndFutureUseKnownReadableIntervalsBeforeCountOrderAndContinuation(): void
    {
        $s = $this->scenario;
        $s->accounts->clock->modify('2026-11-01 10:59:58');
        $day = $this->datedEvent('current-day', FixedTimeDefinition::date('2026-11-01'));
        $live = $this->datedEvent(
            'current-clock',
            FixedTimeDefinition::zoned('2026-11-01T09:00:00', '2026-11-01T11:00:00', 'UTC'),
        );
        $this->datedEvent(
            'ended-clock',
            FixedTimeDefinition::zoned('2026-11-01T09:00:00', '2026-11-01T10:00:00', 'UTC'),
        );
        $next = $this->datedEvent(
            'next-clock',
            FixedTimeDefinition::zoned('2026-11-01T11:00:00', '2026-11-01T12:00:00', 'UTC'),
        );
        $this->datedEvent('unknown-end', FixedTimeDefinition::zoned('2026-11-01T09:00:00', null, 'UTC'));
        $this->datedEvent(
            'private-current',
            FixedTimeDefinition::zoned('2026-11-01T08:00:00', '2026-11-01T12:00:00', 'UTC'),
            'private',
        );
        $query = static fn(?string $cursor = null): CatalogueQuery => new CatalogueQuery(
            kind: 'content',
            sort: 'date',
            pageSize: 1,
            cursor: $cursor,
            timeState: 'current',
        );
        $first = $this->reader->read(null, $query());
        self::assertSame(2, $first->total);
        self::assertSame((string) $day, (string) $first->items[0]->id);
        self::assertNotNull($first->nextCursor);
        $s->accounts->clock->sleep(1);
        $second = $this->reader->read(null, $query($first->nextCursor));
        self::assertSame((string) $live, (string) $second->items[0]->id);
        self::assertSame('2026-11-01 09:00:00.000000', $second->items[0]->firstAppointment?->startUtc);
        self::assertNull($second->nextCursor);
        self::assertSame(
            3,
            $this->reader->read($s->owner, new CatalogueQuery(kind: 'content', timeState: 'current'))->total,
        );
        $future = $this->reader->read(null, new CatalogueQuery(kind: 'content', sort: 'date', timeState: 'future'));
        self::assertSame(1, $future->total);
        self::assertSame((string) $next, (string) $future->items[0]->id);
        self::assertSame(
            3,
            $this->reader->read(null, new CatalogueQuery(kind: 'content', timeState: 'upcoming'))->total,
        );
        self::assertSame(
            0,
            $this->reader->read(
                null,
                new CatalogueQuery(timeState: 'current', dates: new CatalogueDateFilter('2026-11-02', '2026-11-02')),
            )->total,
        );
        $s->accounts->clock->modify('2026-11-01 11:00:00');
        self::assertSame([(string) $day, (string) $next],
            array_map(static fn($item): string => (string) $item->id,
                $this->reader->read(
                    null,
                    new CatalogueQuery(kind: 'content', sort: 'date', timeState: 'current'),
                )->items));
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(null, $query($first->nextCursor));
    }

    private function datedEvent(string $slug, FixedTimeDefinition $time, string $visibility = 'public'): Identity
    {
        $s = $this->scenario;

        return (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.event', 'en', 'Invented ' . $slug, $slug,
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', $visibility, 'published', $time,
            ),
        )->id;
    }

    public function testCurrentCollectionsUseReadableAppointmentsRatherThanTheirEnvelopeAndSharedRecurrence(): void
    {
        $s = $this->scenario;
        $s->accounts->clock->modify('2026-11-05 10:00:00');
        $calendar = $s->calendar('current-gap');
        foreach (
            [
                $this->datedEvent('current-before-gap', FixedTimeDefinition::date('2026-11-01')),
                $this->datedEvent('current-after-gap', FixedTimeDefinition::date('2026-11-10')),
                $this->datedEvent('current-private-gap', FixedTimeDefinition::date('2026-11-05'), 'private'),
            ] as $event
        ) {
            (new CoreFactory($s->connection, $s->accounts->clock))->resources()->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event),
                $s->version($calendar->id),
            );
        }
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', timeState: 'current'))->total,
        );
        self::assertSame(
            1,
            $this->reader->read($s->owner, new CatalogueQuery(kind: 'collection', timeState: 'current'))->total,
        );
        self::assertSame(
            1,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', timeState: 'future'))->total,
        );
        $repeat = $this->datedEvent(
            'current-recurring',
            FixedTimeDefinition::date('2026-11-01')->repeating('WEEKLY', count: 3),
        );
        $s->accounts->clock->modify('2026-11-08 10:00:00');
        self::assertSame(
            (string) $repeat,
            (string) $this->reader->read(null, new CatalogueQuery(timeState: 'current'))->items[0]->id,
        );
        $rule = $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($repeat)]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'date:2026-11-08',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(timeState: 'current'))->total);
        self::assertSame(2, $this->reader->read(null, new CatalogueQuery(kind: 'content', timeState: 'future'))->total);
    }

    public function testEffectiveFallbackEmptyFieldsAndLiteralTermsMatchBeforeRanking(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $this->edits->update(
            $s->owner,
            $event->id,
            '1',
            TypedTextPatch::entry(new PublicationText('en', 'Tree', 'Ginkgo summary', 'Pine body with 100%_literal')),
        );
        $this->edits->update(
            $s->owner,
            $event->id,
            '2',
            TypedTextPatch::entry(new PublicationText('de', 'Baum', null, '')),
        );
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('pine', locale: 'en'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('pine', locale: 'en-US'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('pine', locale: 'fr-CA'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('ginkgo', locale: 'de'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('pine', locale: 'de'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('pine', locale: 'de-AT'))->total);
        $fallback = $this->reader->read(null, new CatalogueQuery('ginkgo', locale: 'de-AT'));
        self::assertSame(1, $fallback->total);
        self::assertSame('Baum', $fallback->items[0]->title);
        self::assertSame('de', $fallback->items[0]->titleLocale);
        self::assertSame('Ginkgo summary', $fallback->items[0]->summary);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('100%_literal'))->total);
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery('100%_different'))->total);
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery("' OR 1=1 --"))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery('PINE tree'))->total);
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery('pine missing'))->total);
    }

    public function testNativeContinuationAllowsHiddenAndVisibleChangesUnderStrictConfiguration(): void
    {
        $s = $this->scenario;
        $connection = SyntheticDatabase::withReadPolicy(
            $s->connection,
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $this->reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
            str_repeat('invented-catalogue-key-', 2),
        );
        try {
            $one = $s->event('one');
            $s->event('two');
            $hidden = $s->event('hidden', 'private');
            $first = $this->reader->read(null, new CatalogueQuery('invented', kind: 'content', pageSize: 1));
            self::assertSame(2, $first->total);
            self::assertNotNull($first->nextCursor);
            // An audience change that stays hidden does not change the native scoring corpus.
            $this->edits->update($s->owner, $hidden->id, '1', EntryPatch::in('en')->withVisibility('registered'));
            $next = $this->reader->read(
                null,
                new CatalogueQuery('invented', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
            );
            self::assertGreaterThanOrEqual(\count($next->items), $next->total);
            self::assertLessThanOrEqual(2, $next->total);
            self::assertTrue($next->totalIsLowerBound);
            self::assertCount(1, $next->items);
            self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
            $this->edits->update($s->owner, $one->id, '1', EntryPatch::in('en')->withTitle('Invented changed name'));
            $changed = $this->reader->read(
                null,
                new CatalogueQuery('invented', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
            );
            self::assertLessThanOrEqual(1, \count($changed->items));
            self::assertNotContains(
                (string) $hidden->id,
                array_map(static fn($item): string => (string) $item->id, $changed->items),
            );
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    public function testPopularUsesCurrentPublicSubscriberAggregateBeforePagingAndIgnoresHiddenChanges(): void
    {
        $s = $this->scenario;
        $popular = $s->calendar('popular');
        $other = $s->calendar('other');
        $hidden = $s->calendar('hidden-popular', 'private');
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $marks = $factory->personalMarks();
        $alice = $s->accounts->active('Alice', 'popular-alice@example.invalid');
        $bob = $s->accounts->active('Bob', 'popular-bob@example.invalid');
        $marks->set($alice, $popular->id, 'follow', true);
        $marks->set($bob, $popular->id, 'follow', true);
        $marks->set($alice, $other->id, 'follow', true);
        $marks->set($s->owner, $hidden->id, 'follow', true);
        $first = $this->reader->read(null, new CatalogueQuery(kind: 'collection', sort: 'popular', pageSize: 1));
        self::assertSame(2, $first->total);
        self::assertSame((string) $popular->id, (string) $first->items[0]->id);
        self::assertNotNull($first->nextCursor);
        $marks->set($s->owner, $hidden->id, 'follow', false);
        $marks->set($bob, $other->id, 'like', true); // Private favorites do not contribute to public popularity.
        $next = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'collection', sort: 'popular', pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame((string) $other->id, (string) $next->items[0]->id);
        $marks->set($bob, $popular->id, 'follow', false);
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(kind: 'collection', sort: 'popular', pageSize: 1, cursor: $first->nextCursor),
        );
    }

    public function testSeededRandomPagesAreCompleteStablePrivateSafeAndBoundToSeed(): void
    {
        $s = $this->scenario;
        $ids = [];
        for ($index = 0; $index < 7; ++$index) {
            $ids[] = (string) $s->event('random-' . $index)->id;
        }
        $hidden = $s->event('hidden-random', 'private');
        $read = fn(?string $cursor = null, string $seed = 'example-seed-0001')
            => $this->reader->read(
                null,
                new CatalogueQuery(kind: 'content', sort: 'random', pageSize: 2, cursor: $cursor, seed: $seed),
            );
        $first = $read();
        self::assertSame(7, $first->total);
        self::assertNotNull($first->nextCursor);
        self::assertEquals($first, $read());
        $this->edits->update($s->owner, $hidden->id, '1', EntryPatch::in('en')->withTitle('Changed private random'));
        $actual = [];
        $page = $first;
        do {
            array_push($actual, ...array_map(static fn($item): string => (string) $item->id, $page->items));
            $cursor = $page->nextCursor;
            $page = null === $cursor ? $page : $read($cursor);
        } while (null !== $cursor);
        self::assertCount(7, $actual);
        self::assertEqualsCanonicalizing($ids, $actual);
        $this->expectExceptionMessage('cursor.context_changed');
        $read($first->nextCursor, 'example-seed-0002');
    }

    public function testPopularAndRandomKeepBatchedReadsAndFullDtoPagesBeyondTwoAdmissionBatches(): void
    {
        $s = $this->scenario;
        $ids = [];
        for ($index = 0; $index < 1000; ++$index) {
            $ids[] = (string) $s->calendar('ranked-batch-' . $index)->id;
        }
        // Cross three 500-row admission batches and two scalar candidate queries,
        // retaining the normal 1000-collections-per-publisher limit.
        $resources = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $second = $resources->accounts->createManaged($s->owner, 'Invented second ranking publisher', 'public');
        $ids[] = (string) $resources->collections->create(
            $s->owner,
            new PublicationDraft(
                $second->id, 'calendify.calendar', 'en', 'Invented calendar', 'last-ranked-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        )->id;
        // The best popular result must arrive after the retained frontier exists.
        sort($ids, \SORT_STRING);
        $last = Identity::fromString($ids[array_key_last($ids)]);
        $bob = $s->accounts->active('BatchReader', 'ranked-batch@example.invalid');
        (new CoreFactory($s->connection, $s->accounts->clock))->personalMarks()->set($bob, $last, 'follow', true);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-sort-batches-', 2),
            );
            foreach (['popular', 'random'] as $sort) {
                $recording->statements = [];
                $started = hrtime(true);
                $page = $reader->read(
                    null,
                    new CatalogueQuery(kind: 'collection', sort: $sort, pageSize: 100, seed: 'example-seed-0001'),
                );
                self::assertLessThan(750, (hrtime(true) - $started) / 1000000);
                self::assertSame(1000, $page->total);
                self::assertTrue($page->totalIsLowerBound);
                self::assertCount(100, $page->items);
                self::assertNotNull($page->nextCursor);
                self::assertCount(
                    2,
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_starts_with($sql, 'SELECT p.public_uuid,p.version,'),
                    ),
                );
                self::assertCount(
                    'popular' === $sort ? 3 : 1,
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_starts_with(
                            $sql,
                            'SELECT targets.collection_id,COUNT(DISTINCT',
                        ),
                    ),
                );
                if ('popular' === $sort) {
                    self::assertSame((string) $last, (string) $page->items[0]->id);
                }
                $next = $reader->read(
                    null,
                    new CatalogueQuery(
                        kind: 'collection',
                        sort: $sort,
                        pageSize: 100,
                        seed: 'example-seed-0001',
                        cursor: $page->nextCursor,
                    ),
                );
                self::assertSame(1000, $next->total);
                self::assertTrue($next->totalIsLowerBound);
                self::assertCount(100, $next->items);
                self::assertCount(
                    200,
                    array_unique(
                        array_map(static fn($item): string => (string) $item->id, [...$page->items, ...$next->items]),
                    ),
                );
            }
        } finally {
            $connection->close();
        }
    }

    public function testDateGapsAndPrivateAppointmentsCannotMakePublicCollectionHits(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $calendar = $s->calendar();
        $s->calendar('empty');
        $one = $this->datedEvent('one', FixedTimeDefinition::date('2026-11-01'));
        $ten = $this->datedEvent('ten', FixedTimeDefinition::date('2026-11-10'));
        $private = $this->datedEvent('private', FixedTimeDefinition::date('2026-11-05'), 'private');
        foreach ([$one, $ten, $private] as $id) {
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $id),
                $s->version($calendar->id),
            );
        }
        $day = new CatalogueDateFilter('2026-11-05', '2026-11-05');
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(dates: $day))->total);
        self::assertSame(2, $this->reader->read($s->owner, new CatalogueQuery(dates: $day))->total);
        self::assertSame(
            1,
            $this->reader->read(
                null,
                new CatalogueQuery(kind: 'collection', dates: new CatalogueDateFilter('2026-11-01', '2026-11-05')),
            )->total,
        );
        $first = $this->reader->read(
            null,
            new CatalogueQuery(dates: new CatalogueDateFilter('2026-11-01', '2026-11-10'), pageSize: 1),
        );
        self::assertSame(3, $first->total);
        self::assertNotNull($first->nextCursor);
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(
                dates: new CatalogueDateFilter('2026-11-01', '2026-11-05'),
                pageSize: 1,
                cursor: $first->nextCursor,
            ),
        );
    }

    public function testGlobalDatesNeverInventProgrammeAnchorsEvenWhenTheOwnerHasStartedTheProgramme(): void
    {
        $s = $this->scenario;
        $core = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $core->resources();
        $programme = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.programme', 'en', 'Relative only', 'date-relative-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        )->id;
        $api->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.entry',
                'en',
                'Relative entry',
                'date-relative-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(4),
                context: $programme,
                contextVersion: $s->version($programme),
            ),
        );
        $calendar = $s->calendar('date-absolute-calendar')->id;
        $event = $this->datedEvent('date-absolute-event', FixedTimeDefinition::date('2026-11-05'));
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar, $event),
            $s->version($calendar),
        );
        $core->programmeRuns()->start($s->owner, Identity::create(), $programme, '2026-11-01', 'UTC');
        foreach (['controlled_writes', 'verify_on_read'] as $policy) {
            $configured = SyntheticDatabase::withReadPolicy(
                $s->connection,
                new ReadPolicy(FreshnessPolicy::from($policy)),
            );
            try {
                $reader = (new CoreFactory($configured, $s->accounts->clock))->catalogueReader(
                    str_repeat('global-dates-', 4),
                );
                foreach (['collection' => $calendar, 'content' => $event] as $kind => $expected) {
                    $page = $reader->read(
                        $s->owner,
                        new CatalogueQuery(kind: $kind, dates: new CatalogueDateFilter('2026-11-05', '2026-11-05')),
                    );
                    self::assertSame(1, $page->total);
                    self::assertSame([(string) $expected],
                        array_map(static fn($item): string => (string) $item->id, $page->items));
                }
            } finally {
                $configured->close();
            }
        }
    }

    public function testFiniteDatePrefilterPreservesViewerBoundariesOverridesAndStrictSourceChecks(): void
    {
        $s = $this->scenario;
        $this->datedEvent('before-viewer-day', FixedTimeDefinition::zoned('2026-11-05T04:59:59.999999', null, 'UTC'));
        $point = $this->datedEvent('at-viewer-day', FixedTimeDefinition::zoned('2026-11-05T05:00:00', null, 'UTC'));
        $this->datedEvent('after-viewer-day', FixedTimeDefinition::zoned('2026-11-06T05:00:00', null, 'UTC'));
        $overlap = $this->datedEvent(
            'overlapping-viewer-day',
            FixedTimeDefinition::zoned('2026-11-04T20:00:00', '2026-11-05T06:00:00', 'UTC'),
        );
        $date = $this->datedEvent('civil-viewer-day', FixedTimeDefinition::date('2026-11-05'));
        $recurring = $this->datedEvent(
            'recurring-viewer-day',
            FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
        );
        $moved = $this->datedEvent('moved-viewer-day', FixedTimeDefinition::date('2020-01-01'));
        $rule = $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($moved)]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'move',
            'replacement_shape' => 'date',
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-06',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-date-prefilter-', 2),
            );
            foreach (['controlled_writes', 'verify_on_read'] as $policy) {
                $configured = SyntheticDatabase::withReadPolicy(
                    $connection,
                    new ReadPolicy(FreshnessPolicy::from($policy)),
                );
                $reader = (new CoreFactory($configured, $s->accounts->clock))->catalogueReader(
                    str_repeat('invented-date-prefilter-', 2),
                );
                $recording->statements = [];
                foreach (['overlap', 'starts'] as $mode) {
                    $page = $reader->read(
                        null,
                        new CatalogueQuery(
                            kind: 'content', dates: new CatalogueDateFilter(
                                '2026-11-05',
                                '2026-11-05',
                                'America/New_York',
                                $mode,
                            ),
                        ),
                    );
                    $expected = [$point, $date, $recurring, $moved];
                    if ('overlap' === $mode) {
                        $expected[] = $overlap;
                    }
                    self::assertEqualsCanonicalizing(
                        array_map(strval(...), $expected),
                        array_map(static fn($item): string => (string) $item->id, $page->items),
                    );
                    self::assertSame(\count($expected), $page->total);
                }
                /** @var list<string> $captured SQL middleware updates this recorder outside the reader contract. */
                $captured = $recording->statements;
                $prefilters = array_filter(
                    $captured,
                    static fn(string $sql): bool => str_contains($sql, 'matches_time FROM time_rule'),
                );
                self::assertSame(
                    'controlled_writes' === $policy,
                    [] !== $prefilters,
                    'Strict source verification retains canonical preparation.',
                );
                $fixedTimes = array_filter(
                    $captured,
                    static fn(string $sql): bool => str_contains($sql, 'single_rule.rule_id'),
                );
                self::assertSame(
                    'controlled_writes' === $policy,
                    [] !== $fixedTimes,
                    'Strict source verification never consumes maintained fixed times directly.',
                );
            }
        } finally {
            $connection->close();
        }
    }

    public function testRecurringOccurrencesAndMovedExcludedExceptionsUseTheSharedEvaluator(): void
    {
        $s = $this->scenario;
        $event = $this->datedEvent('weekly', FixedTimeDefinition::date('2026-11-01')->repeating('WEEKLY', count: 3));
        $day = static fn(string $date): CatalogueQuery => new CatalogueQuery(
            dates: new CatalogueDateFilter(
                $date, $date,
            ),
        );
        self::assertSame(1, $this->reader->read(null, $day('2026-11-08'))->total);
        self::assertSame(0, $this->reader->read(null, $day('2026-11-05'))->total);
        $rule = $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($event)]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'date:2026-11-08',
            'action' => 'move',
            'replacement_shape' => 'date',
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-06',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        self::assertSame(0, $this->reader->read(null, $day('2026-11-08'))->total);
        self::assertSame(1, $this->reader->read(null, $day('2026-11-05'))->total);
        $s->connection->executeStatement(
            "UPDATE occurrence_override SET action='exclude',replacement_shape=NULL,start_date=NULL,end_date=NULL",
        );
        self::assertSame(0, $this->reader->read(null, $day('2026-11-05'))->total);
        self::assertSame(1, $this->reader->read(null, $day('2026-11-15'))->total);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
    }

    public function testFiniteCollectionDateOrderRetainsNestedOverridesRecurrenceAndPrivateTimes(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock, types: [
            new EventType(),
            new CalendarType(),
            new RepeatableCollectionType(),
        ]);
        $api = $factory->resources();
        $reader = $factory->catalogueReader(str_repeat('invented-nested-date-order-', 2));
        $root = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'example.repeatable', 'en', 'Finite date order', 'finite-order-root',
                '{"schema":"urn:example:repeatable:1","data":{}}', 'public', 'published',
            ),
        );
        $nested = $s->calendar('finite-order-nested');
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($root->id, $nested->id),
            $s->version($root->id),
        );
        for ($index = 0; $index < 201; ++$index) {
            $event = $this->datedEvent('outside-finite-order-' . $index, FixedTimeDefinition::date('2020-01-01'));
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($root->id, $event),
                $s->version($root->id),
            );
        }
        $private = $this->datedEvent(
            'private-finite-order',
            FixedTimeDefinition::zoned('2026-11-05T04:00:00', null, 'UTC'),
            'private',
        );
        $recurring = $this->datedEvent(
            'repeated-finite-order',
            FixedTimeDefinition::zoned('2026-11-01T08:00:00', null, 'UTC')->repeating('DAILY', count: 5),
        );
        foreach ([[$root->id, $private], [$nested->id, $recurring]] as [$parent, $event]) {
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($parent, $event),
                $s->version($parent),
            );
        }
        $moved = $this->datedEvent(
            'moved-finite-order',
            FixedTimeDefinition::zoned('2020-01-01T06:00:00', null, 'UTC'),
        );
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($nested->id, $moved),
            $s->version($nested->id),
        );
        $rule = $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($moved)]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'move',
            'replacement_shape' => 'zoned',
            'start_utc' => '2026-11-05 06:00:00.000000',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        foreach (['controlled_writes', 'verify_on_read'] as $policy) {
            $configured = SyntheticDatabase::withReadPolicy(
                $s->connection,
                new ReadPolicy(FreshnessPolicy::from($policy)),
            );
            $reader = (new CoreFactory($configured, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-search-key-', 2),
            );
            foreach (['overlap', 'starts'] as $mode) {
                $filter = new CatalogueDateFilter('2026-11-05', '2026-11-05', mode: $mode);
                $page = $reader->read(
                    null,
                    new CatalogueQuery(kind: 'collection', sort: 'date', pageSize: 1, dates: $filter),
                );
                self::assertSame(2, $page->total);
                self::assertSame('2026-11-05 06:00:00.000000', $page->items[0]->firstAppointment?->startUtc);
                self::assertNotNull($page->nextCursor);
                $next = $reader->read(
                    null,
                    new CatalogueQuery(
                        kind: 'collection',
                        sort: 'date',
                        pageSize: 1,
                        cursor: $page->nextCursor,
                        dates: $filter,
                    ),
                );
                self::assertEqualsCanonicalizing([(string) $root->id, (string) $nested->id],
                    [(string) $page->items[0]->id, (string) $next->items[0]->id]);
                self::assertNull($next->nextCursor);
                $owner = $reader->read($s->owner, new CatalogueQuery(kind: 'collection', sort: 'date', dates: $filter));
                self::assertSame((string) $root->id, (string) $owner->items[0]->id);
                self::assertSame('2026-11-05 04:00:00.000000', $owner->items[0]->firstAppointment?->startUtc);
            }
        }
    }

    public function testCurrentTimeSelectionKeepsMovedFixedUnitsAndMissingProviderRefusals(): void
    {
        $s = $this->scenario;
        $s->accounts->clock->modify('2026-11-05 10:00:00');
        $event = $this->datedEvent('moved-fixed', FixedTimeDefinition::date('2020-01-01'));
        $rule = $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($event)]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'move',
            'replacement_shape' => 'date',
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-06',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        foreach (['controlled_writes', 'verify_on_read'] as $policy) {
            $configured = SyntheticDatabase::withReadPolicy(
                $s->connection,
                new ReadPolicy(FreshnessPolicy::from($policy)),
            );
            $this->reader = (new CoreFactory($configured, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-search-key-', 2),
            );
            $page = $this->reader->read(null, new CatalogueQuery(kind: 'content', timeState: 'current'));
            self::assertSame([(string) $event],
                array_map(static fn($item): string => (string) $item->id, $page->items),
            );
        }
        $s->connection->executeStatement('DELETE FROM occurrence_override WHERE rule_id=?', [$rule]);
        $reader = (new CoreFactory($s->connection, $s->accounts->clock, rules: []))->catalogueReader(
            str_repeat('invented-search-key-', 2),
        );
        $this->expectExceptionMessage('time.provider_unavailable');
        $reader->read(null, new CatalogueQuery(kind: 'content', timeState: 'current'));
    }

    public function testDateSelectionRespectsViewerStartsAndRefusesUnavailableTimeOrMaintenance(): void
    {
        $s = $this->scenario;
        $this->datedEvent('overnight', FixedTimeDefinition::zoned('2026-11-04T23:00:00', '2026-11-05T02:00:00', 'UTC'));
        self::assertSame(
            1,
            $this->reader->read(
                null,
                new CatalogueQuery(dates: new CatalogueDateFilter('2026-11-05', '2026-11-05')),
            )->total,
        );
        self::assertSame(
            0,
            $this->reader->read(
                null,
                new CatalogueQuery(dates: new CatalogueDateFilter('2026-11-05', '2026-11-05', mode: 'starts')),
            )->total,
        );
        self::assertSame(
            1,
            $this->reader->read(
                null,
                new CatalogueQuery(
                    dates: new CatalogueDateFilter('2026-11-05', '2026-11-05', 'Europe/Berlin', 'starts'),
                ),
            )->total,
        );
        $calendar = $s->calendar();
        $s->connection->update(
            'calendar_read_maintenance',
            ['maintenance' => 1, 'epoch' => Identity::create()->bytes()],
            ['root_id' => $s->internal($calendar->id)],
            ['epoch' => ParameterType::BINARY],
        );
        try {
            $this->reader->read(
                null,
                new CatalogueQuery(kind: 'collection', dates: new CatalogueDateFilter('2026-11-05', '2026-11-05')),
            );
            self::fail('Scoped maintenance must refuse the whole page.');
        } catch (DomainException $failure) {
            self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
        }
        $s->connection->executeStatement(
            "UPDATE core_installation SET time_data_version='invented-outdated-time-data' WHERE id=1",
        );
        $this->expectExceptionMessage('time.data_upgrade_required');
        $this->reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter('2026-11-05', '2026-11-05')));
    }

    public function testOpenDatesFindDistantReadableOccurrencesAndUseExclusiveBeforeBounds(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $calendar = $s->calendar();
        $remote = $this->datedEvent('sparse', FixedTimeDefinition::date('2026-01-01')->repeating('YEARLY', 366, 2));
        $private = $this->datedEvent('private-remote', FixedTimeDefinition::date('2500-01-01'), 'private');
        foreach ([$remote, $private] as $id) {
            $factory->resources()->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $id),
                $s->version($calendar->id),
            );
        }
        self::assertSame(
            2,
            $this->reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter('2200-01-01')))->total,
        );
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter('2393-01-01')))->total,
        );
        self::assertSame(
            2,
            $this->reader->read($s->owner, new CatalogueQuery(dates: new CatalogueDateFilter('2393-01-01')))->total,
        );
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter(before: '2026-01-01')))->total,
        );
        self::assertSame(
            2,
            $this->reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter(before: '2026-01-02')))->total,
        );
        $this->edits->update(
            $s->owner,
            $remote,
            $s->version($remote),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter('2200-01-01')))->total,
        );
    }

    public function testOpenDateProviderCapabilityRefusesInsteadOfReturningEmpty(): void
    {
        $s = $this->scenario;
        $s->event();
        $provider = new ControlledTimeProvider();
        $reader = (new CoreFactory($s->connection, $s->accounts->clock, rules: [$provider]))->catalogueReader(
            str_repeat('invented-search-key-', 2),
        );
        self::assertSame(
            1,
            $reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter('2026-11-01', '2026-11-01')))->total,
        );
        try {
            $reader->read(null, new CatalogueQuery(dates: new CatalogueDateFilter('2026-11-01')));
            self::fail('Missing open-search capability cannot be a successful empty.');
        } catch (DomainException $failure) {
            self::assertSame('time.search_capability_unavailable', $failure->getMessage());
        }
        $this->datedEvent('infinite', FixedTimeDefinition::date('2000-01-01')->repeating('DAILY'));
    }

    public function testDateOrderUsesReadableAppointmentsInsteadOfStoredCollectionEnvelopeAndKeepsUndatedResults(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $calendar = $s->calendar();
        $empty = $s->calendar('empty-date-sort');
        $publisher = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->createManaged(
            $s->owner,
            'Public date-sort publisher',
            'public',
        );
        $publishingAccounts = $this->reader->read(null, new CatalogueQuery(kind: 'publisher', sort: 'date'));
        self::assertSame(1, $publishingAccounts->total);
        self::assertSame((string) $publisher->id, (string) $publishingAccounts->items[0]->id);
        self::assertNull($publishingAccounts->items[0]->firstAppointment);
        $early = $this->datedEvent('early-sort', FixedTimeDefinition::date('2026-11-01'));
        $late = $this->datedEvent('late-sort', FixedTimeDefinition::date('2026-11-10'));
        $hidden = $this->datedEvent('private-sort', FixedTimeDefinition::date('1900-01-01'), 'private');
        foreach ([$late, $hidden, $early] as $id) {
            $factory->resources()->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $id),
                $s->version($calendar->id),
            );
        }
        $first = $this->reader->read(null, new CatalogueQuery(kind: 'collection', sort: 'date', pageSize: 1));
        self::assertSame(2, $first->total);
        self::assertSame((string) $calendar->id, (string) $first->items[0]->id);
        self::assertSame('2026-11-01', $first->items[0]->firstAppointment?->startDate);
        self::assertNotNull($first->nextCursor);
        self::assertSame(
            '1900-01-01',
            $this->reader->read(
                $s->owner,
                new CatalogueQuery(kind: 'collection', sort: 'date'),
            )->items[0]->firstAppointment?->startDate,
        );
        $gap = new CatalogueDateFilter('2026-11-05', '2026-11-05');
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', sort: 'date', dates: $gap))->total,
        );
        $day = new CatalogueDateFilter('2026-11-10', '2026-11-10');
        self::assertSame(
            '2026-11-10',
            $this->reader->read(
                null,
                new CatalogueQuery(kind: 'collection', sort: 'date', dates: $day),
            )->items[0]->firstAppointment?->startDate,
        );
        $this->changeSortTime($hidden, FixedTimeDefinition::date('1850-01-01'));
        $next = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'collection', sort: 'date', pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame((string) $empty->id, (string) $next->items[0]->id);
        self::assertNull($next->items[0]->firstAppointment);
        // The first start is unchanged, but its returned end changed and must invalidate the witness.
        $this->changeSortTime($early, FixedTimeDefinition::date('2026-11-01', '2026-11-03'));
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(kind: 'collection', sort: 'date', pageSize: 1, cursor: $first->nextCursor),
        );
    }

    private function changeSortTime(Identity $publication, FixedTimeDefinition $time): void
    {
        $s = $this->scenario;
        $rule = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$s->internal($publication)],
            ),
        );
        $this->edits->update(
            $s->owner,
            $publication,
            $s->version($publication),
            EntryPatch::in('en')->withFixedTime($time, series: $rule),
        );
    }

    public function testDateOrderUsesSharedViewerOrderAndExactMicrosecondsWhileDateTruthStaysCivil(): void
    {
        $date = $this->datedEvent('civil-sort', FixedTimeDefinition::date('2026-11-01'));
        $first = $this->datedEvent('clock-sort', FixedTimeDefinition::zoned('2026-11-01T08:00:00', null, 'UTC'));
        $micro = $this->datedEvent('micro-sort', FixedTimeDefinition::zoned('2026-11-01T08:00:00.000001', null, 'UTC'));
        $ids = static fn($page): array => array_map(static fn($item): string => (string) $item->id, $page->items);
        $newYork = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'content', sort: 'date', timezone: 'America/New_York'),
        );
        self::assertSame([(string) $date, (string) $first, (string) $micro], $ids($newYork));
        self::assertSame('2026-11-01', $newYork->items[0]->firstAppointment?->startDate);
        $honolulu = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'content', sort: 'date', timezone: 'Pacific/Honolulu'),
        );
        self::assertSame([(string) $first, (string) $micro, (string) $date], $ids($honolulu));
        self::assertSame('2026-11-01 08:00:00.000001', $honolulu->items[1]->firstAppointment?->startUtc);
        $page = $this->reader->read(
            null,
            new CatalogueQuery(kind: 'content', sort: 'date', pageSize: 1, timezone: 'Pacific/Honolulu'),
        );
        self::assertNotNull($page->nextCursor);
        $next = $this->reader->read(
            null,
            new CatalogueQuery(
                kind: 'content',
                sort: 'date',
                pageSize: 1,
                cursor: $page->nextCursor,
                timezone: 'Pacific/Honolulu',
            ),
        );
        self::assertSame((string) $micro, (string) $next->items[0]->id);
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(
                kind: 'content',
                sort: 'date',
                pageSize: 1,
                cursor: $page->nextCursor,
                timezone: 'America/New_York',
            ),
        );
    }

    public function testDateOrderOfInfiniteRecurrenceUsesSharedExceptionsAndRefusesUnavailableCapabilities(): void
    {
        $s = $this->scenario;
        $event = $this->datedEvent('infinite-date-sort', FixedTimeDefinition::date('2000-01-01')->repeating('DAILY'));
        self::assertSame(
            '2000-01-01',
            $this->reader->read(
                null,
                new CatalogueQuery(sort: 'date', kind: 'content'),
            )->items[0]->firstAppointment?->startDate,
        );
        $rule = $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($event)]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'move',
            'replacement_shape' => 'date',
            'start_date' => '2090-01-01',
            'end_date' => '2090-01-02',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        self::assertSame(
            '2000-01-02',
            $this->reader->read(
                null,
                new CatalogueQuery(sort: 'date', kind: 'content'),
            )->items[0]->firstAppointment?->startDate,
        );
        $this->datedEvent('unsupported-date-sort', FixedTimeDefinition::date('2060-01-01'));
        $provider = new ControlledTimeProvider();
        $reader = (new CoreFactory($s->connection, $s->accounts->clock, rules: [$provider]))->catalogueReader(
            str_repeat('invented-date-sort-', 2),
        );
        self::assertSame(
            1,
            $reader->read(
                null,
                new CatalogueQuery(
                    'unsupported-date-sort', sort: 'date', dates: new CatalogueDateFilter(
                        '2060-01-01',
                        '2060-01-01',
                    ),
                ),
            )->total,
        );
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
        $this->expectExceptionMessage('time.search_capability_unavailable');
        $reader->read(null, new CatalogueQuery('unsupported-date-sort', sort: 'date'));
    }

    public function testDateOrderRetainsFullDtoPagesAcrossMoreThanTwoAdmissionBatches(): void
    {
        $s = $this->scenario;
        for ($index = 0; $index < 1000; ++$index) {
            $s->event('date-sort-batch-' . $index);
        }
        $early = $this->datedEvent('last-created-first-date', FixedTimeDefinition::date('1900-01-01'));
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-date-batch-', 2),
            );
            $started = hrtime(true);
            $page = $reader->read(null, new CatalogueQuery(kind: 'content', sort: 'date', pageSize: 100));
            self::assertLessThan(750, (hrtime(true) - $started) / 1000000);
            self::assertSame(1000, $page->total);
            self::assertTrue($page->totalIsLowerBound);
            self::assertCount(100, $page->items);
            self::assertNotNull($page->nextCursor);
            self::assertSame((string) $early, (string) $page->items[0]->id);
            self::assertSame('1900-01-01', $page->items[0]->firstAppointment?->startDate);
            self::assertCount(
                2,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT p.public_uuid,p.version,'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testCanonicalScheduleSetsFilterBeforePagingAndDoNotVetoGlobalReadableSessions(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $event = $s->event();
        $roots = [];
        foreach (['alpha', 'beta'] as $name) {
            $roots[] = $api->collections->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.schedule',
                    'en',
                    'Invented ' . $name,
                    'scope-' . $name,
                    '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                    'public',
                    'published',
                    context: $event->id,
                    contextVersion: $s->version($event->id),
                ),
            )->id;
        }
        $contents = [];
        foreach ([$roots[0], $roots[1], $roots[0]] as $index => $root) {
            $created = $api->entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.session',
                    'en',
                    'Invented scoped session ' . $index,
                    'scoped-session-' . $index,
                    '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                    context: $root,
                    contextVersion: $s->version($root),
                ),
            )->id;
            $contents[] = $created;
            $api->entries->update(
                $s->owner,
                $created,
                $s->version($created),
                EntryPatch::in('en')->withInheritanceMode('locked'),
            );
        }
        $api->entries->update(
            $s->owner,
            $contents[2],
            $s->version($contents[2]),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(2, $this->reader->read(null, new CatalogueQuery(type: 'calendify.session'))->total);
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery(schedules: [$roots[0]]))->total);
        self::assertSame(2, $this->reader->read($s->owner, new CatalogueQuery(schedules: [$roots[0]]))->total);
        $first = $this->reader->read(null, new CatalogueQuery(schedules: $roots, pageSize: 1));
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $api->entries->update(
            $s->owner,
            $contents[2],
            $s->version($contents[2]),
            EntryPatch::in('en')->withTitle('Invisible scope change'),
        );
        $second = $this->reader->read(
            null,
            new CatalogueQuery(schedules: [$roots[1], $roots[0], $roots[1]], pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame(2, $second->total);
        self::assertNotSame((string) $first->items[0]->id, (string) $second->items[0]->id);
        $calendar = $s->calendar();
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $contents[0]),
            $s->version($calendar->id),
        );
        try {
            $this->reader->read(null, new CatalogueQuery(schedules: [$calendar->id]));
            self::fail('An optional calendar membership cannot define canonical schedule scope.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('catalogue.invalid_schedule_scope', $failure->getMessage());
        }
        $api->collections->update(
            $s->owner,
            $roots[0],
            $s->version($roots[0]),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(2, $this->reader->read(null, new CatalogueQuery(type: 'calendify.session'))->total);
        foreach ([[$roots[0]], $roots, [Identity::create()]] as $scope) {
            try {
                $this->reader->read(null, new CatalogueQuery(schedules: $scope));
                self::fail('Every explicitly requested root must be currently readable.');
            } catch (AuthorizationDenied $failure) {
                self::assertSame('resource.not_found', $failure->getMessage());
            }
        }
        self::assertSame(
            1,
            $this->reader->read(
                null,
                new CatalogueQuery(schedules: [$roots[1]], dates: new CatalogueDateFilter('2026-11-01')),
            )->total,
        );
    }

    public function testScheduleScopeUsesTheCanonicalIndexAndReturnsACompleteBatchedIdentityPage(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $event = $s->event();
        $root = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Invented indexed schedule',
                'indexed-scope',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: $s->version($event->id),
            ),
        )->id;
        for ($index = 0; $index < 201; ++$index) {
            $api->entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.session',
                    'en',
                    'Invented indexed session ' . $index,
                    'indexed-session-' . $index,
                    '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                    context: $root,
                    contextVersion: $s->version($root),
                ),
            );
        }
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-scope-plan-', 2),
            );
            $started = hrtime(true);
            $page = $reader->read(null, new CatalogueQuery(schedules: [$root], pageSize: 100));
            $milliseconds = (hrtime(true) - $started) / 1000000;
            self::assertSame(201, $page->total);
            self::assertCount(100, $page->items);
            self::assertNotNull($page->nextCursor);
            self::assertLessThan(750, $milliseconds, 'Full current authorized identity DTO read, not a key SELECT.');
            $queries = array_values(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT p.public_uuid,p.version,')
                        && str_contains($sql, 'content scoped'),
                ),
            );
            self::assertCount(1, $queries);
            $key = $s->internal($root);
            // An empty text query does not join translated text or bind locale/base parameters.
            $arguments = [str_repeat("\0", 16), $key, $key, 'calendify.session'];
            $argumentTypes = [
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
            ];
            self::assertCount(201, $connection->fetchAllAssociative($queries[0], $arguments, $argumentTypes));
            $plan = $connection->fetchAllAssociative('EXPLAIN ' . $queries[0], $arguments, $argumentTypes);
            self::assertNotEmpty($plan);
            self::assertSame('scoped', $plan[0]['table']);
            self::assertSame('canonical_schedule_id', $plan[0]['key']);
            self::assertContains($plan[0]['type'], ['ref', 'range', 'const']);
        } finally {
            $connection->close();
        }
        $s->connection->update(
            'calendar_read_maintenance',
            ['epoch' => Identity::create()->bytes(), 'maintenance' => 1],
            ['root_id' => $s->internal($root)],
            ['epoch' => ParameterType::BINARY],
        );
        $this->expectExceptionMessage('installation.read_freshness_maintenance');
        $this->reader->read(null, new CatalogueQuery(schedules: [$root]));
    }

    public function testCountryPostalEqualityUsesOneAssignedPlaceAndCurrentVisibleVersions(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $locations = $factory->locations();
        $gb = new CountryCode('GB');
        $de = new CountryCode('DE');
        $place = $locations->create(
            $s->owner,
            $s->publisher,
            new LocationDetails('Invented postal hall', postalCode: 'sw1a 1aa', country: $gb),
        );
        $other = $locations->create(
            $s->owner,
            $s->publisher,
            new LocationDetails('Other country', postalCode: '01234', country: $de),
        );
        $hiddenPlace = $locations->create(
            $s->owner,
            $s->publisher,
            new LocationDetails('Private postal hall', postalCode: 'SW1A1AA', country: $gb),
        );
        $one = $s->event('postal-one');
        $two = $s->event('postal-two');
        $hidden = $s->event('postal-hidden', 'private');
        $api = $factory->resources();
        foreach (
            [
                [$one->id, $place->id],
                [$two->id, $place->id],
                [$hidden->id, $hiddenPlace->id],
            ] as [$id, $location]
        ) {
            $api->entries->update($s->owner, $id, '1', EntryPatch::in('en')->withExistingLocation($location));
        }
        $schedule = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Invented postal schedule',
                'postal-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $one->id,
                contextVersion: '2',
            ),
        );
        $api->collections->setRoom($s->owner, $schedule->id, '1', $place->id);
        $api->collections->setRoom($s->owner, $schedule->id, $s->version($schedule->id), $other->id);
        $first = $this->reader->read(null, new CatalogueQuery(country: $gb, postalCode: 'SW1A1AA', pageSize: 1));
        self::assertSame(3, $first->total);
        self::assertNotNull($first->nextCursor);
        self::assertSame(
            4,
            $this->reader->read($s->owner, new CatalogueQuery(country: $gb, postalCode: 'sw1a 1aa'))->total,
        );
        self::assertSame(
            1,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', country: $de, postalCode: '01234'))->total,
        );
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(location: $other->id, country: $gb))->total);
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(country: $gb, postalCode: 'SW1A-1AA'))->total);
        $locations->update(
            $s->owner,
            $hiddenPlace->id,
            '1',
            new LocationDetails('Hidden correction', postalCode: 'SW1A1AA', country: $gb),
        );
        $next = $this->reader->read(
            null,
            new CatalogueQuery(country: $gb, postalCode: 'sw1a 1aa', pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame(3, $next->total);
        self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
        $before = $api->find(null, $one->id);
        $locations->update(
            $s->owner,
            $place->id,
            '1',
            new LocationDetails('Current correction', postalCode: 'SW1A 1AA', country: $gb),
        );
        self::assertSame($before?->version, $api->find(null, $one->id)?->version);
        self::assertEquals($before?->rules, $api->find(null, $one->id)?->rules);
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(country: $gb, postalCode: 'SW1A1AA', pageSize: 1, cursor: $first->nextCursor),
        );
    }

    public function testPostalIndexSupportsACompleteBatchedDtoReadAndSourceCorrections(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $country = new CountryCode('GB');
        $locations = $factory->locations();
        $place = $locations->create(
            $s->owner,
            $s->publisher,
            new LocationDetails('Invented indexed hall', postalCode: 'sw1a 1aa', country: $country),
        );
        for ($index = 0; $index < 201; ++$index) {
            $event = $s->event('postal-indexed-' . $index);
            $factory->resources()->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withExistingLocation($place->id),
            );
        }
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('invented-postal-plan-', 2),
            );
            $started = hrtime(true);
            $page = $reader->read(null, new CatalogueQuery(country: $country, postalCode: 'SW1A1AA', pageSize: 100));
            self::assertLessThan(750, (hrtime(true) - $started) / 1000000);
            self::assertSame(201, $page->total);
            self::assertCount(100, $page->items);
            self::assertNotNull($page->nextCursor);
            $queries = array_values(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT p.public_uuid,p.version,'),
                ),
            );
            self::assertCount(1, $queries);
            $arguments = [str_repeat("\0", 16), 'GB', 'SW1A1AA', 'GB', 'SW1A1AA'];
            $types = [
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::BINARY,
            ];
            $plan = $connection->fetchAllAssociative('EXPLAIN ' . $queries[0], $arguments, $types);
            self::assertContains('ix_location_country_postal_v1', array_column($plan, 'key'));
        } finally {
            $connection->close();
        }
        $locations->update(
            $s->owner,
            $place->id,
            '1',
            new LocationDetails('Moved postal hall', postalCode: '01234', country: new CountryCode('DE')),
        );
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(country: $country, postalCode: 'SW1A1AA'))->total,
        );
        self::assertSame(
            201,
            $this->reader->read(null, new CatalogueQuery(country: new CountryCode('DE'), postalCode: '01234'))->total,
        );
    }

    public function testDirectCategoriesFilterEmptyCollectionsAndContentBeforeCountAndPage(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $categories = $factory->categories();
        $category = $categories->create(
            $s->owner,
            $s->publisher,
            new CategoryDetails('topic', 'Topic', ['de' => 'Thema']),
        );
        $event = $s->event('tagged');
        $s->event('unrelated');
        $calendar = $s->calendar('empty-tagged');
        $private = $s->event('private-tagged', 'private');
        $selection = new CategorySelection([$category->id]);
        foreach ([$event, $calendar, $private] as $item) {
            $this->edits->update($s->owner, $item->id, '1', EntryPatch::in('en')->withCategories($selection));
        }
        $first = $this->reader->read(null, new CatalogueQuery(category: $category->id, locale: 'de-AT', pageSize: 1));
        self::assertSame(2, $first->total);
        self::assertCount(1, $first->items);
        self::assertNotNull($first->nextCursor);
        self::assertSame('Thema', $first->items[0]->categories[0]->details->labelFor('de-AT'));
        $second = $this->reader->read(
            null,
            new CatalogueQuery(category: $category->id, locale: 'de-AT', pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame(2, $second->total);
        self::assertNotSame((string) $first->items[0]->id, (string) $second->items[0]->id);
        self::assertSame(3, $this->reader->read($s->owner, new CatalogueQuery(category: $category->id))->total);
        self::assertSame(
            1,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', category: $category->id))->total,
        );
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(category: Identity::create()))->total);
        $this->edits->update($s->owner, $event->id, '2', EntryPatch::in('en')->withCategories(new CategorySelection()));
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery(category: $category->id))->total);
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(
            null,
            new CatalogueQuery(category: $category->id, locale: 'de-AT', pageSize: 1, cursor: $first->nextCursor),
        );
    }

    public function testOwnLocationAndConfiguredRoomFiltersUseReferencesWithoutPrivateCatalogueAccess(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $location = $factory
            ->locations()->create(
                $s->owner,
                $s->publisher,
                new LocationDetails('Invented hall', city: 'Invented city'),
            );
        $event = $s->event('located');
        $s->event('unrelated');
        $private = $s->event('private-located', 'private');
        foreach ([$event, $private] as $item) {
            $this->edits->update($s->owner, $item->id, '1', EntryPatch::in('en')->withExistingLocation($location->id));
        }
        $publications = $factory->resources();
        $schedule = $publications->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Invented located schedule',
                'located-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: '2',
            ),
        );
        $publications->collections->setRoom($s->owner, $schedule->id, '1', $location->id);
        $page = $this->reader->read(null, new CatalogueQuery(location: $location->id));
        self::assertSame(2, $page->total);
        self::assertSame(['content', 'collection'], array_column($page->items, 'kind'));
        self::assertSame('Invented hall', $page->items[0]->location?->details->label);
        self::assertSame(3, $this->reader->read($s->owner, new CatalogueQuery(location: $location->id))->total);
        self::assertSame(
            1,
            $this->reader->read(null, new CatalogueQuery(kind: 'content', location: $location->id))->total,
        );
        self::assertSame(
            1,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', location: $location->id))->total,
        );
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(location: Identity::create()))->total);
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(category: Identity::create(), location: $location->id))->total,
        );
        $this->edits->update($s->owner, $event->id, $s->version($event->id), EntryPatch::in('en')->withoutLocation());
        self::assertSame(1, $this->reader->read(null, new CatalogueQuery(location: $location->id))->total);
    }

    public function testSimilarityRanksSharedAttributesBeforeAuthorizedCountAndPaging(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $category = $factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('similar', 'Similar topic'));
        $place = $factory->locations()->create($s->owner, $s->publisher, new LocationDetails('Similar place'));
        $root = $s->event('similar-root');
        $both = $s->event('similar-both');
        $categoryOnly = $s->event('similar-category');
        $placeOnly = $s->event('similar-place');
        $hidden = $s->event('similar-hidden', 'private');
        $collection = $s->calendar('similar-other-kind');
        $s->event('unrelated');
        foreach ([$root, $both, $categoryOnly, $hidden, $collection] as $item) {
            $this->edits->update(
                $s->owner,
                $item->id,
                $s->version($item->id),
                EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
            );
        }
        foreach ([$root, $both, $placeOnly, $hidden] as $item) {
            $this->edits->update(
                $s->owner,
                $item->id,
                $s->version($item->id),
                EntryPatch::in('en')->withExistingLocation($place->id),
            );
        }
        $first = $this->reader->read(null, new CatalogueQuery(pageSize: 1, similarTo: $root->id));
        self::assertSame(3, $first->total);
        self::assertSame((string) $both->id, (string) $first->items[0]->id);
        self::assertNotNull($first->nextCursor);
        $seen = [(string) $both->id];
        $page = $first;
        while (null !== $page->nextCursor) {
            $page = $this->reader->read(
                null,
                new CatalogueQuery(pageSize: 1, cursor: $page->nextCursor, similarTo: $root->id),
            );
            self::assertSame(3, $page->total);
            $seen[] = (string) $page->items[0]->id;
        }
        self::assertCount(3, array_unique($seen));
        self::assertContains((string) $categoryOnly->id, $seen);
        self::assertContains((string) $placeOnly->id, $seen);
        self::assertSame(4, $this->reader->read($s->owner, new CatalogueQuery(similarTo: $root->id))->total);
        self::assertSame(
            2,
            $this->reader->read(null, new CatalogueQuery(category: $category->id, similarTo: $root->id))->total,
        );
        self::assertSame(
            2,
            $this->reader->read(
                null,
                new CatalogueQuery(location: $place->id, sort: 'newest', similarTo: $root->id),
            )->total,
        );
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery('not-present', similarTo: $root->id))->total);
        self::assertSame(
            0,
            $this->reader->read(null, new CatalogueQuery(kind: 'collection', similarTo: $root->id))->total,
        );
    }

    public function testSimilarityFallsBackToReadableMainCollectionAfterAttributeMatches(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $calendar = $s->calendar('similar-main');
        $root = $s->event('fallback-root');
        $one = $s->event('fallback-one');
        $two = $s->event('fallback-two');
        $hidden = $s->event('fallback-private', 'private');
        $secondary = $s->event('fallback-secondary-only');
        $attribute = $s->event('fallback-attribute-match');
        foreach ([$root, $one, $two, $hidden, $secondary] as $item) {
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $item->id),
                $s->version($calendar->id),
            );
            if ($item !== $secondary) {
                $api->entries->update(
                    $s->owner,
                    $item->id,
                    $s->version($item->id),
                    EntryPatch::in('en')->withMainCollection($calendar->id),
                );
            }
        }
        $first = $this->reader->read(null, new CatalogueQuery(pageSize: 1, similarTo: $root->id));
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $next = $this->reader->read(
            null,
            new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, similarTo: $root->id),
        );
        $seen = [(string) $first->items[0]->id, (string) $next->items[0]->id];
        self::assertCount(2, array_unique($seen));
        self::assertContains((string) $one->id, $seen);
        self::assertContains((string) $two->id, $seen);
        self::assertNull($next->nextCursor);
        self::assertSame(3, $this->reader->read($s->owner, new CatalogueQuery(similarTo: $root->id))->total);
        $category = $factory
            ->categories()->create(
                $s->owner,
                $s->publisher,
                new CategoryDetails('fallback-topic', 'Shared fallback topic'),
            );
        foreach ([$root, $attribute] as $item) {
            $api->entries->update(
                $s->owner,
                $item->id,
                $s->version($item->id),
                EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
            );
        }
        $ranked = $this->reader->read(null, new CatalogueQuery(similarTo: $root->id));
        self::assertSame(3, $ranked->total);
        self::assertSame((string) $attribute->id, (string) $ranked->items[0]->id);
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery('not-present', similarTo: $root->id))->total);
    }

    public function testSimilarityFallbackCannotRevealPrivateMainGroupingAndRechecksContinuation(): void
    {
        $s = $this->scenario;
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $calendar = $s->calendar('fallback-protected-main');
        $root = $s->event('fallback-protected-root');
        foreach ([$root, $s->event('fallback-protected-one'), $s->event('fallback-protected-two')] as $item) {
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $item->id),
                $s->version($calendar->id),
            );
            $api->entries->update(
                $s->owner,
                $item->id,
                $s->version($item->id),
                EntryPatch::in('en')->withMainCollection($calendar->id),
            );
            $api->entries->update(
                $s->owner,
                $item->id,
                $s->version($item->id),
                EntryPatch::in('en')->withInheritanceMode('locked'),
            );
        }
        $first = $this->reader->read(null, new CatalogueQuery(pageSize: 1, similarTo: $root->id));
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $api->collections->update(
            $s->owner,
            $calendar->id,
            $s->version($calendar->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(similarTo: $root->id))->total);
        self::assertSame(2, $this->reader->read($s->owner, new CatalogueQuery(similarTo: $root->id))->total);
        $this->expectExceptionMessage('cursor.context_changed');
        $this->reader->read(null, new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, similarTo: $root->id));
    }

    public function testSimilaritySessionTracksAreExactAndDoNotRequirePrivateParentReadRights(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $event = $s->event();
        $schedule = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Private parent',
                'similar-parent',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: $s->version($event->id),
            ),
        );
        $sessions = [];
        foreach (['Safety', 'Safety', 'safety', '', 'Safety'] as $index => $track) {
            $session = $api->entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.session',
                    'en',
                    'Similar session ' . $index,
                    'similar-session-' . $index,
                    json_encode(['schema' => 'urn:calendify:payload:content-session:1', 'data' => ['track' => $track]],
                        JSON_THROW_ON_ERROR),
                    'public',
                    'published',
                    FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                    context: $schedule->id,
                    contextVersion: $s->version($schedule->id),
                ),
            );
            $api->entries->update(
                $s->owner,
                $session->id,
                $s->version($session->id),
                EntryPatch::in('en')->withInheritanceMode('locked'),
            );
            $sessions[] = $session->id;
        }
        $api->entries->update(
            $s->owner,
            $sessions[4],
            $s->version($sessions[4]),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $api->collections->update(
            $s->owner,
            $schedule->id,
            $s->version($schedule->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $reader = $factory->catalogueReader(str_repeat('invented-similar-session-', 2));
        $page = $reader->read(null, new CatalogueQuery(similarTo: $sessions[0]));
        self::assertSame(1, $page->total);
        self::assertSame((string) $sessions[1], (string) $page->items[0]->id);
        self::assertSame(2, $reader->read($s->owner, new CatalogueQuery(similarTo: $sessions[0]))->total);
        self::assertSame(
            0,
            $reader->read(null, new CatalogueQuery(similarTo: $sessions[3]))->total,
            'Empty tracks are not similarity.',
        );
        $room = $factory->locations()->create($s->owner, $s->publisher, new LocationDetails('Shared room'));
        $api->collections->setRoom($s->owner, $schedule->id, $s->version($schedule->id), $room->id);
        foreach ([$sessions[0], $sessions[2]] as $id) {
            $api->entries->update(
                $s->owner,
                $id,
                $s->version($id),
                EntryPatch::in('en')->withExistingLocation($room->id),
            );
        }
        self::assertSame(
            2,
            $reader->read(null, new CatalogueQuery(similarTo: $sessions[0]))->total,
            'A common assigned room also qualifies independently of track.',
        );
    }

    public function testSimilarityRechecksRootAndBindsItsVersionWithoutHiddenCandidateChanges(): void
    {
        $s = $this->scenario;
        $root = $s->event('similar-current-root');
        $one = $s->event('similar-one');
        $two = $s->event('similar-two');
        $hidden = $s->event('similar-hidden-current', 'private');
        $empty = $s->event('similar-empty');
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $category = $factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('current-similar', 'Current similar'));
        foreach ([$root, $one, $two, $hidden] as $item) {
            $this->edits->update(
                $s->owner,
                $item->id,
                '1',
                EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
            );
        }
        self::assertSame(0, $this->reader->read(null, new CatalogueQuery(similarTo: $empty->id))->total);
        $first = $this->reader->read(null, new CatalogueQuery(pageSize: 1, similarTo: $root->id));
        $this->edits->update(
            $s->owner,
            $hidden->id,
            $s->version($hidden->id),
            EntryPatch::in('en')->withTitle('Hidden changed'),
        );
        $next = $this->reader->read(
            null,
            new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, similarTo: $root->id),
        );
        self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
        $this->edits->update(
            $s->owner,
            $root->id,
            $s->version($root->id),
            EntryPatch::in('en')->withTitle('Root changed'),
        );
        try {
            $this->reader->read(
                null,
                new CatalogueQuery(pageSize: 1, cursor: $first->nextCursor, similarTo: $root->id),
            );
            self::fail('Changed anchor must restart continuation.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.context_changed', $failure->getMessage());
        }
        $this->edits->update(
            $s->owner,
            $root->id,
            $s->version($root->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        foreach ([$root->id, Identity::create()] as $id) {
            try {
                $this->reader->read(null, new CatalogueQuery('no candidates', similarTo: $id));
                self::fail('An inaccessible anchor must refuse even an empty query.');
            } catch (AuthorizationDenied $failure) {
                self::assertSame('resource.not_found', $failure->getMessage());
            }
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $s = $this->scenario;
        $this->reader = (new CoreFactory($s->connection, $s->accounts->clock))->catalogueReader(
            str_repeat('invented-catalogue-key-', 2),
        );
        $this->edits = InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
