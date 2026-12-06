<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;

/** The materialized source's full policy/exception/guard contract is inherited, with ordered consumption. */
final class OrderedFixedCalendarOccurrencesTest extends FixedCalendarOccurrencesTest
{
    protected bool $ordered = true;
    protected bool $setBased = true;

    /** @return iterable<string, array{string}> */
    public static function unreadableAncestors(): iterable
    {
        foreach (['private', 'registered', 'draft', 'held', 'missing-type', 'missing', 'cycle', 'too-deep'] as $case) {
            yield $case => [$case];
        }
    }

    /** @return iterable<string,array{bool}> */
    public static function windowSelections(): iterable
    {
        yield 'bounded page' => [false];
        yield 'complete window before filtering' => [true];
    }

    /** @return iterable<string,array{int}> */
    public static function nativePageSizes(): iterable
    {
        yield 'small' => [30];
        yield 'large' => [100];
    }

    public function testNestedCollectionKeepsCanonicalRemainderAndNativeDirectLeaves(): void
    {
        $visible = $this->event();
        $nested = $this->s->calendar('nested-probe')->id;
        $this->s->connection->insert('collection_item', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $this->s->internal($this->root),
            'child_id' => $this->s->internal($nested),
            'position' => 0,
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->assertEarlyGeneralFallback($visible);
    }

    private function assertEarlyGeneralFallback(Identity $visible): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $page = $this
                ->reader($connection)->read(null, $this->root, new OccurrenceQuery('2026-11-01', '2026-11-08'));
            self::assertSame([(string) $visible],
                array_map(static fn($item): string => (string) $item->publication->id, $page->items));
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'SUM(COUNT(*)) OVER () total_members'),
                ),
            );
            self::assertSame([],
                array_values(
                    array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, 'required_facts')),
                ),
                'Nested shapes must fall back before fixed-fact proof/preparation.');
            self::assertEquals(
                $this
                    ->reader(canonical: true)->read(
                        null,
                        $this->root,
                        new OccurrenceQuery('2026-11-01', '2026-11-08'),
                    )->items,
                $page->items,
            );
        } finally {
            $connection->close();
        }
    }

    public function testCanonicalChildUsesNativeAdmissionWithItemLocalAudience(): void
    {
        $visible = $this->event();
        $hidden = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $parent = $this->s->calendar('canonical-probe', 'private')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($parent)],
            ['id' => $this->s->internal($hidden)],
        );
        $this->assertNativeAdmission([$visible, $hidden]);
        $this->equivalent();
    }

    /** @param list<Identity> $expected */
    private function assertNativeAdmission(array $expected): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $page = $this
                ->reader($connection)->read(null, $this->root, new OccurrenceQuery('2026-11-01', '2026-11-08'));
            self::assertSame(array_map(static fn(Identity $id): string => (string) $id, $expected),
                array_map(static fn($item): string => (string) $item->publication->id, $page->items));
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'SUM(COUNT(*)) OVER () total_members'),
                ),
            );
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_contains($sql, 'shared_fixed_fact'),
                    ),
                ),
                'The production reader uses authoritative rules without a copied fixed-fact table.');
            self::assertCount(
                2,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT r.rule_id id'),
                ),
                'Both native DATE/UTC frontiers use authoritative rules.',
            );
        } finally {
            $connection->close();
        }
    }

    public function testCanonicalParentAddedAfterTheHintDoesNotChangeChildAudience(): void
    {
        $hidden = $this->event();
        $visible = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $parent = $this->s->calendar('late-canonical-probe', 'private')->id;
        $changed = false;
        $gate = new InstallationQueryGate(function () use ($hidden, $parent, &$changed): void {
            $this->s->connection->update(
                'content',
                ['canonical_schedule_id' => $this->s->internal($parent)],
                ['id' => $this->s->internal($hidden)],
            );
            $changed = true;
        }, 'SUM(COUNT(*)) OVER () total_members', contains: true);
        $connection = SyntheticDatabase::connect(true, $gate);
        try {
            $page = $this
                ->reader($connection)->read(null, $this->root, new OccurrenceQuery('2026-11-01', '2026-11-08'));
            self::assertTrue($changed);
            self::assertSame([(string) $hidden, (string) $visible],
                array_map(static fn($item): string => (string) $item->publication->id, $page->items));
        } finally {
            $connection->close();
        }
    }

    public function testFullCanonicalChainAndMixedLeavesEqualTheGeneralPage(): void
    {
        $leaf = $this->event();
        $this->canonicalChain($leaf, 7);
        $ordinary = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $this->assertNativeAdmission([$leaf, $ordinary]);
        $this->equivalent();
    }

    /** @return list<Identity> Parents from immediate to outermost, without adding memberships. */
    private function canonicalChain(Identity $leaf, int $levels): array
    {
        $chain = [];
        $previous = $leaf;
        for ($i = 0; $i < $levels; ++$i) {
            $parent = 0 === $i % 2
                ? $this->s->calendar('chain-' . $levels . '-' . $i)->id
                : $this->s->event(
                    'context-' . $levels . '-' . $i,
                )->id;
            $this->s->connection->update(
                0 === $i % 2 ? 'content' : 'collection',
                [0 === $i % 2 ? 'canonical_schedule_id' : 'context_content_id' => $this->s->internal($parent)],
                ['id' => $this->s->internal($previous)],
            );
            $chain[] = $previous = $parent;
        }

        return $chain;
    }

    #[DataProvider('unreadableAncestors')]
    public function testUnreadableOrMalformedCanonicalContextCannotConcealAReadableChildProviderFailure(string $case,
    ): void {
        $hidden = $this->event();
        $visible = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $good = $this->s->calendar('good-parent')->id;
        $bad = $this->s->calendar('bad-parent')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($good)],
            ['id' => $this->s->internal($visible)],
        );
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($bad)],
            ['id' => $this->s->internal($hidden)],
        );
        if (\in_array($case, ['private', 'registered'], true)) {
            $this->s->connection->update('publication', ['visibility' => $case], ['id' => $this->s->internal($bad)]);
        } elseif ('draft' === $case || 'held' === $case) {
            $this->s->connection->update(
                'publication',
                ['draft' === $case ? 'state' : 'moderation_state' => $case],
                ['id' => $this->s->internal($bad)],
            );
        } elseif ('cycle' === $case) {
            $other = $this->s->event('cycle-context')->id;
            $this->s->connection->update(
                'collection',
                ['context_content_id' => $this->s->internal($other)],
                ['id' => $this->s->internal($bad)],
            );
            $this->s->connection->update(
                'content',
                ['canonical_schedule_id' => $this->s->internal($bad)],
                ['id' => $this->s->internal($other)],
            );
        } elseif ('too-deep' === $case) {
            $this->canonicalChain($hidden, 8);
        } else {
            $key = $this->s->internal($bad);
            $this->s->connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
            try {
                $this->s->connection->delete('missing' === $case ? 'publication' : 'collection', ['id' => $key]);
            } finally {
                $this->s->connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
            }
        }
        $this->s->connection->update(
            'time_rule',
            ['provider_key' => 'hidden.unavailable'],
            ['id' => $this->rule($hidden)],
        );
        foreach ([false, true] as $canonical) {
            try {
                $this
                    ->reader(canonical: $canonical)->read(
                        null,
                        $this->root,
                        new OccurrenceQuery('2026-11-01', '2026-11-08'),
                    );
                self::fail('A readable child still requires its provider, regardless of unrelated context.');
            } catch (DomainException $failure) {
                self::assertSame('time.provider_unavailable', $failure->getMessage());
            }
        }
    }

    public function testParentAndChildGrantsDoNotBecomeAnAncestorVetoForPublicChildren(): void
    {
        $allowed = $this->event();
        $other = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $firstParent = $this->s->calendar('first-private-parent', 'private')->id;
        $otherParent = $this->s->calendar('other-private-parent', 'private')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($firstParent)],
            ['id' => $this->s->internal($allowed)],
        );
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($otherParent)],
            ['id' => $this->s->internal($other)],
        );
        $actor = $this->s->accounts->active('CanonicalScoped', 'canonical-scoped@example.invalid');
        $role = $this->s->accounts->role(['publication.read_private']);
        $roleId = Identity::fromBytes(
            (string) $this->s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $assignments = InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock],
        );
        $assignments->assign(
            $this->s->admin,
            $actor->id,
            $roleId,
            TestAccounts::roleVersionFor($this->s->connection, $roleId),
            RoleScope::publication($firstParent),
        );
        $assignments->assign(
            $this->s->admin,
            $actor->id,
            $roleId,
            TestAccounts::roleVersionFor($this->s->connection, $roleId),
            RoleScope::publication($other),
        );
        $actor = $this->s->accounts->login->password(
            'CanonicalScoped',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08');
        $actual = $this->reader()->read($actor, $this->root, $query);
        self::assertSame([(string) $allowed, (string) $other],
            array_map(static fn($item): string => (string) $item->publication->id, $actual->items));
        self::assertEquals($this->reader(canonical: true)->read($actor, $this->root, $query)->items, $actual->items);
        $this->s->connection->update(
            'publication',
            ['moderation_state' => 'held'],
            ['id' => $this->s->internal($firstParent)],
        );
        self::assertCount(2, $this->reader()->read($actor, $this->root, $query)->items);
    }

    public function testStrictCursorDependsOnOffPageChildAndNotUnrelatedAncestorMetadata(): void
    {
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::StrictRestart);
        $this->event();
        $later = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $chain = $this->canonicalChain($later, 3);
        $parent = $this->s->internal($chain[2]);
        $original = $this->s->connection->fetchOne('SELECT default_locale FROM publication WHERE id=?', [$parent]);
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        self::assertNotNull($first->nextCursor);
        $next = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor);
        $this->s->connection->update('publication', ['default_locale' => 'de'], ['id' => $parent]);
        self::assertSame((string) $later, (string) $this->read($next)->items[0]->publication->id);
        $this->s->connection->update('publication', ['default_locale' => $original], ['id' => $parent]);
        self::assertSame((string) $later, (string) $this->read($next)->items[0]->publication->id);
        $this->s->connection->update('publication', ['default_locale' => 'de'], ['id' => $this->s->internal($later)]);
        try {
            $this->read($next);
            self::fail('Current off-page child facts remain strict continuation dependencies.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.restart_required', $failure->getMessage());
        }
    }

    #[DataProvider('windowSelections')]
    public function testSelectedDatePrefixRemainsFirstWhenTheUtcFrontierIsOpened(bool $complete): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::zoned('2026-11-02T12:00:00', null, 'UTC'));
        $entered = false;
        $gate = new InstallationQueryGate(static function () use (&$entered): void {
            // The DATE slot has completed before the independent UTC frontier is opened.
            $entered = true;
        }, "AND r.shape='zoned'", contains: true);
        $connection = SyntheticDatabase::connect(true, $gate);
        try {
            $source = InjectedServices::make(
                CalendarOccurrences::class,
                [
                    $connection,
                    $this->s->accounts->clock,
                    new RuleRegistry([new FixedRuleProvider()]),
                    'policies' => $this->readPolicy,
                ],
            );
            $reader = InjectedServices::make(
                CollectionOccurrences::class,
                [
                    $source,
                    $this->s->types,
                    new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-fixed-key-', 4)),
                ],
            );
            $page = $reader->read(
                null,
                $this->root,
                new OccurrenceQuery(
                    '2026-11-01', '2026-11-08', pageSize: 1,
                    filters: new OccurrenceFilters(temporal: $complete ? 'not_past' : null),
                ),
            );
            self::assertTrue($entered);
            self::assertCount(1, $page->items);
            self::assertSame('2026-11-01', $page->items[0]->time->startDate);
            self::assertNotNull($page->nextCursor);
        } finally {
            $connection->close();
        }
    }

    public function testLargeGroupingHintRetainsValidPageResultsWithoutAMeter(): void
    {
        for ($i = 0; $i < 1024; ++$i) {
            $this->event();
        }
        $zoned = $this->event(FixedTimeDefinition::zoned('2026-10-31T23:30:00.123456', '2026-11-01T01:00:00', 'UTC'));
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 3);
            $page = $this->reader($connection)->read(null, $this->root, $query);
            self::assertCount(3, $page->items);
            self::assertNotNull($page->nextCursor);
            self::assertCount(
                3,
                array_unique(array_map(static fn($item): string => (string) $item->publication->id, $page->items)),
            );
            self::assertSame((string) $zoned, (string) $page->items[0]->publication->id);
            self::assertSame('2026-10-31 23:30:00.123456', $page->items[0]->time->startUtc);
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_starts_with(
                        $sql,
                        'SELECT TABLE_ROWS FROM information_schema.TABLES',
                    ),
                ),
            );
            self::assertTrue(
                array_any(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'LIMIT 1)=1')
                        && str_contains(
                            $sql,
                            "r.shape='zoned'",
                        ),
                ),
            );
            $this->equivalent($query);
        } finally {
            $connection->close();
        }
    }

    public function testOnePrivateGrantDoesNotAdmitPeersAndIsIndependentOfCanonicalContext(): void
    {
        $one = $this->event(visibility: 'private');
        $other = $this->event(FixedTimeDefinition::date('2026-11-03'), 'private');
        $this->s->connection->update('time_rule', ['provider_key' => 'hidden.missing'], ['id' => $this->rule($other)]);
        $actor = $this->s->accounts->active('PreparedScoped', 'prepared-scoped@example.invalid');
        $role = $this->s->accounts->role(['publication.read_private']);
        $roleId = Identity::fromBytes(
            (string) $this->s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock])->assign(
            $this->s->admin,
            $actor->id,
            $roleId,
            TestAccounts::roleVersionFor($this->s->connection, $roleId),
            RoleScope::publication($one),
        );
        $actor = $this->s->accounts->login->password(
            'PreparedScoped',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08');
        $page = $this->reader()->read($actor, $this->root, $query);
        self::assertSame([(string) $one],
            array_map(static fn($item): string => (string) $item->publication->id, $page->items));
        $parent = $this->s->calendar('private-prepared-parent', 'private')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($parent)],
            ['id' => $this->s->internal($one)],
        );
        self::assertSame([(string) $one],
            array_map(static fn($item): string => (string) $item->publication->id,
                $this
                    ->reader()->read($actor, $this->root, $query)->items));
    }

    public function testConcurrentVisibilityChangeCanPruneThisPageAndIsEnforcedNextRequest(): void
    {
        $first = $this->event();
        $second = $this->event(FixedTimeDefinition::date('2026-11-03'));
        $changed = false;
        $gate = new InstallationQueryGate(function () use ($first, &$changed): void {
            InjectedServices::make(
                PublicationEdits::class,
                [$this->s->connection, $this->s->accounts->clock, $this->s->types],
            )->update(
                $this->s->owner,
                $first,
                $this->s->version($first),
                EntryPatch::in('en')->withVisibility('private'),
            );
            $changed = true;
        }, 'SUM(COUNT(*)) OVER () total_members', contains: true);
        $connection = SyntheticDatabase::connect(true, $gate);
        try {
            $page = $this
                ->reader($connection)->read(null, $this->root, new OccurrenceQuery('2026-11-01', '2026-11-08'));
            self::assertTrue($changed, 'The Core visibility edit must commit during the ordinary read.');
            self::assertFalse($connection->isTransactionActive());
            self::assertSame([(string) $second],
                array_map(static fn($item): string => (string) $item->publication->id, $page->items));
            $next = $this
                ->reader($connection)->read(null, $this->root, new OccurrenceQuery('2026-11-01', '2026-11-08'));
            self::assertSame([(string) $second],
                array_map(static fn($item): string => (string) $item->publication->id, $next->items));
        } finally {
            $connection->close();
        }
    }

    public function testLaterUnsupportedBatchCannotHideBehindAnAlreadySelectedFirstPage(): void
    {
        $this->seedRules(500);
        $last = $this->s->connection->fetchOne('SELECT MAX(id) FROM time_rule');
        $this->s->connection->update(
            'time_rule',
            ['provider_key' => 'missing.provider', 'start_date' => '2026-01-01', 'end_date' => '2026-01-02'],
            ['id' => $last],
        );
        $this->expectExceptionMessage('time.provider_unavailable');
        $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
    }

    /** @return list<string> A single owner's independent series share one time bucket. */
    private function seedRules(int $extra): array
    {
        $event = $this->event();
        $row = $this->s->connection->fetchAssociative('SELECT * FROM time_rule WHERE id=?', [$this->rule($event)]);
        self::assertIsArray($row);
        $series = [(string) Identity::fromBytes((string) $row['public_uuid'])];
        unset($row['id'], $row['read_guard'], $row['read_supported'], $row['read_bytes'], $row['identity_digest'], $row['relative_result_shape'], $row['relative_start_time'], $row['relative_duration_days'], $row['parameter_bytes'], $row['relative_context_free']);
        for ($i = 0; $i < $extra; ++$i) {
            $id = Identity::create();
            $row['public_uuid'] = $id->bytes();
            $this->s->connection->insert(
                'time_rule',
                $row,
                ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
            );
            $series[] = (string) $id;
        }

        return $series;
    }

    public function testLaterBatchRawMutationRequiresRestartOfAnAlreadySelectedPrefix(): void
    {
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::StrictRestart);
        $this->seedRules(505);
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        self::assertNotNull($first->nextCursor);
        $last = $this->s->connection->fetchOne('SELECT MAX(id) FROM time_rule');
        $this->s->connection->update('time_rule', ['end_fold_policy' => 'earlier'], ['id' => $last]);
        $this->expectExceptionMessage('cursor.restart_required');
        $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor));
    }

    public function testUnsupportedRuleAfterCompletedPrefixesStillRefusesTheWholePage(): void
    {
        $this->seedRules(1001);
        $last = $this->s->connection->fetchOne('SELECT MAX(id) FROM time_rule');
        $this->s->connection->update(
            'time_rule',
            ['provider_key' => 'missing.provider', 'start_date' => '2026-01-01', 'end_date' => '2026-01-02'],
            ['id' => $last],
        );
        $this->expectExceptionMessage('time.provider_unavailable');
        $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
    }

    #[DataProvider('nativePageSizes')]
    public function testCompleteTieTraversalCrossesNativeChunksAndKeepsTheExactHashOrder(int $pageSize): void
    {
        $series = $this->seedRules(520);
        usort(
            $series,
            static fn(string $a, string $b): int => strcmp(
                hash('sha256', '["' . $a . '","unit"]'),
                hash('sha256', '["' . $b . '","unit"]'),
            ),
        );
        $seen = [];
        $cursor = null;
        do {
            $page = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $pageSize, after: $cursor));
            foreach ($page->items as $item) {
                $seen[] = (string) $item->target->series;
            }
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame($series, $seen);
        self::assertCount(521, array_unique($seen));
    }

    public function testHistoricalIanaDatesAreNotRestrictedToFourteenHourFloatingSlack(): void
    {
        $this->event(FixedTimeDefinition::date('1800-01-01'));
        $this->event(FixedTimeDefinition::zoned('1800-01-01T15:56:08', null, 'UTC'));
        $query = new OccurrenceQuery('1800-01-01', '1800-01-02', 'Asia/Manila');
        $this->equivalent($query);
        self::assertCount(2, $this->read($query)->items);
    }

    protected function setUp(): void
    {
        parent::setUp();
        // These oracle comparisons deliberately mutate authoritative SQL. The intended
        // controlled default and its stale-temporal interval have separate freshness cases.
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
    }
}
