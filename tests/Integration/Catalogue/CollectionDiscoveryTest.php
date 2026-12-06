<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Read\CollectionReadMembers;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Shared graph preparation without personal-run participation or time evaluation. */
final class CollectionDiscoveryTest extends TestCase
{
    private PublicationScenario $scenario;
    private Identity $root;

    /** @return iterable<string, array{string, int, ?string}> */
    public static function graphBoundaries(): iterable
    {
        yield 'eight existing placements' => ['depth', 8, null];
        yield 'ninth placement refuses' => ['depth', 9, 'composition.depth_exceeded'];
        yield 'cycle refuses' => ['cycle', 2, 'reader.collection_cycle'];
    }

    public function testRepeatedSharedBranchPreservesPathsAndAccumulatesOffsets(): void
    {
        $s = $this->scenario;
        $branch = $s->calendar('shared-branch')->id;
        $leaf = $s->event()->id;
        $first = $this->place($this->root, $branch, 2, 1800);
        $second = $this->place($this->root, $branch, 4, -900);
        $inner = $this->place($branch, $leaf, 1, 600);
        foreach ([false, true] as $compact) {
            $rows = $this->discover(compact: $compact);
            self::assertSame([$leaf->bytes(), $leaf->bytes()], array_column($rows, 'public_uuid'));
            self::assertSame([(string) $first . '/' . $inner, (string) $second . '/' . $inner],
                array_column($rows, 'placement_path'));
            self::assertSame([3, 5], array_column($rows, 'composed_days'));
            self::assertSame([2400, -300], array_column($rows, 'composed_seconds'));
        }
    }

    /** Structural fixture only; no programme-authoring workflow is claimed. */
    private function place(Identity $parent, Identity $child, ?int $days = null, ?int $seconds = null): Identity
    {
        $id = Identity::create();
        $s = $this->scenario;
        $s->connection->insert('collection_item', [
            'public_uuid' => $id->bytes(),
            'collection_id' => $s->internal($parent),
            'child_id' => $s->internal($child),
            'position' => 0,
            'offset_days' => $days,
            'offset_seconds' => $seconds,
        ], ['public_uuid' => ParameterType::BINARY]);

        return $id;
    }

    /** @return list<array<string, mixed>>
     * @phpstan-impure Current SQL state changes between calls.
     */
    private function discover(
        ?AuthenticatedAccount $actor = null,
        bool $compact = false,
        ?Connection $connection = null,
    ): array {
        $connection ??= $this->scenario->connection;
        self::assertInstanceOf(ReaderConnection::class, $connection);

        return (fn(): array => InjectedServices::make(Transactions::class, [$connection])->run(
            function () use ($actor, $compact, $connection): array {
                $rows = [];
                foreach ($this->batches($connection, $actor, $compact) as $batch) {
                    array_push($rows, ...$batch);
                }

                return $rows;
            },
        ))();
    }

    /** @return Generator<int, list<array<string, mixed>>> */
    private function batches(Connection $connection, ?AuthenticatedAccount $actor, bool $compact): Generator
    {
        // The real consumers own root/account admission; the shared walker receives that current scope.
        $access = InjectedServices::make(PublicationAccess::class, [$connection]);
        $account = $access->actor($actor);
        $root = $access->metadata($this->root);
        if (false === $root) {
            throw new DomainException('resource.not_found');
        }
        $scope = InjectedServices::make(PublicationReadScope::class, [$connection, $account]);
        yield from InjectedServices::make(CollectionDiscovery::class, [$connection, $compact, 'anchored' => true])
            ->fromRoot($root, $account, $scope);
    }

    public function testBoundedRootPrimingRetainsTruncatedLaterAndEmptyRoots(): void
    {
        $s = $this->scenario;
        $roots = [
            $this->root,
            $s->calendar('prime-second')->id,
            $s->calendar('prime-later')->id,
            $s->calendar('prime-empty')->id,
        ];
        $leaf = $s->event('prime-shared')->id;
        foreach ([499, 2, 1, 0] as $index => $count) {
            for ($row = 0; $row < $count; ++$row) {
                $this->place($roots[$index], $leaf, $row);
            }
        }
        $access = InjectedServices::make(PublicationAccess::class, [$s->connection]);
        $account = $access->actor($s->owner);
        $scope = InjectedServices::make(PublicationReadScope::class, [$s->connection, $account]);
        $members = InjectedServices::make(CollectionReadMembers::class, [$s->connection]);
        $members->prime(array_map($s->internal(...), $roots));
        $walker = InjectedServices::make(CollectionDiscovery::class, [$s->connection, true, true, $members]);
        foreach ([499, 2, 1, 0] as $index => $count) {
            $root = $access->metadata($roots[$index]);
            self::assertIsArray($root);
            $rows = [];
            foreach ($walker->fromRoot($root, $account, $scope) as $batch) {
                array_push($rows, ...$batch);
            }
            self::assertCount($count, $rows);
            self::assertSame(0 === $count ? [] : range(0, $count - 1), array_column($rows, 'composed_days'));
            self::assertCount($count, array_unique(array_column($rows, 'placement_path')));
        }
    }

    public function testSecondsRemainSeparateFromCivilDaysAndNoOffsetMeansZero(): void
    {
        $leaf = $this->scenario->event()->id;
        $this->place($this->root, $leaf, 0, 90000);
        $this->place($this->root, $leaf, 0, -90000);
        $this->place($this->root, $leaf);
        $rows = $this->discover();
        self::assertSame([0, 0, 0], array_column($rows, 'composed_days'));
        self::assertSame([90000, -90000, 0], array_column($rows, 'composed_seconds'));
    }

