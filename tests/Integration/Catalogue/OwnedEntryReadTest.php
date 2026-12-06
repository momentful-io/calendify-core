<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EntryType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Catalogue\Read\CatalogueReader;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\UntimedContentType;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

final class OwnedEntryReadTest extends TestCase
{
    private PublicationScenario $s;
    private TypeRegistry $types;

    public function testFixedAndUndatedPagesMatchCanonicalViewerOrderAndTraverseBeyondTheTotalCap(): void
    {
        $this->event('date', FixedTimeDefinition::date('2026-11-01'));
        $this->event('clock', FixedTimeDefinition::zoned('2026-11-01T08:00:00', null, 'UTC'));
        $this->event('micro', FixedTimeDefinition::zoned('2026-11-01T08:00:00.000001', null, 'UTC'));
        $this->event('midnight', FixedTimeDefinition::zoned('2026-11-01T10:00:00', null, 'UTC'));
        $this->event('before', FixedTimeDefinition::date('2026-10-31', '2026-11-03'));
        $this->event('later', FixedTimeDefinition::date('2026-11-02'));
        $this->event('undated', null);
        $reader = $this->reader();
        foreach (['UTC', 'Pacific/Honolulu', 'America/New_York', 'Europe/Berlin'] as $timezone) {
            $query = new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', timezone: $timezone);
            $expected = $reader->forSection('canonical-comparison')->read($this->s->owner, $query);
            $actual = $reader->read($this->s->owner, $query);
            self::assertSame($this->values($expected), $this->values($actual), $timezone);
            self::assertSame(3, $actual->total);
            self::assertTrue($actual->totalIsLowerBound);
            $items = [];
            $cursor = null;
            do {
                $page = $reader->read(
                    $this->s->owner,
                    new CatalogueQuery(
                        kind: 'content',
                        sort: 'date',
                        personal: 'owned',
                        timezone: $timezone,
                        pageSize: 1,
                        cursor: $cursor,
                    ),
                );
                array_push($items, ...$this->values($page));
                $cursor = $page->nextCursor;
                self::assertLessThanOrEqual(7, count($items), 'Cursor must advance.');
            } while (null !== $cursor);
            self::assertSame($this->values($expected), $items);
        }
    }

