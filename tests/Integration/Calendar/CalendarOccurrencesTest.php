<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\SeriesOccurrences;
use Calendify\Core\Module\Calendar\Source\CalendarDiscovery;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Bulk canonical temporal primitive correctness, independent of presentation and paging. */
final class CalendarOccurrencesTest extends TestCase
{
    private PublicationScenario $scenario;
    private Identity $calendar;
    private Identity $event;
    private Identity $series;
    private ControlledTimeProvider $provider;
    private RuleRegistry $registry;

    /** @return iterable<string, array{string}> */
    public static function cacheFaults(): iterable
    {
        foreach (['missing row', 'count', 'fingerprint', 'identity'] as $fault) {
            yield $fault => [$fault];
        }
    }

    public function testColdWarmAndCacheLossKeepTheSingleUnitIdentityAndAuthoredTruth(): void
    {
        $cold = $this->read();
        self::assertCount(1, $cold);
        self::assertSame('2026-11-01', $cold[0]->time->startDate);
        self::assertSame([], $this->coverage());
        $this->prepare();
        $generation = $this->coverage();
        $single = InjectedServices::make(
            SeriesOccurrences::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->registry],
        )
            ->read(null, $this->event, $this->series, $this->window());
        self::assertTrue($single[0]->target->sameAs($cold[0]->target));
        self::assertSame($cold[0]->time->columns(), $single[0]->time->columns());
        self::assertTrue($cold[0]->target->sameAs($this->read()[0]->target));
        self::assertSame($generation, $this->coverage());
        self::assertSame(2, $this->provider->evaluations);
        $this->scenario->connection->executeStatement('DELETE FROM cache_occurrence');
        $this->scenario->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        self::assertTrue($cold[0]->target->sameAs($this->read()[0]->target));
        self::assertSame(3, $this->provider->evaluations);
        self::assertSame([], $this->coverage());
        self::assertSame('1', (string) $this->scenario->connection->fetchOne('SELECT version FROM time_rule'));
    }

    /** @return list<TemporalOccurrence>
     * @phpstan-impure
     */
    private function read(?ReadWindow $window = null, ?AuthenticatedAccount $actor = null): array
    {
        $s = $this->scenario;

        return InjectedServices::make(CalendarOccurrences::class, [$s->connection, $s->accounts->clock, $this->registry],
        )
            ->read($actor, $this->calendar, $window ?? $this->window());
    }

    private function window(string $from = '2026-11-01', int $days = 7): ReadWindow
    {
        $first = CivilDate::fromString($from);
        $until = $first->plusDays($days);

        return new ReadWindow(
            $first,
            $until,
            new DateTimeImmutable($from . 'T00:00:00Z'),
            new DateTimeImmutable((string) $until . 'T00:00:00Z'),
        );
    }

    /** @return list<array<string, mixed>>
     * @phpstan-impure
     */
    private function coverage(): array
    {
        return $this->scenario->connection->fetchAllAssociative(
            'SELECT * FROM cache_evaluation_coverage ORDER BY unit_id',
        );
    }

    /** Explicit test preparation captures/evaluates/rechecks whole units independently of reads. */
    private function prepare(
        ?ReadWindow $window = null,
        ?AuthenticatedAccount $actor = null,
        ?Connection $connection = null,
    ): void {
        $connection ??= $this->scenario->connection;
        $window ??= $this->window();
        $evaluator = new SeriesEvaluator($this->registry);
        $bulk = InjectedServices::make(
            BulkSeriesDefinitions::class,
            [$connection, InjectedServices::make(SeriesDefinitions::class, [$connection, $evaluator])],
        );
        $cache = InjectedServices::make(OccurrenceCache::class, [$connection, $this->scenario->accounts->clock]);
        $captured = InjectedServices::make(Transactions::class, [$connection])->read(
            function () use ($connection, $actor, $window, $bulk, $cache): array {
                $missed = [];
                $timeVersion = InjectedServices::make(InstallationGuard::class, [$connection])->checkTemporal();
                foreach (
                    (InjectedServices::make(CalendarDiscovery::class, [$connection]))->batches(
                        $actor,
                        $this->calendar,
                    ) as $owners
                ) {
                    foreach ($bulk->batches($owners, $timeVersion, $window) as $snapshots) {
                        $loaded = $cache->loadBatch($snapshots);
                        foreach ($snapshots as $snapshot) {
                            if (null === $loaded['r' . $snapshot->seriesKey]) {
                                $missed['r' . $snapshot->seriesKey] = $snapshot;
                            }
                        }
                    }
                }

                return array_values($missed);
            },
        );
        $slots = [];
        foreach ($captured as $snapshot) {
            $slots['r' . $snapshot->seriesKey] = $evaluator->evaluate($snapshot->rule, $snapshot->exceptions, $window);
        }
        if ([] === $captured) {
            return;
        }
        InjectedServices::make(Transactions::class, [$connection])->run(
            function () use ($bulk, $cache, $actor, $window, $captured, $slots): void {
                foreach (array_chunk($captured, 500) as $snapshots) {
                    $current = $bulk->current($actor, $snapshots, $window);
                    $batch = [];
                    foreach ($snapshots as $snapshot) {
                        $key = 'r' . $snapshot->seriesKey;
                        $batch[] = [$snapshot, $current[$key], $slots[$key]];
                    }
                    $cache->replaceBatch($batch);
                }
            },
        );
    }

    public function testMultiplePlacementsAndNestedReasonsEvaluateOneLogicalUnit(): void
    {
        $s = $this->scenario;
        $this->place($this->event);
        $branch = $s->calendar('branch')->id;
        $outer = Identity::create();
        $s->connection->insert(
            'collection_item',
            [
                'public_uuid' => $outer->bytes(),
                'collection_id' => $s->internal($this->calendar),
                'child_id' => $s->internal($branch),
                'position' => 2,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $s->connection->insert(
            'collection_item',
            [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $s->internal($branch),
                'child_id' => $s->internal($this->event),
                'position' => 0,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        self::assertCount(1, $this->read());
        self::assertSame(1, $this->provider->evaluations);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
    }

    public function testSharedSnapshotNormalizationExactlyMatchesSingleCaptureIncludingOverrideOrder(): void
    {
        $this->exception('z-last', 'include', '2026-11-03', '2026-11-04');
        $this->exception('a-first', 'include', '2026-11-02', '2026-11-03');
        $s = $this->scenario;
        InjectedServices::make(Transactions::class, [$s->connection])->run(function () use ($s): void {
            $normal = InjectedServices::make(
                SeriesDefinitions::class,
                [$s->connection, new SeriesEvaluator($this->registry)],
            );
            $single = $normal->capture(null, $this->event, $this->series, $this->window());
            $bulk = InjectedServices::make(BulkSeriesDefinitions::class, [$s->connection, $normal]);
            $snapshots = [];
            foreach (
                (InjectedServices::make(CalendarDiscovery::class, [$s->connection]))->batches(
                    null,
                    $this->calendar,
                ) as $owners
            ) {
                foreach (
                    $bulk->batches(
                        $owners,
                        InjectedServices::make(InstallationGuard::class, [$s->connection])->checkTemporal(),
                        $this->window(),
                    ) as $batch
                ) {
                    array_push($snapshots, ...$batch);
                }
            }
            self::assertCount(1, $snapshots);
            self::assertTrue($single->sameInputs($snapshots[0]));
            self::assertSame($single->fingerprint, $snapshots[0]->fingerprint);
            self::assertSame(['a-first', 'z-last'],
                array_map(static fn($exception): string => $exception->originalKey, $snapshots[0]->exceptions));
        });
    }

    private function exception(string $key, string $action, ?string $from = null, ?string $until = null): void
    {
        $s = $this->scenario;
        $rule = $s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE public_uuid=?',
            [$this->series->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => $key,
            'action' => $action,
            'replacement_shape' => null === $from ? null : 'date',
            'start_date' => $from,
            'end_date' => $until,
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    public function testCompleteEmptyAndMovedInExceptionsAreNotInferredFromOldBounds(): void
    {
        $old = $this->read()[0]->target;
        $this->exception('unit', 'move', '2027-02-01', '2027-02-02');
        $this->prepare();
        self::assertSame([], $this->read());
        self::assertSame('0', (string) $this->coverage()[0]['expected_row_count']);
        $evaluations = $this->provider->evaluations;
        self::assertSame([], $this->read());
        self::assertSame($evaluations, $this->provider->evaluations);
        $moved = $this->read($this->window('2027-02-01', 1));
        self::assertCount(1, $moved);
        self::assertTrue($old->sameAs($moved[0]->target));
        self::assertSame('2027-02-01', $moved[0]->time->startDate);
    }

    #[DataProvider('cacheFaults')]
    public function testMissingOrInconsistentActiveGenerationForcesReplacement(string $fault): void
    {
        $s = $this->scenario;
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        match ($fault) {
            'missing row' => $s->connection->executeStatement('DELETE FROM cache_occurrence'),
            'count' => $s->connection->executeStatement('UPDATE cache_evaluation_coverage SET expected_row_count=2'),
            'fingerprint' => $s->connection->executeStatement(
                'UPDATE cache_occurrence SET fingerprint=?',
                [str_repeat('x', 32)],
                [ParameterType::BINARY],
            ),
            'identity' => $s->connection->executeStatement("UPDATE cache_occurrence SET original_key='corrupt-key'"),
            default => throw new LogicException('test.invalid_fault'),
        };
        $damaged = $this->coverage();
        $result = $this->read();
        self::assertCount(1, $result);
        self::assertSame('unit', $result[0]->target->originalKey);
        self::assertSame($damaged, $this->coverage());
        $this->prepare();
        self::assertNotSame($before[0]['generation_token'], $this->coverage()[0]['generation_token']);
        self::assertSame(3, $this->provider->evaluations);
    }

    public function testTextOnlyMutationKeepsTemporalGeneration(): void
    {
        $s = $this->scenario;
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
            $s->owner,
            $this->event,
            '1',
            EntryPatch::in('en')->withTitle('Invented new title'),
        );
        self::assertCount(1, $this->read());
        self::assertSame($before, $this->coverage());
        self::assertSame(1, $this->provider->evaluations);
    }

    public function testColdProviderEvaluationUsesAutocommitWithoutPublishing(): void
    {
        $s = $this->scenario;
        $seen = 0;
        $this->provider->beforeEvaluation = function () use ($s, &$seen): void {
            self::assertFalse($s->connection->isTransactionActive());
            ++$seen;
        };
        $output = $this->read();
        self::assertCount(1, $output);
        self::assertSame(1, $seen);
        self::assertSame([], $this->coverage());
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
    }

    public function testLateProviderFailurePreservesBothOlderGenerations(): void
    {
        $this->place($this->scenario->event('second')->id);
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $this->provider = new ControlledTimeProvider(version: '2');
        $this->registry = new RuleRegistry([$this->provider]);
        $this->provider->beforeEvaluation = function (): void {
            if (2 === $this->provider->evaluations) {
                $this->provider->mode = 'throw-after-first';
            }
        };
        $this->refused(fn() => $this->read(), 'invented.partial_failure');
        self::assertSame($before, $this->coverage());
        self::assertSame(2, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
    }

    private function refused(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected explicit incomplete/unavailable output.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testLateCoverageInsertFailureRollsBackAllUnitsInTheBatch(): void
    {
        $s = $this->scenario;
        $this->place($s->event('second')->id);
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $rows = $s->connection->fetchAllAssociative('SELECT * FROM cache_occurrence ORDER BY unit_id');
        $s->connection->executeStatement('UPDATE time_rule SET version=version+1');
        $second = (string) $before[1]['unit_id'];
        $s->connection->executeStatement(
            'CREATE TRIGGER invented_bulk_coverage_failure BEFORE INSERT ON cache_evaluation_coverage FOR EACH ROW BEGIN IF NEW.unit_id='
            . $second . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented bulk failure'; END IF; END",
        );
        try {
            self::assertCount(2, $this->read());
            self::assertSame($before, $this->coverage());
            $this->prepare();
            self::fail('Explicit preparation must fail at the second unit coverage.');
        } catch (DriverException) {
            self::assertSame($before, $this->coverage());
            self::assertSame(
                $rows,
                $s->connection->fetchAllAssociative('SELECT * FROM cache_occurrence ORDER BY unit_id'),
            );
        }
    }

    public function testHoldCommitsDuringTheSnapshotAndPrunesTheNextRead(): void
    {
        $s = $this->scenario;
        $other = $s->event('second');
        $this->place($other->id);
        $this->provider->beforeEvaluation = function () use ($s): void {
            $this->provider->beforeEvaluation = null;
            $this->concurrentWrite(
                fn(Connection $other) => InjectedServices::make(Moderation::class, [$other, $s->accounts->clock])->hold(
                    $s->admin,
                    $this->event,
                    '1',
                    'Invented during evaluation',
                ),
            );
        };
        self::assertCount(2, $this->read());
        $output = $this->read();
        self::assertCount(1, $output);
        self::assertSame((string) $other->id, (string) $output[0]->target->publication);
        self::assertSame([], $this->coverage());
    }

    /** @param Closure(Connection):mixed $write */
    private function concurrentWrite(Closure $write): void
    {
        self::assertFalse($this->scenario->connection->isTransactionActive());
        $other = SyntheticDatabase::connect();
        try {
            $write($other);
        } finally {
            $other->close();
        }
    }

    public function testPrivateAndHeldWarmUnitsAreFilteredBeforeTimePreparation(): void
    {
        $s = $this->scenario;
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $s->connection->update('publication', ['visibility' => 'private'], ['id' => $s->internal($this->event)]);
        self::assertSame([], $this->read());
        self::assertCount(1, $this->read(actor: $s->owner));
        $s->connection->update('publication', ['moderation_state' => 'held'], ['id' => $s->internal($this->event)]);
        self::assertSame([], $this->read(actor: $s->owner));
        self::assertSame($before, $this->coverage());
    }

    public function testTimeDataMismatchRefusesEvenAnEmptyCalendar(): void
    {
        $s = $this->scenario;
        $s->connection->executeStatement('DELETE FROM collection_item');
        $s->connection->executeStatement("UPDATE core_installation SET time_data_version='invented-old-time-data'");
        $this->refused(fn() => $this->read(), 'time.data_upgrade_required');
        self::assertSame(0, $this->provider->evaluations);
    }

    public function testInstalledProviderIsRequiredEvenWithWarmCoverage(): void
    {
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $this->registry = new RuleRegistry([]);
        $this->refused(fn() => $this->read(), 'time.provider_unavailable');
        self::assertSame($before, $this->coverage());
    }

    public function testConfiguredInitialWindowIsValidatedBeforeAnySql(): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        $log->statements = [];
        try {
            $operation = InjectedServices::make(
                CalendarOccurrences::class,
                [$connection, $this->scenario->accounts->clock, $this->registry, 'readLimits' => new ReadLimits(31)],
            );
            foreach ([90, 730] as $days) {
                $this->refused(fn() => $operation->read(null, $this->calendar, $this->window(days: $days)),
                    'time.invalid_window');
            }
            self::assertSame([], $log->statements);
        } finally {
            $connection->close();
        }
    }

    public function testRulesAndOverridesCrossBatchBoundariesWithoutPerUnitQueries(): void
    {
        $s = $this->scenario;
        $row = $s->connection->fetchAssociative(
            'SELECT * FROM time_rule WHERE public_uuid=?',
            [$this->series->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        unset($row['id'], $row['read_guard'], $row['read_supported'], $row['read_bytes'], $row['identity_digest'], $row['relative_result_shape'], $row['relative_start_time'], $row['relative_duration_days'], $row['parameter_bytes'], $row['relative_context_free']);
        foreach (range(1, 505) as $index) {
            $s->connection->insert(
                'time_rule',
                array_replace($row, ['public_uuid' => Identity::create()->bytes()]),
                ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
            );
        }
        foreach (range(0, 500) as $index) {
            $this->exception(sprintf('extra%04d', $index), 'include', '2026-11-01', '2026-11-02');
        }
        $operation = InjectedServices::make(
            CalendarOccurrences::class,
            [$s->connection, $s->accounts->clock, $this->registry],
        );
        self::assertCount(1007, $operation->read(null, $this->calendar, $this->window()));
        self::assertSame(506, $this->provider->evaluations);
        $this->prepare();
        $evaluations = $this->provider->evaluations;
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $warm = InjectedServices::make(
                CalendarOccurrences::class,
                [$connection, $s->accounts->clock, $this->registry],
            );
            $log->statements = [];
            self::assertCount(1007, $warm->read(null, $this->calendar, $this->window()));
            self::assertSame($evaluations, $this->provider->evaluations);
            foreach (
                [
                    'FROM time_rule tr WHERE content_id IN (' => 2,
                    'FROM occurrence_override WHERE rule_id IN (' => 3,
                    'SELECT e.*' => 2,
                    'SELECT o.* FROM cache_occurrence o JOIN' => 2,
                ] as $shape => $count
            ) {
                self::assertCount(
                    $count,
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_contains(
                            str_replace(' FORCE INDEX (ix_rule_content)', '', $sql),
                            $shape,
                        ),
                    ),
                );
            }
        } finally {
            $connection->close();
        }
    }

    public function testDelayedNarrowBatchCannotReplaceNewerBroadGenerationsAcrossConnections(): void
    {
        $s = $this->scenario;
        $this->place($s->event('second')->id);
        $normal = InjectedServices::make(
            SeriesDefinitions::class,
            [$s->connection, new SeriesEvaluator($this->registry)],
        );
        $bulk = InjectedServices::make(BulkSeriesDefinitions::class, [$s->connection, $normal]);
        $window = $this->window(days: 1);
        $captured = InjectedServices::make(Transactions::class, [$s->connection])->run(
            function () use ($bulk, $window, $s): array {
                $snapshots = [];
                foreach (
                    (InjectedServices::make(CalendarDiscovery::class, [$s->connection]))->batches(
                        null,
                        $this->calendar,
                    ) as $owners
                ) {
                    foreach (
                        $bulk->batches(
                            $owners,
                            InjectedServices::make(InstallationGuard::class, [$s->connection])->checkTemporal(),
                            $window,
                        ) as $batch
                    ) {
                        array_push($snapshots, ...$batch);
                    }
                }

                return $snapshots;
            },
        );
        $evaluated = [];
        foreach ($captured as $snapshot) {
            $evaluated['r' . $snapshot->seriesKey] = (new SeriesEvaluator($this->registry))->evaluate(
                $snapshot->rule,
                $snapshot->exceptions,
                $window,
            );
        }
        $other = SyntheticDatabase::connect();
        try {
            $this->prepare(connection: $other);
            self::assertCount(
                2,
                InjectedServices::make(CalendarOccurrences::class, [$other, $s->accounts->clock, $this->registry])
                    ->read(null, $this->calendar, $this->window()),
            );
            $before = $this->coverage();
            $this->refused(
                fn() => InjectedServices::make(Transactions::class, [$s->connection])->run(
                    function () use ($bulk, $captured, $window, $evaluated, $s): void {
                        $current = $bulk->current(null, $captured, $window);
                        $batch = [];
                        foreach ($captured as $snapshot) {
                            $key = 'r' . $snapshot->seriesKey;
                            $batch[] = [$snapshot, $current[$key], $evaluated[$key]];
                        }
                        InjectedServices::make(OccurrenceCache::class, [$s->connection, $s->accounts->clock])
                            ->replaceBatch($batch);
                    },
                ),
                'evaluation.generation_changed',
            );
            self::assertSame($before, $this->coverage());
            self::assertSame('2026-11-08', $before[0]['date_until']);
            self::assertSame(2, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
        } finally {
            $other->close();
        }
    }

    public function testMembershipRemovalCommitsDuringTheSnapshotAndRemovesTheNextReason(): void
    {
        $s = $this->scenario;
        $placement = Identity::fromBytes((string) $s->connection->fetchOne('SELECT public_uuid FROM collection_item'));
        $this->provider->beforeEvaluation = function () use ($s, $placement): void {
            $this->provider->beforeEvaluation = null;
            $this->concurrentWrite(
                fn(Connection $other) => InjectedServices::make(
                    Memberships::class,
                    [$other, $s->accounts->clock, $s->types],
                )->remove($s->owner, $this->calendar, $placement, '1'),
            );
        };
        self::assertCount(1, $this->read());
        self::assertSame([], $this->read());
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertSame([], $this->coverage());
    }

    public function testMixedCivilUnknownAndUtcLongOverlapsRetainTheirTypedBounds(): void
    {
        $s = $this->scenario;
        $definitions = [
            'long-date' => FixedTimeDefinition::fromCivilInput('2026-10-30', endDate: '2026-11-01', wholeDay: true),
            'unknown-point' => FixedTimeDefinition::date('2026-11-01', null, true),
            'utc-overlap' => FixedTimeDefinition::zoned(
                '2026-10-31T23:15:00.123456',
                '2026-11-01T01:15:00.654321',
                'UTC',
            ),
        ];
        $expected = [];
        foreach ($definitions as $slug => $definition) {
            $event = $s->event($slug)->id;
            $this->place($event);
            InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
                $s->owner,
                $event,
                '1',
                EntryPatch::in('en')->withFixedTime($definition, series: $this->series($event)),
            );
            $expected[$slug] = (string) $event;
        }
        $found = [];
        foreach ($this->read() as $item) {
            $found[(string) $item->target->publication] = $item->time;
        }
        self::assertCount(4, $found);
        self::assertSame('2026-10-30', $found[$expected['long-date']]->startDate);
        self::assertSame('2026-11-02', $found[$expected['long-date']]->endDate);
        self::assertSame('unknown', $found[$expected['unknown-point']]->shape);
        self::assertNull($found[$expected['unknown-point']]->endDate);
        self::assertSame('2026-10-31 23:15:00.123456', $found[$expected['utc-overlap']]->startUtc);
        self::assertSame('2026-11-01 01:15:00.654321', $found[$expected['utc-overlap']]->endUtc);
    }

    protected function setUp(): void
    {
        $s = $this->scenario = new PublicationScenario();
        $this->calendar = $s->calendar()->id;
        $this->event = $s->event()->id;
        $this->series = $this->series($this->event);
        $this->place($this->event);
        $this->provider = new ControlledTimeProvider();
        $this->registry = new RuleRegistry([$this->provider]);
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

    /** Synthetic structural placements; writer validation has its separate actual operation cases. */
    private function place(Identity $event): void
    {
        $s = $this->scenario;
        $s->connection->insert('collection_item', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $s->internal($this->calendar),
            'child_id' => $s->internal($event),
            'position' => 0,
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
