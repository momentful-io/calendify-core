<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\CompositionScenario;
use Calendify\Core\Tests\Fixtures\Publishing\HeavyMemberships;
use Calendify\Core\Tests\Fixtures\Publishing\RepeatableCollectionType;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

final class CompositionTest extends TestCase
{
    private CompositionScenario $scenario;

    public function testInstalledCalendarPolicyRejectsNestedAndRelativePlacement(): void
    {
        $base = $this->scenario->base;
        $calendar = $base->calendar();
        $nested = $this->scenario->collection('nested-one');
        $event = $base->event();
        $this->denied(fn() => $this->scenario->attach($calendar->id, $nested->id), 'membership.type_invalid');
        $this->denied(fn() => $this->scenario->attach($calendar->id, $event->id, 1), 'membership.type_invalid');
        self::assertSame(0, $this->rowCount('collection_item'));
        self::assertSame('1', $base->version($calendar->id));
        $this->assertTopologyFree();
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('A refused Core operation succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    private function rowCount(string $table): int
    {
        return (int) $this->scenario->base->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    private function assertTopologyFree(): void
    {
        $connection = SyntheticDatabase::connect();
        self::assertSame('released', (new TopologyLock($connection, 0))->run(static fn(): string => 'released'));
        $connection->close();
    }

    public function testProviderGetsAuthorizedContextAndRunsOnlyAfterCurrentChildAccess(): void
    {
        $base = $this->scenario->base;
        $parent = $this->scenario->collection('authorized-parent');
        $child = $base->event('private-child', 'private');
        $editor = $base->editor('CompositionEditor', ['calendar.manage']);
        $this->denied(
            fn() => $this->scenario->members->attach(
                $editor,
                Identity::create(),
                new MembershipDraft($parent->id, $child->id),
                '1',
            ),
            'access.denied',
        );
        self::assertSame(0, $this->scenario->provider->memberValidations);
        $this->scenario->attach($parent->id, $child->id);
        $context = $this->scenario->provider->memberContext();
        self::assertNotNull($context);
        self::assertSame((string) $base->owner->id, (string) $context->authority->actor);
        self::assertSame((string) $base->publisher, (string) $context->authority->publisher);
        self::assertSame('calendify.event', $context->childType->key);
        self::assertSame(['date'], $context->childTimeShapes);
    }

    public function testOffsetsReorderAndRevisionPreserveIdentityAndNeverReassignAChild(): void
    {
        $base = $this->scenario->base;
        $parent = $this->scenario->collection('offset-parent');
        $child = $base->event();
        $other = $base->event('other-event');
        $digest = $base->connection->fetchFirstColumn('SELECT temporal_digest FROM time_rule ORDER BY id');
        $placement = $this->scenario->attach($parent->id, $child->id, 2);
        $this->scenario->members->reposition($base->owner, $parent->id, $placement->id, '2', 7);
        self::assertSame(2, (int) $base->connection->fetchOne('SELECT offset_days FROM collection_item'));
        $this->scenario->members->revise(
            $base->owner,
            $placement->id,
            new MembershipDraft($parent->id, $child->id, 8, 5, -60),
            '3',
        );
        $offsets = $base->connection->fetchAssociative('SELECT offset_days,offset_seconds FROM collection_item');
        self::assertIsArray($offsets);
        self::assertSame([5, -60], array_map('intval', array_values($offsets)));
        $this->denied(
            fn() => $this->scenario->members->revise(
                $base->owner,
                $placement->id,
                new MembershipDraft($parent->id, $other->id),
                '4',
            ),
            'membership.identity_conflict',
        );
        self::assertSame('4', $base->version($parent->id));
        self::assertSame(
            $digest,
            $base->connection->fetchFirstColumn('SELECT temporal_digest FROM time_rule ORDER BY id'),
        );
        self::assertSame(
            $placement->id->bytes(),
            $base->connection->fetchOne('SELECT public_uuid FROM collection_item'),
        );
    }

    public function testUnsupportedPayloadBlocksSemanticMutationWithoutLosingItOrBlockingReferenceCleanup(): void
    {
        $base = $this->scenario->base;
        $parent = $this->scenario->collection('opaque-parent');
        $child = $base->event();
        $placement = $this->scenario->attach($parent->id, $child->id);
        $base->connection->executeStatement(
            'UPDATE collection SET settings=? WHERE id=?',
            ['{"schema":"urn:example:repeatable:99","data":{"future":[]}}', $base->internal($parent->id)],
        );
        $before = $base->connection->fetchOne('SELECT settings FROM collection');
        try {
            $this->scenario->members->reposition($base->owner, $parent->id, $placement->id, '2', 1);
            self::fail('An unknown payload must not be semantically edited.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('payload.wrong_selector', $failure->getMessage());
        }
        self::assertSame($before, $base->connection->fetchOne('SELECT settings FROM collection'));
        $this->scenario->members->remove($base->owner, $parent->id, $placement->id, '2');
        self::assertSame(0, $this->rowCount('collection_item'));
    }

    public function testSelfAndIndirectCyclesRollbackAndReleaseTheConnectionLock(): void
    {
        $base = $this->scenario->base;
        $one = $this->scenario->collection('cycle-one');
        $two = $this->scenario->collection('cycle-two');
        $this->denied(fn() => $this->scenario->attach($one->id, $one->id), 'composition.cycle');
        $this->assertTopologyFree();
        $this->scenario->attach($one->id, $two->id);
        $this->denied(fn() => $this->scenario->attach($two->id, $one->id), 'composition.cycle');
        self::assertSame(1, $this->rowCount('collection_item'));
        self::assertSame('1', $base->version($two->id));
        $this->assertTopologyFree();
    }

    public function testEightSegmentLeafPathWorksAndAddingAnAncestorCannotMakeItNine(): void
    {
        $nodes = $this->scenario->chain(7);
        $event = $this->scenario->base->event();
        $this->scenario->attach($nodes[7], $event->id);
        $above = $this->scenario->collection('above-root');
        $this->denied(fn() => $this->scenario->attach($above->id, $nodes[0]), 'composition.depth_exceeded');
        self::assertSame(8, $this->rowCount('collection_item'));
        self::assertSame('1', $this->scenario->base->version($above->id));
        $this->assertTopologyFree();
    }

    public function testLeafAttachAlsoRejectsANinthSegmentUnderAnExistingEmptyComposition(): void
    {
        $nodes = $this->scenario->chain(8);
        $event = $this->scenario->base->event();
        $this->denied(fn() => $this->scenario->attach($nodes[8], $event->id), 'composition.depth_exceeded');
        self::assertSame(8, $this->rowCount('collection_item'));
        self::assertSame('1', $this->scenario->base->version($nodes[8]));
    }

    public function testTwoEditorsCannotCommitOppositeCollectionEdges(): void
    {
        $one = $this->scenario->collection('opposite-one')->id;
        $two = $this->scenario->collection('opposite-two')->id;
        $results = $this->race($one, $two, $two, $one);
        sort($results);
        self::assertSame(['composition.cycle', 'success'], $results);
        $this->assertCommittedRows(1);
    }

    /** @return list<string> */
    private function race(Identity $oneParent, Identity $oneChild, Identity $twoParent, Identity $twoChild): array
    {
        $base = $this->scenario->base;
        $editor = $base->editor('GraphEditor', ['calendar.manage']);
        $owner = $base->owner;
        $base->connection->close();
        $work = static function (AuthenticatedAccount $actor, Identity $parent, Identity $child): string {
            $connection = SyntheticDatabase::connect();
            try {
                self::members($connection)->attach(
                    $actor,
                    Identity::create(),
                    new MembershipDraft($parent, $child),
                    '1',
                );

                return 'success';
            } catch (DomainException $failure) {
                return $failure->getMessage();
            } finally {
                $connection->close();
            }
        };

        return ParallelWorkers::run(
            [
                fn(): string => $work($owner, $oneParent, $oneChild),
                fn(): string => $work($editor, $twoParent, $twoChild),
            ],
        );
    }

    private static function members(Connection $connection): Memberships
    {
        return InjectedServices::make(
            Memberships::class,
            [
                $connection,
                new MockClock('2026-10-25T12:00:00+00:00'),
                new TypeRegistry([new EventType(), new CalendarType(), new RepeatableCollectionType()]),
            ],
        );
    }

    private function assertCommittedRows(int $count): void
    {
        $connection = SyntheticDatabase::connect();
        self::assertSame($count, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        $connection->close();
    }

    public function testIndependentTopologyEditsCannotTogetherGrowAPathToNine(): void
    {
        $nodes = $this->scenario->chain(7);
        $above = $this->scenario->collection('race-above')->id;
        $below = $this->scenario->collection('race-below')->id;
        $results = $this->race($above, $nodes[0], $nodes[7], $below);
        sort($results);
        self::assertSame(['composition.depth_exceeded', 'success'], $results);
        $this->assertCommittedRows(8);
    }

    public function testLeafAndAncestorEditCannotRacePastTheDepthInvariant(): void
    {
        $nodes = $this->scenario->chain(7);
        $above = $this->scenario->collection('leaf-race-above')->id;
        $leaf = $this->scenario->base->event()->id;
        $results = $this->race($above, $nodes[0], $nodes[7], $leaf);
        sort($results);
        self::assertSame(['composition.depth_exceeded', 'success'], $results);
        $this->assertCommittedRows(8);
    }

    public function testLeafDoesNotWaitForAnUnrelatedHeldTopologyLock(): void
    {
        $base = $this->scenario->base;
        $parent = $base->calendar()->id;
        $child = $base->event()->id;
        $owner = $base->owner;
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if (false === $pair) {
            throw new RuntimeException('test.socket_failed');
        }
        $base->connection->close();
        $results = ParallelWorkers::run([
            static function () use ($pair): string {
                fclose($pair[1]);
                stream_set_timeout($pair[0], 10);
                $connection = SyntheticDatabase::connect();
                (new TopologyLock($connection))->run(static function () use ($pair): void {
                    fwrite($pair[0], "locked\n");
                    if ("leaf committed\n" !== fgets($pair[0])) {
                        throw new RuntimeException('test.leaf_blocked_on_topology');
                    }
                });
                fclose($pair[0]);
                $connection->close();

                return 'lock_released';
            },
            static function () use ($pair, $owner, $parent, $child): string {
                fclose($pair[0]);
                stream_set_timeout($pair[1], 10);
                if ("locked\n" !== fgets($pair[1])) {
                    throw new RuntimeException('test.lock_not_acquired');
                }
                $connection = SyntheticDatabase::connect();
                self::members($connection)->attach(
                    $owner,
                    Identity::create(),
                    new MembershipDraft($parent, $child),
                    '1',
                );
                fwrite($pair[1], "leaf committed\n");
                fclose($pair[1]);
                $connection->close();

                return 'leaf_success';
            },
        ]);
        fclose($pair[0]);
        fclose($pair[1]);
        self::assertSame(['lock_released', 'leaf_success'], $results);
        $this->assertCommittedRows(1);
    }

    public function testTopologyRemovalTimesOutWithoutMutationAndUnauthorizedPreflightNeverEntersTheLock(): void
    {
        $base = $this->scenario->base;
        $parent = $this->scenario->collection('remove-parent')->id;
        $child = $this->scenario->collection('remove-child')->id;
        $placement = $this->scenario->attach($parent, $child);
        $other = $this->scenario->collection('remove-other')->id;
        $blocker = SyntheticDatabase::connect();
        (new TopologyLock($blocker))->run(function () use ($base, $parent, $other, $placement): void {
            $members = InjectedServices::make(
                Memberships::class,
                [$base->connection, $base->accounts->clock, $this->scenario->types, 'topologyTimeoutSeconds' => 0],
            );
            $this->denied(fn() => $members->remove($base->owner, $parent, $placement->id, '2'), 'composition.busy');
            $this->denied(
                fn() => $members->attach($base->admin, Identity::create(), new MembershipDraft($parent, $other), '2'),
                'access.denied',
            );
            self::assertSame(1, $this->rowCount('collection_item'));
        });
        $blocker->close();
        $this->scenario->members->remove($base->owner, $parent, $placement->id, '2');
        self::assertSame(0, $this->rowCount('collection_item'));
        $this->assertTopologyFree();
    }

    public function testTopologyChangeValidatesTheFullTwentyThousandMemberDefinition(): void
    {
        $base = $this->scenario->base;
        $heavy = $base->calendar('heavy-metadata-calendar')->id;
        $parent = $this->scenario->collection('heavy-parent')->id;
        HeavyMemberships::seed($base->connection, $base->publisher, $base->internal($heavy));
        $memoryBefore = memory_get_usage(true);
        $started = hrtime(true);
        $result = $this->scenario->attach($parent, $heavy);
        $elapsed = (hrtime(true) - $started) / 1000000;
        self::assertSame('2', $result->collectionVersion);
        self::assertSame(20001, $this->rowCount('collection_item'));
        $this->assertTopologyFree();
        file_put_contents('/tmp/calendify-topology-20k.json', json_encode([
            'scope' => 'One complete Core topology attach over20000 synthetic metadata members; no occurrence reader/HTTP/import throughput claim',
            'members' => 20000,
            'elapsed_ms' => $elapsed,
            'memory_before_bytes' => $memoryBefore,
            'memory_after_bytes' => memory_get_usage(true),
            'peak_process_bytes_including_fixture' => memory_get_peak_usage(true),
        ], JSON_THROW_ON_ERROR));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new CompositionScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->base->connection->close();
        }
    }
}
