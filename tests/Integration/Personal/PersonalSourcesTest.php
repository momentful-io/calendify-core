<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Personal\Source\PersonalSelectionSource;
use Calendify\Core\Module\Personal\Source\PersonalSources;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Personal\PersonalSourceScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Owner-bound authored capture, not complete target/run/path policy or stream delivery. */
final class PersonalSourcesTest extends TestCase
{
    private PersonalSourceScenario $s;

    /** @return iterable<string, array{string, string}> */
    public static function unusableOwners(): iterable
    {
        yield 'blocked' => ['state', 'blocked'];
        yield 'pending' => ['state', 'pending'];
        yield 'stale security version' => ['security_version', '3'];
        yield 'nonhuman assertion' => ['kind', 'integration'];
    }

    /** @return iterable<string, array{string}> */
    public static function lockedSources(): iterable
    {
        yield 'selection' => ['personal_selection'];
        yield 'participation' => ['collection_subscription'];
        yield 'run' => ['collection_run'];
    }

    public function testHumanOwnerNeedsNoPublisherAndEditorsCannotReadAnotherOwnersFacts(): void
    {
        $s = $this->s;
        $marks = (new CoreServices($s->base->connection, $s->base->accounts->clock))->personalMarks();
        $marks->set($s->alice, $s->root, 'follow', true);
        $marks->set($s->alice, $s->event, 'like', true);
        $marks->set($s->alice, $s->event, 'ignore', true);
        $marks->set($s->alice, $s->event, 'share', true);
        $run = $s->run($s->alice);
        $s->run($s->alice, 'ended');
        $s->run($s->alice, 'pending');
        $s->run($s->base->owner);
        $source = $this->capture();
        self::assertSame($s->base->accounts->internal($s->alice), $source->owner->id);
        self::assertSame(['follow', 'like', 'ignore'], array_column($source->selections, 'kind'));
        self::assertSame([(string) $run], array_map(static fn($r): string => (string) $r->id, $source->runs));
        self::assertSame(['2026-03-28', 'Europe/Berlin'],
            [(string) $source->runs[0]->anchor, $source->runs[0]->timezone]);
        self::assertSame([], $this->capture($s->base->admin)->selections);
        self::assertSame([], $this->capture($s->base->admin)->runs);
        $editor = $s->base->editor('ReaderEditor', ['publication.read_private']);
        self::assertSame([], $this->capture($editor)->selections);
        self::assertSame([], $this->capture($editor)->runs);
    }

    private function capture(
        ?AuthenticatedAccount $actor = null,
        ?Connection $connection = null,
    ): PersonalSourceSnapshot {
        return InjectedServices::make(PersonalSources::class, [$connection ?? $this->s->base->connection])->consume(
            $actor ?? $this->s->alice,
            static fn(PersonalSourceSnapshot $snapshot): PersonalSourceSnapshot => $snapshot,
        );
    }