    private function event(string $slug, ?FixedTimeDefinition $time, string $visibility = 'public'): Identity
    {
        $publications = InjectedServices::make(
            Publications::class,
            [$this->s->connection, $this->s->accounts->clock, $this->types],
        );
        $type = null === $time ? 'example.untimed' : 'calendify.event';
        $schema = null === $time ? 'urn:example:untimed:1' : 'urn:calendify:payload:content-event:1';

        return $publications->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                $type,
                'en',
                $slug,
                $slug,
                '{"schema":"' . $schema . '","data":{}}',
                $visibility,
                'published',
                $time,
            ),
        )->id;
    }

    private function reader(?Connection $connection = null): CatalogueReader
    {
        return InjectedServices::catalogue(
            $connection ?? $this->s->connection,
            $this->types,
            new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-owned-key-', 2)),
            new RuleRegistry([new FixedRuleProvider(), new RelativeRuleProvider()]),
            clock: $this->s->accounts->clock,
            totalCap: 3,
        );
    }

    /** @return list<array{string,?array<string,?string>}> */
    private function values(CataloguePage $page): array
    {
        return array_map(static fn($item): array => [(string) $item->id, $item->firstAppointment?->columns()],
            $page->items);
    }

    public function testDateAndTextFiltersSelectInSqlBeforePageHydration(): void
    {
        $this->event('alpha-first', FixedTimeDefinition::date('2026-10-31', '2026-11-03'));
        $this->event('alpha-later', FixedTimeDefinition::zoned('2026-11-02T08:00:00', '2026-11-02T09:00:00', 'UTC'));
        $this->event('unrelated', FixedTimeDefinition::date('2026-11-01'));
        $this->event('alpha-unknown', null);
        $reader = $this->reader();
        foreach (
            [
                new CatalogueDateFilter('2026-11-01', '2026-11-01'),
                new CatalogueDateFilter('2026-11-01', '2026-11-01', mode: 'starts'),
                new CatalogueDateFilter('2026-11-01'),
                new CatalogueDateFilter(before: '2026-11-02'),
            ] as $dates
        ) {
            $query = new CatalogueQuery(
                text: 'alpha',
                kind: 'content',
                sort: 'date',
                type: 'calendify.event',
                personal: 'owned',
                dates: $dates,
            );
            self::assertSame(
                $this->values(
                    $reader
                        ->forSection('canonical-comparison')->read($this->s->owner, $query),
                ),
                $this->values($reader->read($this->s->owner, $query)),
            );
        }
    }

    public function testCappedTotalsDoNotTruncateNumberedResultsAndAllowAnEmptyChangedPage(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->event('event-' . $i, FixedTimeDefinition::date('2026-11-0' . ($i + 1)));
        }
        $reader = $this->reader();
        $subjects = [$reader, $reader->forSection('numbered-canonical-comparison')];
        foreach ($subjects as $subject) {
            $first = $subject->read(
                $this->s->owner,
                new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', pageSize: 2, page: 1),
            );
            $second = $subject->read(
                $this->s->owner,
                new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', pageSize: 2, page: 2),
            );
            $third = $subject->read(
                $this->s->owner,
                new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', pageSize: 2, page: 3),
            );
            self::assertCount(2, $first->items);
            self::assertCount(2, $second->items);
            self::assertCount(1, $third->items);
            self::assertSame(3, $third->page);
            self::assertSame(3, $third->total);
            self::assertTrue($third->totalIsLowerBound);
            self::assertCount(
                5,
                array_unique(
                    array_map(static fn($item): string => (string) $item->id,
                        [...$first->items, ...$second->items, ...$third->items]),
                ),
            );
            self::assertNotNull($second->nextCursor);
            self::assertNull($third->nextCursor);
        }
        $this->s->connection->executeStatement("UPDATE publication SET moderation_state='held' WHERE kind='content'");
        foreach ($subjects as $subject) {
            self::assertSame([],
                $subject->read(
                    $this->s->owner,
                    new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', pageSize: 2, page: 2),
                )->items);
            self::assertSame([],
                $subject->read(
                    $this->s->owner,
                    new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', pageSize: 2, page: 3),
                )->items);
        }
    }

    public function testOwnershipNeverGrantsReadRightsAndCurrentRevocationExcludesRowsFromTotals(): void
    {
        $private = $this->event('private', FixedTimeDefinition::date('2026-11-01'), 'private');
        $public = $this->event('public', FixedTimeDefinition::date('2026-11-02'));
        $coowner = $this->s->accounts->active('Coowner', 'coowner@example.invalid');
        foreach ([$private, $public] as $id) {
            $scope = $this->s->connection->fetchOne(
                'SELECT id FROM ownership_scope WHERE publication_id=?',
                [$this->s->internal($id)],
            );
            $this->s->connection->insert(
                'ownership_member',
                ['scope_id' => $scope, 'account_id' => $this->s->accounts->internal($coowner)],
            );
        }
        $reader = $this->reader();
        $query = new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned');
        self::assertSame(2, $reader->read($this->s->owner, $query)->total);
        self::assertSame([(string) $public],
            array_map(static fn($item): string => (string) $item->id, $reader->read($coowner, $query)->items));
        self::assertSame(0, $reader->read($this->s->admin, $query)->total);
        $this->s->connection->executeStatement(
            'DELETE FROM role_assignment WHERE account_id=?',
            [$this->s->accounts->internal($this->s->owner)],
        );
        self::assertSame(1, $reader->read($this->s->owner, $query)->total);
    }

    public function testIndexedPathDoesNotPublishCachesOrBuildAWholeResultWitness(): void
    {
        for ($i = 0; $i < 8; ++$i) {
            $this->event('item-' . $i, FixedTimeDefinition::date('2026-11-01'));
        }
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $page = $this
                ->reader($connection)->read(
                    $this->s->owner,
                    new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', pageSize: 2),
                );
            self::assertCount(2, $page->items);
            self::assertNotEmpty(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'direct_scope.publication_id id'),
                ),
            );
            self::assertNotEmpty(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'LIMIT 4) matches'),
                ),
            );
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_contains($sql, 'ORDER BY p.public_uuid LIMIT 1000')
                            || 1 === preg_match('/\A\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql),
                    ),
                ));
        } finally {
            $connection->close();
        }
    }

    public function testMainCollectionFilterUsesTheCurrentMainInsteadOfOtherMemberships(): void
    {
        $calendar = $this->s->calendar();
        $other = $this->s->calendar('other-calendar');
        $first = $this->event('main-one', FixedTimeDefinition::date('2026-11-01'));
        $second = $this->event('main-two', FixedTimeDefinition::date('2026-11-02'));
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        foreach ([$first, $second] as $id) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $id),
                $this->s->version($calendar->id),
            );
            $api->entries->update(
                $this->s->owner,
                $id,
                $this->s->version($id),
                EntryPatch::in('en')->withMainCollection($calendar->id),
            );
        }
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($other->id, $second),
            $this->s->version($other->id),
        );
        $api->entries->update(
            $this->s->owner,
            $second,
            $this->s->version($second),
            EntryPatch::in('en')->withMainCollection($other->id),
        );
        $reader = $this->reader();
        $query = new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned', mainCollection: $calendar->id);
        $page = $reader->read($this->s->owner, $query);
        self::assertSame(1, $page->total);
        self::assertSame((string) $first, (string) $page->items[0]->id);
        self::assertSame((string) $calendar->id, (string) $page->items[0]->mainCollection?->id);
        self::assertSame(
            $this->values(
                $reader
                    ->forSection('canonical-comparison')->read($this->s->owner, $query),
            ),
            $this->values($page),
        );
    }

    public function testOverridesAndSourceVerificationRetainCanonicalEvaluation(): void
    {
        $event = $this->event('moved', FixedTimeDefinition::date('2026-11-01'));
        $connection = $this->s->connection;
        $rule = $connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$this->s->internal($event)]);
        $connection->insert(
            'occurrence_override',
            [
                'public_uuid' => Identity::create()->bytes(),
                'rule_id' => $rule,
                'original_key' => 'unit',
                'action' => 'replace',
                'replacement_shape' => 'date',
                'start_date' => '2026-11-03',
                'end_date' => '2026-11-04',
                'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $reader = $this->reader();
        $query = new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned');
        self::assertSame('2026-11-03', $reader->read($this->s->owner, $query)->items[0]->firstAppointment?->startDate);
        $connection->executeStatement('DELETE FROM occurrence_override');
        $configured = SyntheticDatabase::withReadPolicy($connection, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        $reader = $this->reader($configured);
        self::assertSame(
            $this->values(
                $reader
                    ->forSection('canonical-comparison')->read($this->s->owner, $query),
            ),
            $this->values($reader->read($this->s->owner, $query)),
        );
    }

    public function testUnanchoredRelativeEntriesAreUndatedWithoutForcingAGlobalFrontierScan(): void
    {
        $this->event('absolute', FixedTimeDefinition::date('2026-11-01'));
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $relative = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Relative entry',
                'relative-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(1),
            ),
        );
        $query = new CatalogueQuery(kind: 'content', sort: 'date', personal: 'owned');
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $page = $this->reader($connection)->read($this->s->owner, $query);
            self::assertCount(2, $page->items);
            self::assertSame((string) $relative->id, (string) $page->items[1]->id);
            self::assertNull($page->items[1]->firstAppointment);
            self::assertSame(
                $this->values(
                    $this
                        ->reader()->forSection('canonical-comparison')->read($this->s->owner, $query),
                ),
                $this->values($page),
            );
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_contains($sql, 'ORDER BY p.public_uuid LIMIT 1000'),
                    ),
                ));
        } finally {
            $connection->close();
        }
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->types = new TypeRegistry([new EventType(), new CalendarType(), new UntimedContentType(), new EntryType()],
        );
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
