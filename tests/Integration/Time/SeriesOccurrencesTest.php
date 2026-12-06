<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Time;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Read\SeriesOccurrences;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SeriesOccurrencesTest extends TestCase
{
    private PublicationScenario $scenario;
    private PublicationRevision $event;
    private Identity $series;
    private ControlledTimeProvider $provider;
    private RuleRegistry $registry;

    /** @return iterable<string, array{string, string}> */
    public static function badProviders(): iterable
    {
        yield 'incomplete' => ['incomplete', 'evaluation.incomplete_provider'];
        yield 'late generator failure' => ['throw-after-first', 'invented.partial_failure'];
        yield 'duplicate identity' => ['duplicate', 'evaluation.duplicate_original_key'];
    }

    public function testOversizedStoredDefinitionIsRejectedBeforePayloadBuffering(): void
    {
        $this->scenario->connection->executeStatement(
            'UPDATE time_rule SET parameters=?',
            ['{"schema":"urn:calendify:payload:time-fixed:1","data":{"large":"' . str_repeat('a', 100000) . '"}}'],
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $source = InjectedServices::make(
                SeriesOccurrences::class,
                [$connection, $this->scenario->accounts->clock, $this->registry],
            );
            try {
                $source->read(null, $this->event->id, $this->series, $this->window());
                self::fail('Oversized authoritative input cannot become an empty result.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('time.parameters_too_large', $failure->getMessage());
                self::assertNotEmpty(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_contains($sql, 'OCTET_LENGTH(parameters) parameter_bytes'),
                    ),
                );
                self::assertSame([],
                    array_values(
                        array_filter(
                            $recording->statements,
                            static fn(string $sql): bool => str_starts_with(
                                $sql,
                                'SELECT id,public_uuid,content_id,provider_key,version,shape',
                            ),
                        ),
                    ));
            }
        } finally {
            $connection->close();
        }
    }

    /** @return list<TemporalOccurrence> */
    private function read(?ReadWindow $window = null, ?AuthenticatedAccount $actor = null): array
    {
        return $this->operation()->read($actor, $this->event->id, $this->series, $window ?? $this->window());
    }

    private function operation(): SeriesOccurrences
    {
        return InjectedServices::make(
            SeriesOccurrences::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->registry],
        );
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

    public function testColdWarmAndCacheLossKeepTheSameExactSelectionAndAuthoritativeSeries(): void
    {
        $cold = $this->read();
        self::assertCount(1, $cold);
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'),
        );
        $this->prepare();
        $generation = $this->coverage()['generation_token'];
        $evaluations = $this->provider->evaluations;
        self::assertSame('2026-11-01', $cold[0]->time->startDate);
        self::assertSame('unit', $cold[0]->target->originalKey);
        $s = $this->scenario;
        $s->connection->insert('personal_selection', [
            'account_id' => $s->accounts->internal($s->owner),
            'kind' => 'agenda',
            'publication_id' => $s->internal($this->event->id),
            'series_id' => $this->ruleKey(),
            'original_key' => 'unit',
            'target_key' => $cold[0]->target->digest(),
            'created_at' => '2026-10-27 00:00:00',
        ], ['target_key' => ParameterType::BINARY]);
        self::assertTrue($cold[0]->target->sameAs($this->read()[0]->target));
        self::assertSame($evaluations, $this->provider->evaluations);
        self::assertSame($generation, $this->coverage()['generation_token']);
        $s->connection->executeStatement('DELETE FROM cache_occurrence');
        $s->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        self::assertTrue($cold[0]->target->sameAs($this->read()[0]->target));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        $this->prepare();
        self::assertNotSame($generation, $this->coverage()['generation_token']);
        self::assertSame(
            1,
            (int) $s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection WHERE series_id IS NOT NULL'),
        );
        self::assertSame('1', (string) $s->connection->fetchOne('SELECT version FROM time_rule'));
    }

    /** Explicit test preparation exercises cache capture/evaluation/recheck separately from reads. */
    private function prepare(
        ?ReadWindow $window = null,
        ?AuthenticatedAccount $actor = null,
        ?Connection $connection = null,
    ): void {
        $connection ??= $this->scenario->connection;
        $window ??= $this->window();
        $evaluator = new SeriesEvaluator($this->registry);
        $definitions = InjectedServices::make(SeriesDefinitions::class, [$connection, $evaluator]);
        $cache = InjectedServices::make(OccurrenceCache::class, [$connection, $this->scenario->accounts->clock]);
        $captured = InjectedServices::make(Transactions::class, [$connection])->read(
            function () use ($definitions, $cache, $actor, $window): ?SeriesSnapshot {
                $snapshot = $definitions->capture($actor, $this->event->id, $this->series, $window);

                return null === $cache->load($snapshot) ? $snapshot : null;
            },
        );
        if (null === $captured) {
            return;
        }
        $slots = $evaluator->evaluate($captured->rule, $captured->exceptions, $window);
        InjectedServices::make(Transactions::class, [$connection])->run(
            function () use ($definitions, $cache, $actor, $window, $captured, $slots): void {
                $current = $definitions->capture($actor, $this->event->id, $this->series, $window, true);
                $cache->replace($captured, $current, $slots);
            },
        );
    }

    /** @return array<string, mixed> */
    private function coverage(): array
    {
        $row = $this->scenario->connection->fetchAssociative(
            'SELECT * FROM cache_evaluation_coverage WHERE unit_id=?',
            [$this->ruleKey()],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function ruleKey(): string
    {
        return (string) $this->scenario->connection->fetchOne(
            'SELECT id FROM time_rule WHERE public_uuid=?',
            [$this->series->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testCompleteEmptyIsDifferentFromMissingCoverageAndDoesNotReevaluateWarm(): void
    {
        $this->prepare($this->window('2026-12-01', 1));
        self::assertSame([], $this->read($this->window('2026-12-01', 1)));
        self::assertSame('0', (string) $this->coverage()['expected_row_count']);
        self::assertSame([], $this->read($this->window('2026-12-01', 1)));
        self::assertSame(1, $this->provider->evaluations);
    }

    public function testMissingOneOfTwoRowsWithUnchangedFingerprintForcesACompleteReplacement(): void
    {
        $this->exception('extra', 'include', '2026-11-02', '2026-11-03');
        self::assertCount(2, $this->read());
        $this->prepare();
        $before = $this->coverage();
        $this->scenario->connection->executeStatement("DELETE FROM cache_occurrence WHERE original_key='extra'");
        self::assertCount(2, $this->read());
        self::assertSame($before, $this->coverage());
        $this->prepare();
        self::assertSame($before['fingerprint'], $this->coverage()['fingerprint']);
        self::assertNotSame($before['generation_token'], $this->coverage()['generation_token']);
    }

    private function exception(
        string $key,
        string $action,
        ?string $from = null,
        ?string $until = null,
        string $patch = '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
    ): void {
        $this->scenario->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $this->ruleKey(),
            'original_key' => $key,
            'action' => $action,
            'replacement_shape' => null === $from ? null : 'date',
            'start_date' => $from,
            'end_date' => $until,
            'patch' => $patch,
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    public function testTitleAndTextOnlyOverrideChangesReuseTemporalOutput(): void
    {
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $s = $this->scenario;
        InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
            $s->owner,
            $this->event->id,
            '1',
            EntryPatch::in('en')->withTitle('Invented corrected title'),
        );
        $this->exception(
            'unit',
            'replace',
            patch: '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":{"de":{"title":"Erfundener Titel"}}}}',
        );
        $this->read();
        self::assertSame($before['fingerprint'], $this->coverage()['fingerprint']);
        self::assertSame($before['generation_token'], $this->coverage()['generation_token']);
        self::assertSame(1, $this->provider->evaluations);
    }

    public function testMovedInExceptionUsesTheOriginalKeyWhileOldWindowBecomesEmpty(): void
    {
        $original = $this->read()[0]->target;
        $this->exception('unit', 'move', '2027-02-01', '2027-02-02');
        self::assertSame([], $this->read());
        $moved = $this->read($this->window('2027-02-01', 1));
        self::assertCount(1, $moved);
        self::assertTrue($original->sameAs($moved[0]->target));
        self::assertSame('2027-02-01', $moved[0]->time->startDate);
        self::assertSame([], $this->read());
    }

    public function testUnknownExceptionOriginalIsRefusedInsteadOfInventingAPerformance(): void
    {
        $this->exception('not-an-original', 'move', '2026-11-03', '2026-11-04');
        $this->denied(fn() => $this->read(), 'evaluation.exception_original_missing');
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'),
        );
    }

    private function denied(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected bounded Core refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testExclusionProducesAnExplicitCompleteEmptyGeneration(): void
    {
        $this->exception('unit', 'exclude');
        $this->prepare();
        self::assertSame([], $this->read());
        self::assertSame('0', (string) $this->coverage()['expected_row_count']);
    }

    public function testPrivateAndHeldOutputStillRequiresCurrentReadAuthorityWhenWarm(): void
    {
        $s = $this->scenario;
        $s->connection->executeStatement(
            "UPDATE publication SET visibility='private' WHERE id=?",
            [$s->internal($this->event->id)],
        );
        $this->prepare(actor: $s->owner);
        self::assertCount(1, $this->read(actor: $s->owner));
        $before = $this->coverage();
        $blind = $s->editor('BlindTemporal', ['event.manage']);
        $this->denied(fn() => $this->read(actor: $blind), 'resource.not_found');
        $this->denied(fn() => $this->read(), 'resource.not_found');
        InjectedServices::make(Moderation::class, [$s->connection, $s->accounts->clock])->hold(
            $s->admin,
            $this->event->id,
            '1',
            'Invented temporal hold',
        );
        $this->denied(fn() => $this->read(actor: $s->owner), 'resource.not_found');
        self::assertSame($before, $this->coverage());
    }

    public function testTimeDataMismatchRejectsWarmTemporalReadButKeepsBaselineDefinitionInspection(): void
    {
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $s = $this->scenario;
        $s->connection->executeStatement(
            "UPDATE core_installation SET time_data_version='invented-old-tzdata' WHERE id=1",
        );
        $this->denied(fn() => $this->read(), 'time.data_upgrade_required');
        self::assertNotNull($s->publications->get(null, $this->event->id));
        self::assertSame($before, $this->coverage());
    }

    #[DataProvider('badProviders')]
    public function testPartialIncompleteAndDuplicateProviderOutputCannotReplaceAnOlderGeneration(
        string $mode,
        string $code,
    ): void {
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $rows = $this->scenario->connection->fetchAllAssociative('SELECT * FROM cache_occurrence');
        $this->provider = new ControlledTimeProvider($mode, '2');
        $this->registry = new RuleRegistry([$this->provider]);
        $this->denied(fn() => $this->read(), $code);
        $this->denied(fn() => $this->prepare(), $code);
        self::assertSame($before, $this->coverage());
        self::assertSame($rows, $this->scenario->connection->fetchAllAssociative('SELECT * FROM cache_occurrence'));
    }

    public function testLateCoverageInsertFailureRestoresTheEntireOldGeneration(): void
    {
        $this->prepare();
        $this->read();
        $before = $this->coverage();
        $s = $this->scenario;
        $rows = $s->connection->fetchAllAssociative('SELECT * FROM cache_occurrence');
        $this->exception('extra', 'include', '2026-11-02', '2026-11-03');
        $s->connection->executeStatement(
            "CREATE TRIGGER invented_reader_coverage_failure BEFORE INSERT ON cache_evaluation_coverage FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented coverage failure'",
        );
        try {
            self::assertCount(2, $this->read());
            self::assertSame($before, $this->coverage());
            $this->prepare();
            self::fail('Late explicit cache preparation must fail.');
        } catch (DriverException) {
            self::assertSame($before, $this->coverage());
            self::assertSame($rows, $s->connection->fetchAllAssociative('SELECT * FROM cache_occurrence'));
        }
    }

    public function testLateNarrowFillCannotReplaceANewerBroadGenerationAcrossConnections(): void
    {
        $first = $this->scenario->connection;
        $other = SyntheticDatabase::connect();
        $evaluator = new SeriesEvaluator($this->registry);
        $definitions = InjectedServices::make(SeriesDefinitions::class, [$first, $evaluator]);
        $narrow = $this->window('2026-11-01', 1);
        $captured = InjectedServices::make(Transactions::class, [$first])->run(
            fn(): SeriesSnapshot => $definitions->capture(null, $this->event->id, $this->series, $narrow),
        );
        $slots = $evaluator->evaluate($captured->rule, $captured->exceptions, $narrow);
        $this->prepare(connection: $other);
        $operation = InjectedServices::make(
            SeriesOccurrences::class,
            [$other, $this->scenario->accounts->clock, $this->registry],
        );
        self::assertCount(1, $operation->read(null, $this->event->id, $this->series, $this->window()));
        $before = $this->coverage();
        $this->denied(
            fn() => InjectedServices::make(Transactions::class, [$first])->run(
                function () use ($captured, $definitions, $narrow, $slots, $first): void {
                    $current = $definitions->capture(null, $this->event->id, $this->series, $narrow, true);
                    InjectedServices::make(OccurrenceCache::class, [$first, $this->scenario->accounts->clock])->replace(
                        $captured,
                        $current,
                        $slots,
                    );
                },
            ),
            'evaluation.generation_changed',
        );
        self::assertSame($before, $this->coverage());
        self::assertSame('2026-11-08', $before['date_until']);
        $other->close();
    }

    public function testNarrowEvaluationCannotBePublishedAsBroadCoverageWithoutAGenerationChange(): void
    {
        $s = $this->scenario;
        $evaluator = new SeriesEvaluator($this->registry);
        $definitions = InjectedServices::make(SeriesDefinitions::class, [$s->connection, $evaluator]);
        $captured = InjectedServices::make(Transactions::class, [$s->connection])->run(
            fn(): SeriesSnapshot => $definitions->capture(
                null,
                $this->event->id,
                $this->series,
                $this->window('2026-11-01', 1),
            ),
        );
        $slots = $evaluator->evaluate($captured->rule, $captured->exceptions, $captured->window);
        $this->denied(
            fn() => InjectedServices::make(Transactions::class, [$s->connection])->run(
                function () use ($captured, $definitions, $slots, $s): void {
                    $current = $definitions->capture(null, $this->event->id, $this->series, $this->window(), true);
                    InjectedServices::make(OccurrenceCache::class, [$s->connection, $s->accounts->clock])->replace(
                        $captured,
                        $current,
                        $slots,
                    );
                },
            ),
            'evaluation.context_changed',
        );
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
    }

    public function testTimeEditCommitsDuringTheSnapshotAndKeepsTheStableIdentity(): void
    {
        $s = $this->scenario;
        $this->provider->beforeEvaluation = function () use ($s): void {
            $this->provider->beforeEvaluation = null;
            $this->concurrentWrite(
                fn(Connection $other) => InjectedServices::make(
                    PublicationEdits::class,
                    [$other, $s->accounts->clock, $s->types],
                )->update(
                    $s->owner,
                    $this->event->id,
                    '1',
                    EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-03'), series: $this->series),
                ),
            );
        };
        $first = $this->read();
        self::assertCount(1, $first);
        self::assertSame('2026-11-01', $first[0]->time->startDate);
        $result = $this->read();
        self::assertCount(1, $result);
        self::assertSame('2026-11-03', $result[0]->time->startDate);
        self::assertTrue($first[0]->target->sameAs($result[0]->target));
        self::assertSame('unit', $result[0]->target->originalKey);
        self::assertSame(2, $this->provider->evaluations);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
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

    public function testHoldCommitsDuringTheSnapshotAndDeniesTheNextReadWithoutPublishingCache(): void
    {
        $s = $this->scenario;
        $this->provider->beforeEvaluation = function () use ($s): void {
            $this->provider->beforeEvaluation = null;
            $this->concurrentWrite(
                fn(Connection $other) => InjectedServices::make(Moderation::class, [$other, $s->accounts->clock])->hold(
                    $s->admin,
                    $this->event->id,
                    '1',
                    'Invented during evaluation',
                ),
            );
        };
        self::assertCount(1, $this->read());
        $this->denied(fn() => $this->read(), 'resource.not_found');
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
    }

    public function testTwoActualPhpReadersReturnTheSameIdentityWithoutPublishingGeneration(): void
    {
        $s = $this->scenario;
        $s->connection->close();
        $barrier = '/tmp/calendify-reader-race-' . bin2hex(random_bytes(8));
        mkdir($barrier, 0700);
        $workers = [];
        foreach ([0, 1] as $index) {
            $workers[] = function () use ($index, $s, $barrier): string {
                $connection = SyntheticDatabase::connect();
                $provider = new ControlledTimeProvider();
                $provider->beforeEvaluation = static function () use ($index, $barrier): void {
                    file_put_contents($barrier . '/' . $index, 'captured');
                    $deadline = hrtime(true) + 1500000000;
                    while (!is_file($barrier . '/0') || !is_file($barrier . '/1')) {
                        if (hrtime(true) >= $deadline) {
                            throw new RuntimeException('test.capture_barrier_timeout');
                        }
                        usleep(1000);
                    }
                };
                $operation = InjectedServices::make(
                    SeriesOccurrences::class,
                    [$connection, $s->accounts->clock, new RuleRegistry([$provider])],
                );
                try {
                    $result = $operation->read(null, $this->event->id, $this->series, $this->window());

                    return bin2hex($result[0]->target->digest());
                } finally {
                    $connection->close();
                }
            };
        }
        try {
            $results = ParallelWorkers::run($workers);
        } finally {
            foreach ([0, 1] as $index) {
                if (is_file($barrier . '/' . $index)) {
                    unlink($barrier . '/' . $index);
                }
            }
            rmdir($barrier);
        }
        self::assertSame($results[0], $results[1]);
        $connection = SyntheticDatabase::connect();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
        $connection->close();
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->event = $this->scenario->event();
        $this->series = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM time_rule'),
        );
        $this->provider = new ControlledTimeProvider();
        $this->registry = new RuleRegistry([$this->provider]);
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