    public function testPreciseRequiredSeriesSurvivesCompleteCacheAbsenceAndKeepsWholeReason(): void
    {
        $s = $this->s;
        $target = SelectionTarget::occurrence($s->event, $s->series, 'unit');
        $s->mark($s->alice, 'agenda', $target);
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $source = $this->capture(connection: $connection);
            self::assertCount(2, $source->selections);
            self::assertTrue($target->sameAs($source->selections[1]->target));
            self::assertNotNull($source->selections[1]->seriesKey);
            self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
            self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
            foreach (
                [
                    'FROM cache_occurrence',
                    'cache_evaluation_coverage',
                    'publication_text',
                    'password_hash',
                    'parameters',
                    'attributes',
                    'settings',
                    'created_by',
                    'notifications',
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

    public function testSameDateRunsAndRepeatedPathsKeepFullPersonalTargetTuples(): void
    {
        $s = $this->s;
        $one = $s->run($s->alice);
        $two = $s->run($s->alice);
        $path = PlacementPath::fromString((string) Identity::create());
        $nested = PlacementPath::fromString((string) Identity::create() . '/' . Identity::create());
        $targets = [
            SelectionTarget::personal($s->event, $s->series, 'unit', $one, $path),
            SelectionTarget::personal($s->event, $s->series, 'unit', $one, $nested),
            SelectionTarget::personal($s->event, $s->series, 'unit', $two, $path),
        ];
        foreach ($targets as $target) {
            $s->mark($s->alice, 'agenda', $target);
        }
        $found = array_map(static fn(PersonalSelectionSource $source): array => $source->target->tuple(),
            $this->capture()->selections);
        self::assertEqualsCanonicalizing(
            array_map(static fn(SelectionTarget $target): array => $target->tuple(), $targets),
            $found,
        );
        self::assertCount(3, array_unique(array_map(serialize(...), $found)));
    }

    public function testEndingOneOwnersParticipationDoesNotDeleteTheSharedRunOrOtherOwner(): void
    {
        $s = $this->s;
        $run = $s->run($s->alice);
        $s->participate($run, $s->base->owner);
        self::assertCount(1, $this->capture()->runs);
        $s->base->connection->update(
            'collection_subscription',
            ['state' => 'ended'],
            ['run_id' => $s->runKey($run), 'account_id' => $s->base->accounts->internal($s->alice)],
        );
        self::assertSame([], $this->capture()->runs);
        self::assertCount(1, $this->capture($s->base->owner)->runs);
        self::assertSame(1, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertSame(
            2,
            (int) $s->base->connection->fetchOne(
                'SELECT COUNT(*) FROM collection_subscription WHERE run_id IS NOT NULL',
            ),
        );
    }

    public function testBothNativeKeysetsCrossFiveHundredWithoutLosingEqualPublicationTargets(): void
    {
        $expected = $this->manyTargets();
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $snapshot = $this->capture(connection: $connection);
            usort(
                $expected,
                static fn(SelectionTarget $a, SelectionTarget $b): int => strcmp($a->digest(), $b->digest()),
            );
            self::assertSame(array_map(static fn(SelectionTarget $t): array => $t->tuple(), $expected),
                array_map(static fn(PersonalSelectionSource $s): array => $s->target->tuple(), $snapshot->selections));
            self::assertCount(505, $snapshot->runs);
            self::assertCount(505, array_unique(array_column($snapshot->runs, 'key')));
            self::assertCount(
                4,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM personal_selection s'),
                ),
            );
            self::assertCount(
                2,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM collection_subscription s'),
                ),
            );
            self::assertTrue(false === $connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    /** @return list<SelectionTarget> */
    private function manyTargets(): array
    {
        $s = $this->s;
        $targets = [];
        $path = PlacementPath::fromString((string) Identity::create());
        foreach (range(1, 505) as $_) {
            $run = $s->run($s->alice);
            $target = SelectionTarget::personal($s->event, $s->series, 'unit', $run, $path);
            $s->mark($s->alice, 'agenda', $target);
            $targets[] = $target;
        }

        return $targets;
    }

    public function testMachineCredentialCannotEnterPrivateOwnerCapture(): void
    {
        $clients = new ClientAuthorityScenario($this->s->base, ['publication.read_private']);
        $machine = $clients->credential(['publication.read_private']);
        $this->refusedBeforeSources($machine, 'selection.interactive_owner_required');
    }

    private function refusedBeforeSources(AuthenticatedAccount $actor, string $code): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $this->expectRefusal(fn() => $this->capture($actor, $connection), $code);
            foreach (['personal_selection', 'collection_subscription', 'collection_run'] as $forbidden) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $forbidden)),
                    ));
            }
        } finally {
            $connection->close();
        }
    }

    private function expectRefusal(Closure $work, string $code): void
    {
        try {
            $work();
            self::fail('An invalid, stale, locked or exhausted capture must not return a partial snapshot.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    #[DataProvider('unusableOwners')]
    public function testCurrentOwnerStateMustBeValidBeforeAnyPersonalTableRead(string $field, string $value): void
    {
        $s = $this->s;
        $s->base->connection->update(
            'account',
            [$field => $value],
            ['public_uuid' => $s->alice->id->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $this->refusedBeforeSources($s->alice, 'authentication.no_longer_valid');
    }

    public function testRevokedHumanFamilyCannotReadSourcesWhileAnotherFamilyCan(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->s->base->connection]);
        $first = $store->begin($this->s->alice);
        $second = $store->begin($this->s->alice);
        $store->logout($first->actor);
        $this->refusedBeforeSources($first->actor, 'authentication.no_longer_valid');
        self::assertSame([], $this->capture($second->actor)->selections);
    }

    public function testRevocationAfterAnEarlierSnapshotStillSuppressesTheWholeCapture(): void
    {
        $s = $this->s;
        $actor = $s->alice;
        $s->base->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($actor): string {
                $connection = SyntheticDatabase::connect();
                try {
                    $connection->executeStatement(
                        'UPDATE account SET security_version=security_version+1 WHERE public_uuid=?',
                        [$actor->id->bytes()],
                        [ParameterType::BINARY],
                    );

                    return 'revoked';
                } finally {
                    $connection->close();
                }
            },
            function (InstallationQueryGate $gate) use ($actor): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    $this->capture($actor, connection: $connection);

                    return 'delivered';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['revoked', 'authentication.no_longer_valid'], $results);
    }

    public function testSelectionRemovalCommittedAfterAnEarlierSnapshotIsCurrent(): void
    {
        $s = $this->s;
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $actor = $s->alice;
        $event = $s->event;
        $clock = $s->base->accounts->clock;
        $s->base->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($actor, $event, $clock): string {
                $connection = SyntheticDatabase::connect();
                try {
                    (new CoreServices($connection, $clock))->personalMarks()->set($actor, $event, 'like', false);

                    return 'removed';
                } finally {
                    $connection->close();
                }
            },
            function (InstallationQueryGate $gate) use ($actor): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    return (string) \count($this->capture($actor, connection: $connection)->selections);
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['removed', '0'], $results);
    }

    public function testParticipationEndingCommittedAfterAnEarlierSnapshotIsCurrent(): void
    {
        $s = $this->s;
        $s->run($s->alice);
        $account = $s->base->accounts->internal($s->alice);
        $actor = $s->alice;
        $s->base->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($account): string {
                $connection = SyntheticDatabase::connect();
                try {
                    $connection->executeStatement(
                        "UPDATE collection_subscription SET state='ended' WHERE account_id=?",
                        [$account],
                    );

                    return 'ended';
                } finally {
                    $connection->close();
                }
            },
            function (InstallationQueryGate $gate) use ($actor): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    return (string) \count($this->capture($actor, connection: $connection)->runs);
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['ended', '0'], $results);
    }

    public function testSelectedPersonalValuesCanFinishWhileSourceDeletesCommit(): void
    {
        $s = $this->s;
        $run = $s->run($s->alice);
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $other = SyntheticDatabase::connect();
        try {
            InjectedServices::make(PersonalSources::class, [$s->base->connection])->consume(
                $s->alice,
                function (PersonalSourceSnapshot $snapshot) use ($s, $run, $other): void {
                    self::assertSame($s->base->connection, $snapshot->connection);
                    self::assertFalse($snapshot->connection->isTransactionActive());
                    $other->beginTransaction();
                    foreach (
                        [
                            'SELECT target_key FROM personal_selection WHERE account_id=? FOR UPDATE NOWAIT' => $snapshot->owner->id,
                            'SELECT run_id FROM collection_subscription WHERE account_id=? FOR UPDATE NOWAIT' => $snapshot->owner->id,
                            'SELECT id FROM collection_run WHERE id=? FOR UPDATE NOWAIT' => $s->runKey($run),
                        ] as $sql => $key
                    ) {
                        self::assertNotFalse($other->fetchOne($sql, [$key]));
                    }
                    $other->executeStatement('DELETE FROM personal_selection WHERE account_id=?', [$snapshot->owner->id],
                    );
                    $other->executeStatement(
                        'DELETE FROM collection_subscription WHERE account_id=?',
                        [$snapshot->owner->id],
                    );
                    $other->executeStatement('DELETE FROM collection_run WHERE id=?', [$s->runKey($run)]);
                    $other->commit();
                    self::assertCount(1, $snapshot->selections);
                    self::assertCount(1, $snapshot->runs);
                    self::assertSame((string) $run, (string) $snapshot->runs[0]->id);
                    self::assertSame(
                        0,
                        (int) $snapshot->connection->fetchOne(
                            'SELECT COUNT(*) FROM collection_run WHERE id=?',
                            [$s->runKey($run)],
                        ),
                    );
                },
            );
            $next = $this->capture();
            self::assertSame([], $next->selections);
            self::assertSame([], $next->runs);
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }

    #[DataProvider('lockedSources')]
    public function testUncommittedSourceEditsDoNotBlockTheSnapshotAndNextCaptureSeesCommit(string $table): void
    {
        $s = $this->s;
        $s->run($s->alice);
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $other = SyntheticDatabase::connect();
        $other->beginTransaction();
        try {
            $other->fetchOne('SELECT 1 FROM ' . $table . ' FOR UPDATE');
            $other->executeStatement(
                'collection_run' === $table
                    ? "UPDATE collection_run SET anchor_date='2026-04-02'"
                    : 'DELETE FROM ' . $table,
            );
            $released = false;
            InjectedServices::make(PersonalSources::class, [$s->base->connection])->consume(
                $s->alice,
                static function (PersonalSourceSnapshot $snapshot) use (&$released): void {
                    $released = true;
                    self::assertCount(1, $snapshot->selections);
                    self::assertCount(1, $snapshot->runs);
                    self::assertSame('2026-03-28', (string) $snapshot->runs[0]->anchor);
                },
            );
            self::assertTrue($released);
            self::assertFalse($s->base->connection->isTransactionActive());
            $other->commit();
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
        $snapshot = $this->capture();
        self::assertCount('personal_selection' === $table ? 0 : 1, $snapshot->selections);
        self::assertCount('collection_subscription' === $table ? 0 : 1, $snapshot->runs);
        if ('collection_run' === $table) {
            self::assertSame('2026-04-02', (string) $snapshot->runs[0]->anchor);
        }
    }

    public function testLaterCorruptTargetCannotReleaseEarlierValidReasons(): void
    {
        $s = $this->s;
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->event));
        $s->base->connection->executeStatement(
            "UPDATE personal_selection SET target_key=? WHERE kind='ignore'",
            [random_bytes(32)],
            [ParameterType::BINARY],
        );
        $this->expectRefusal(fn() => $this->capture(), 'selection.target_identity_conflict');
    }

    public function testContentCannotBeStoredAsACollectionSubscription(): void
    {
        $s = $this->s;
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->event));
    }

    public function testInvalidLateRunMetadataCannotReleaseEarlierFiveHundredRuns(): void
    {
        foreach (range(1, 500) as $_) {
            $this->s->run($this->s->alice);
        }
        $this->s->run($this->s->alice, zone: '+02:00');
        $this->expectRefusal(fn() => $this->capture(), 'time.invalid_timezone');
    }

    protected function setUp(): void
    {
        $this->s = new PersonalSourceScenario();
    }

    protected function tearDown(): void
    {
        $this->s->base->connection->close();
    }
}