    public function testCurrentEditsAndLaterEntriesDoNotUseAnOldProgrammeSpan(): void
    {
        $s = $this->scenario;
        $first = $this->place($this->root, $s->event('first')->id, 0);
        $before = $this->discover();
        $s->connection->update(
            'collection_item',
            ['offset_days' => 5, 'position' => 99],
            ['public_uuid' => $first->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $last = $this->place($this->root, $s->event('later')->id, 20);
        $current = $this->discover();
        self::assertSame([(string) $last, (string) $first], array_column($current, 'placement_path'));
        self::assertSame([20, 5], array_column($current, 'composed_days'));
        self::assertSame($before[0]['placement_path'], $current[1]['placement_path']);
        self::assertSame($before[0]['public_uuid'], $current[1]['public_uuid']);
    }

    public function testRemovingOneRepeatedPlacementRetainsTheOtherIdentity(): void
    {
        $s = $this->scenario;
        $leaf = $s->event()->id;
        $first = $this->place($this->root, $leaf, 1);
        $second = $this->place($this->root, $leaf, 2);
        self::assertCount(2, $this->discover());
        $s->connection->delete(
            'collection_item',
            ['public_uuid' => $first->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $rows = $this->discover();
        self::assertSame([(string) $second], array_column($rows, 'placement_path'));
        self::assertSame([2], array_column($rows, 'composed_days'));
    }

    public function testPrivateOrHeldBranchDoesNotExposeItsOffsetsOrLeaves(): void
    {
        $s = $this->scenario;
        $branch = $s->calendar('private-branch', 'private')->id;
        $this->place($this->root, $branch, 10);
        $this->place($branch, $s->event('hidden')->id, 7);
        $this->place($this->root, $s->event('visible')->id, 3);
        self::assertSame([3], array_column($this->discover(), 'composed_days'));
        self::assertSame([17, 3], array_column($this->discover($s->owner), 'composed_days'));
        $s->connection->update('publication', ['moderation_state' => 'held'], ['id' => $s->internal($branch)]);
        self::assertSame([3], array_column($this->discover($s->owner), 'composed_days'));
    }

    public function testAnchoredLeafUsesItemLocalAccessEvenWithPrivateOrHeldCanonicalContext(): void
    {
        $s = $this->scenario;
        $leaf = $s->event()->id;
        $context = $s->calendar('private-context', 'private')->id;
        $s->connection->update(
            'content',
            ['canonical_schedule_id' => $s->internal($context)],
            ['id' => $s->internal($leaf)],
        );
        $this->place($this->root, $leaf, 5);
        self::assertSame([5], array_column($this->discover(), 'composed_days'));
        self::assertSame([5], array_column($this->discover($s->owner), 'composed_days'));
        $s->connection->update('publication', ['moderation_state' => 'held'], ['id' => $s->internal($context)]);
        self::assertSame([5], array_column($this->discover($s->owner), 'composed_days'));
    }

    #[DataProvider('graphBoundaries')]
    public function testAnchoredTraversalHasTheSameCycleAndDepthLimits(string $kind, int $depth, ?string $failure): void
    {
        $s = $this->scenario;
        $parent = $this->root;
        for ($index = 0; $index < $depth - 1; ++$index) {
            $next = $s->calendar('nested-' . $index)->id;
            $this->place($parent, $next, 1, 2);
            $parent = $next;
        }
        $this->place($parent, 'cycle' === $kind ? $this->root : $s->event()->id, 1, 2);
        if (null !== $failure) {
            $this->expectExceptionMessage($failure);
        }
        $rows = $this->discover();
        self::assertCount(1, $rows);
        self::assertSame($depth, $rows[0]['composed_days']);
        self::assertSame($depth * 2, $rows[0]['composed_seconds']);
        self::assertSame(295, \strlen($rows[0]['placement_path']));
    }

    public function testAnchoredPreparationReadsNoTemporalCacheTextOrPayload(): void
    {
        $this->place($this->root, $this->scenario->event()->id, 2147483647, -2147483648);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $rows = $this->discover(connection: $connection, compact: true);
            self::assertSame([2147483647], array_column($rows, 'composed_days'));
            self::assertSame([-2147483648], array_column($rows, 'composed_seconds'));
            foreach (
                [
                    'publication_text',
                    'FROM time_rule',
                    'FROM cache_occurrence',
                    'cache_evaluation_coverage',
                    'attributes',
                    'settings',
                ] as $forbidden
            ) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $forbidden)),
                    ));
            }
        } finally {
            $connection->close();
        }
    }

    public function testAnchoredConsumerRetainsTheCurrentPlacementLock(): void
    {
        $placement = $this->place($this->root, $this->scenario->event()->id, 1);
        $connection = $this->scenario->connection;
        self::assertInstanceOf(ReaderConnection::class, $connection);
        $other = SyntheticDatabase::connect();
        try {
            (fn() => InjectedServices::make(Transactions::class, [$connection])->run(
                function () use ($connection, $other, $placement): void {
                    $rows = iterator_to_array($this->batches($connection, null, false));
                    self::assertCount(1, $rows);
                    $other->beginTransaction();
                    try {
                        $other->fetchOne(
                            'SELECT id FROM collection_item WHERE public_uuid=? FOR UPDATE NOWAIT',
                            [$placement->bytes()],
                            [ParameterType::BINARY],
                        );
                        self::fail('Current placement offsets must stay locked until the consumer completes.');
                    } catch (DriverException $failure) {
                        self::assertContains($failure->getSQLState(), ['HY000', '40001']);
                    } finally {
                        $other->rollBack();
                    }
                },
            ))();
        } finally {
            $other->close();
        }
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->root = $this->scenario->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
