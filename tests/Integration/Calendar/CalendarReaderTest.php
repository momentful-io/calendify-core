<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** In-process canonical page correctness, independent of HTTP capacity and personal reads. */
final class CalendarReaderTest extends TestCase
{
    private ReadPolicy $readPolicy;
    private PublicationScenario $scenario;
    private Identity $calendar;
    private int $sequence = 0;

    /** @return iterable<string, array{string}> */
    public static function changedQueries(): iterable
    {
        foreach (['actor', 'root', 'window', 'zone', 'locale', 'size'] as $value) {
            yield $value => [$value];
        }
    }

    public function testColdWarmFullTraversalPreservesLongOverlapTypedTimesAndMicroseconds(): void
    {
        $long = $this->event(FixedTimeDefinition::date('2026-10-30', '2026-11-03'));
        $day = $this->event(FixedTimeDefinition::date('2026-11-01'));
        $one = $this->event(FixedTimeDefinition::zoned('2026-11-01T12:00:00.000001', null, 'UTC'));
        $two = $this->event(FixedTimeDefinition::zoned('2026-11-01T12:00:00.000002', null, 'UTC'));
        $unknown = $this->event(FixedTimeDefinition::date('2026-11-02', null, true));
        $expected = array_map(strval(...), [$long, $day, $one, $two, $unknown]);
        $seen = [];
        $cursor = null;
        do {
            $page = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2, after: $cursor));
            array_push($seen, ...$this->ids($page));
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame($expected, $seen);
        $warm = $this->read();
        self::assertSame($expected, $this->ids($warm));
        self::assertSame('unknown', $warm->items[4]->time->shape);
        self::assertNull($warm->items[4]->time->endDate);
        self::assertSame('2026-11-01 12:00:00.000001', $warm->items[2]->time->startUtc);
        self::assertSame('2026-10-30', $warm->items[0]->time->startDate);
        self::assertNull($warm->items[0]->publication->publisher);
        self::assertTrue($warm->items[0]->publication->mediaAvailable);
        self::assertTrue($warm->items[0]->publication->facetsAvailable);
    }

    private function event(?FixedTimeDefinition $time = null, string $visibility = 'public'): Identity
    {
        $s = $this->scenario;
        $event = $s->event('event-' . (++$this->sequence), $visibility)->id;
        if (null !== $time) {
            InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
                $s->owner,
                $event,
                '1',
                EntryPatch::in('en')->withFixedTime($time, series: $this->series($event)),
            );
        }
        $s->connection->insert('collection_item', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $s->internal($this->calendar),
            'child_id' => $s->internal($event),
            'position' => $this->sequence,
        ], ['public_uuid' => ParameterType::BINARY]);

        return $event;
    }

    private function series(Identity $event): Identity
    {
        return Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->scenario->internal($event)],
            ),
        );
    }

    private function read(?OccurrenceQuery $query = null, ?AuthenticatedAccount $actor = null): CollectionOccurrencePage
    {
        return $this
            ->reader()->read($actor, $this->calendar, $query ?? new OccurrenceQuery('2026-11-01', '2026-11-08'));
    }

    private function reader(
        ?Connection $connection = null,
        ?TypeRegistry $types = null,
        int $maxDays = 366,
    ): CollectionOccurrences {
        $s = $this->scenario;
        $connection ??= $s->connection;
        $temporal = InjectedServices::make(
            CalendarOccurrences::class,
            [
                $connection,
                $s->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                'prepareFixed' => false,
                'policies' => $this->readPolicy,
            ],
        );

        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                $temporal,
                $types ?? $s->types,
                new SignedReadCursor($s->accounts->clock, str_repeat('synthetic-cursor-', 4)),
                new ReadLimits($maxDays),
            ],
        );
    }

    /** @return list<string> */
    private function ids(CollectionOccurrencePage $page): array
    {
        return array_map(static fn($item): string => (string) $item->target->publication, $page->items);
    }

    public function testFullIdentityTieTraversalHasNoDuplicatesOrOffsets(): void
    {
        for ($index = 0; $index < 7; ++$index) {
            $this->event();
        }
        $all = $this->read();
        $digests = array_map(static fn($item): string => bin2hex($item->target->digest()), $all->items);
        $sorted = $digests;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $digests);
        $seen = [];
        $cursor = null;
        do {
            $page = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $cursor));
            array_push($seen, ...$this->ids($page));
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame($this->ids($all), $seen);
        self::assertCount(7, array_unique($seen));
    }

    public function testSkippedDateTieKeepsBothAuthoredDatesAndExcludesUtcOnTheSkippedDateAlone(): void
    {
        $skipped = $this->event(FixedTimeDefinition::date('2011-12-30'));
        $next = $this->event(FixedTimeDefinition::date('2011-12-31'));
        $instant = $this->event(FixedTimeDefinition::zoned('2011-12-30T10:00:00', null, 'UTC'));
        $first = $this->read(new OccurrenceQuery('2011-12-30', '2012-01-01', 'Pacific/Apia', pageSize: 1));
        self::assertSame([(string) $skipped], $this->ids($first));
        $second = $this->read(
            new OccurrenceQuery('2011-12-30', '2012-01-01', 'Pacific/Apia', pageSize: 1, after: $first->nextCursor),
        );
        $third = $this->read(
            new OccurrenceQuery('2011-12-30', '2012-01-01', 'Pacific/Apia', pageSize: 1, after: $second->nextCursor),
        );
        $remaining = [...$this->ids($second), ...$this->ids($third)];
        self::assertEqualsCanonicalizing([(string) $next, (string) $instant], $remaining);
        self::assertNull($third->nextCursor);
        self::assertSame([(string) $skipped],
            $this->ids($this->read(new OccurrenceQuery('2011-12-30', '2011-12-31', 'Pacific/Apia'))));
    }

    public function testFieldFallbackAndTextOnlyExceptionRetainEmptyNullAndOmittedSemantics(): void
    {
        $event = $this->event();
        $s = $this->scenario;
        $id = $s->internal($event);
        $s->connection->update(
            'publication_text',
            ['body' => 'Invented English body'],
            ['publication_id' => $id, 'locale' => 'en'],
        );
        $s->connection->insert(
            'publication_text',
            [
                'publication_id' => $id,
                'locale' => 'de',
                'title' => 'Invented German title',
                'summary' => 'Invented German summary',
            ],
        );
        $s->connection->insert('publication_text', ['publication_id' => $id, 'locale' => 'de-CH', 'title' => '']);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', locale: 'de-CH');
        $base = $this->read($query)->items[0]->publication;
        self::assertSame('', $base->title);
        self::assertSame('Invented German summary', $base->summary);
        self::assertSame('Invented English body', $base->body);
        self::assertSame(['title' => 'de-ch', 'summary' => 'de', 'body' => 'en'], $base->textLocales);
        $generation = $this->generation();
        $this->patch($event, '{"de-CH":{"title":null,"body":""}}');
        $patched = $this->read($query)->items[0]->publication;
        self::assertSame('Invented German title', $patched->title);
        self::assertSame('Invented German summary', $patched->summary);
        self::assertSame('', $patched->body);
        self::assertSame(['title' => 'de', 'summary' => 'de', 'body' => 'de-ch'], $patched->textLocales);
        self::assertSame($generation, $this->generation());
        $s->connection->executeStatement(
            'UPDATE occurrence_override SET patch=?,version=version+1',
            ['{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":{"de-CH":null}}}'],
        );
        $cleared = $this->read($query)->items[0]->publication;
        self::assertSame('Invented German title', $cleared->title);
        self::assertSame('Invented English body', $cleared->body);
        self::assertSame($generation, $this->generation());
    }

    /** @return array<string, string> */
    private function generation(): array
    {
        return $this->scenario->connection->fetchAllKeyValue(
            "SELECT unit_id,HEX(generation_token) FROM cache_evaluation_coverage WHERE unit_kind='series' ORDER BY unit_id",
        );
    }

    private function patch(Identity $event, string $texts): void
    {
        $s = $this->scenario;
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $s->connection->fetchOne('SELECT id FROM time_rule WHERE content_id=?', [$s->internal($event)],
            ),
            'original_key' => 'unit',
            'action' => 'replace',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":' . $texts . '}}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    public function testAuthorizedTextEditRestartsBeforeTextHydrationWithoutRebuildingTime(): void
    {
        $this->event();
        $later = $this->event(FixedTimeDefinition::date('2026-11-02'));
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        $generation = $this->generation();
        $s = $this->scenario;
        InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
            $s->owner,
            $later,
            $s->version($later),
            EntryPatch::in('en')->withTitle('Invented changed title'),
        );
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $this->refused(fn() => $this
                ->reader($connection)->read(
                    null,
                    $this->calendar,
                    new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor),
                ), 'cursor.restart_required');
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
                    ),
                ));
            self::assertSame($generation, $this->generation());
        } finally {
            $connection->close();
        }
    }

    private function refused(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Operation unexpectedly completed.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testHiddenPrivateTextAndPublisherNameEditsDoNotInvalidateAnonymousContinuation(): void
    {
        $this->event();
        $later = $this->event(FixedTimeDefinition::date('2026-11-02'));
        $hidden = $this->event(visibility: 'private');
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        $s = $this->scenario;
        InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
            $s->owner,
            $hidden,
            $s->version($hidden),
            EntryPatch::in('en')->withTitle('Hidden invented changed title'),
        );
        InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->update(
            $s->owner,
            $s->publisher,
            '1',
            AccountPatch::empty()->withDisplayName('Private invented changed publisher'),
        );
        $next = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor));
        self::assertSame([(string) $later], $this->ids($next));
        self::assertNull($next->items[0]->publication->publisher);
    }

    public function testPublisherNameRequiresItsOwnCurrentRoleAndMachinePermission(): void
    {
        $this->event();
        $s = $this->scenario;
        self::assertNotNull($this->read(actor: $s->owner)->items[0]->publication->publisher);
        $client = new ClientAuthorityScenario($s, ['publication.read_private', 'publisher.read_private']);
        $publicationOnly = $client->credential(['publication.read_private']);
        self::assertNull($this->read(actor: $publicationOnly)->items[0]->publication->publisher);
        $both = $client->credential(['publication.read_private', 'publisher.read_private']);
        self::assertNotNull($this->read(actor: $both)->items[0]->publication->publisher);
        $rules = FixturePolicies::roles($s->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->withoutActions(['publisher.read_private']);
        self::assertNull($this->read(actor: $both)->items[0]->publication->publisher);
    }

    public function testAuthorizedPublisherRenameRestartsContinuation(): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-02'));
        $s = $this->scenario;
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $first = $this->read($query, $s->owner);
        InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->update(
            $s->owner,
            $s->publisher,
            '1',
            AccountPatch::empty()->withDisplayName('Invented updated publisher'),
        );
        $this->refused(
            fn() => $this->read(
                new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor),
                $s->owner,
            ),
            'cursor.restart_required',
        );
    }

    public function testTextOnlyOverrideRestartsContinuationWithoutDiscardingTimeCoverage(): void
    {
        $this->event();
        $later = $this->event(FixedTimeDefinition::date('2026-11-02'));
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        $generation = $this->generation();
        $this->patch($later, '{"en":{"title":"Invented occurrence-only title"}}');
        $this->refused(
            fn() => $this->read(
                new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor),
            ),
            'cursor.restart_required',
        );
        self::assertSame($generation, $this->generation());
        self::assertSame('Invented occurrence-only title', $this->read()->items[1]->publication->title);
    }

    public function testCurrentCredentialReductionRestartsAndRevocationRefusesTheRead(): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-02'));
        $s = $this->scenario;
        $client = new ClientAuthorityScenario($s, ['publication.read_private', 'publisher.read_private']);
        $actor = $client->credential(['publication.read_private', 'publisher.read_private']);
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1), $actor);
        $s->connection->executeStatement("DELETE FROM api_client_scope WHERE action_key='publisher.read_private'");
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor);
        $this->refused(fn() => $this->read($query, $actor), 'cursor.restart_required');
        $s->connection->executeStatement('UPDATE api_client_credential SET revoked_at=UTC_TIMESTAMP(6)');
        $this->refused(fn() => $this->read($query, $actor), 'authentication.no_longer_valid');
    }

    #[DataProvider('changedQueries')]
    public function testContinuationBindsCurrentActorRootWindowZoneLocaleAndPageSize(string $change): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-02'));
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        $query = new OccurrenceQuery(
            '2026-11-01',
            'window' === $change ? '2026-11-07' : '2026-11-08',
            'zone' === $change ? 'Europe/Berlin' : 'UTC',
            'locale' === $change ? 'de' : 'en',
            'size' === $change ? 2 : 1,
            $first->nextCursor,
        );
        $root = 'root' === $change ? $this->scenario->calendar('another-root')->id : $this->calendar;
        $actor = 'actor' === $change ? $this->scenario->owner : null;
        $this->refused(fn() => $this->reader()->read($actor, $root, $query), 'cursor.restart_required');
    }

    public function testCacheLossRebuildsAndKeepsUnchangedSemanticContinuation(): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-02'));
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        $s = $this->scenario;
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor);
        $expected = $this->read($query);
        $s->connection->executeStatement('DELETE FROM cache_occurrence');
        $s->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        self::assertEquals($expected->items, $this->read($query)->items);
        self::assertCount(2, $this->read()->items);
        self::assertSame(2, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
    }

    public function testLaterAuthorizedResultSurvivesPrivateCandidatesAndOnlyItsPageIsHydrated(): void
    {
        for ($index = 0; $index < 12; ++$index) {
            $this->event(visibility: 'private');
        }
        $visible = $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-02'));
        $this->read();
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $page = $this
                ->reader($connection)->read(
                    null,
                    $this->calendar,
                    new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1),
                );
            self::assertSame([(string) $visible], $this->ids($page));
            $reads = array_values(
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_starts_with(
                        $sql,
                        'SELECT publication_id,locale,title,summary,body',
                    ),
                ),
            );
            self::assertCount(1, $reads);
            self::assertStringContainsString('publication_id IN (?,?)', $reads[0]);
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => 1 === preg_match(
                            '/\ASELECT[^;]*\bdisplay_name\b[^;]*\bFROM account\b/i',
                            $sql,
                        ),
                    ),
                ));
            self::assertFalse(str_contains(implode("\n", $log->statements), 'OFFSET'));
        } finally {
            $connection->close();
        }
    }

    public function testInitialOversizedWindowAndMalformedCursorRefuseBeforeSqlDiscovery(): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $log->statements = [];
            $this->refused(fn() => $this
                ->reader($connection, maxDays: 31)->read(
                    null,
                    $this->calendar,
                    new OccurrenceQuery('2026-01-01', '2028-01-01'),
                ), 'time.invalid_window');
            self::assertSame([], $log->statements);
            $this->refused(fn() => $this
                ->reader($connection)->read(
                    null,
                    $this->calendar,
                    new OccurrenceQuery('2026-11-01', '2026-11-08', after: 'not.a.cursor'),
                ), 'cursor.invalid');
            self::assertSame([], $log->statements);
        } finally {
            $connection->close();
        }
    }

    public function testCommittedRootRevocationAtReadBoundaryPreventsAnyTextHydration(): void
    {
        $this->event();
        $this->read();
        $s = $this->scenario;
        $gate = new InstallationQueryGate(function () use ($s): void {
            InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
                $s->owner,
                $this->calendar,
                '1',
                EntryPatch::in('en')->withVisibility('private')->withState('published'),
            );
        });
        $connection = SyntheticDatabase::connect(true, $gate);
        try {
            $this->refused(fn() => $this
                ->reader($connection)->read(null, $this->calendar, new OccurrenceQuery('2026-11-01', '2026-11-08')),
                'resource.not_found');
        } finally {
            $connection->close();
        }
    }

    public function testUnavailableTypeIsExplicitAndEmptyCalendarIsARealPage(): void
    {
        $empty = $this->read();
        self::assertSame([], $empty->items);
        self::assertNull($empty->nextCursor);
        self::assertSame('Invented calendar', $empty->collection->title);
        $this->event();
        $page = $this
            ->reader(types: new TypeRegistry([]))->read(
                null,
                $this->calendar,
                new OccurrenceQuery('2026-11-01', '2026-11-08'),
            );
        self::assertFalse($page->collection->typeAvailable);
        self::assertFalse($page->items[0]->publication->typeAvailable);
        self::assertSame('Invented event', $page->items[0]->publication->title);
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->scenario = new PublicationScenario();
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('strict_restart'));
        $this->calendar = $this->scenario->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
