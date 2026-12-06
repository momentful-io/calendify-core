<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Evaluation\RunEvaluation;
use Calendify\Core\Module\Personal\Read\PersonalDefinitionCapture;
use Calendify\Core\Module\Personal\Read\PersonalDiscovery;
use Calendify\Core\Module\Personal\Read\RunOccurrences;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Tests\Fixtures\Personal\RelativeRunScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Authoritative run consumer correctness, independent of cached coverage and complete personal pages. */
final class RunOccurrencesTest extends TestCase
{
    private ReadPolicy $readPolicy;
    private RelativeRunScenario $s;

    /** @return iterable<string, array{string,string,string,string,?int,string,string,string,?string,?string}> */
    public static function relativeTimes(): iterable
    {
        yield 'civil skipped date' => [
            'date',
            '2011-12-30',
            'Pacific/Apia',
            '12:00:00',
            1,
            'wall',
            'reject',
            'reject',
            '2011-12-30',
            '2011-12-31',
        ];
        yield 'unknown point' => [
            'unknown',
            '2026-03-29',
            'Europe/Berlin',
            '12:00:00',
            null,
            'wall',
            'reject',
            'reject',
            '2026-03-29',
            null,
        ];
        yield 'spring wall' => [
            'zoned',
            '2026-03-29',
            'Europe/Berlin',
            '01:30:00.123456',
            7200,
            'wall',
            'reject',
            'reject',
            '2026-03-29 00:30:00.123456',
            '2026-03-29 01:30:00.123456',
        ];
        yield 'spring elapsed' => [
            'zoned',
            '2026-03-29',
            'Europe/Berlin',
            '01:30:00.123456',
            7200,
            'elapsed',
            'reject',
            'reject',
            '2026-03-29 00:30:00.123456',
            '2026-03-29 02:30:00.123456',
        ];
        yield 'early fold' => [
            'zoned',
            '2026-10-25',
            'Europe/Berlin',
            '02:30:00',
            null,
            'wall',
            'earlier',
            'reject',
            '2026-10-25 00:30:00.000000',
            null,
        ];
        yield 'late fold' => [
            'zoned',
            '2026-10-25',
            'Europe/Berlin',
            '02:30:00',
            null,
            'wall',
            'later',
            'reject',
            '2026-10-25 01:30:00.000000',
            null,
        ];
        yield 'spring skip' => [
            'zoned',
            '2026-03-29',
            'Europe/Berlin',
            '02:30:00',
            null,
            'wall',
            'reject',
            'skip',
            null,
            null,
        ];
        yield 'half hour fold' => [
            'zoned',
            '2026-04-05',
            'Australia/Lord_Howe',
            '01:45:00',
            null,
            'wall',
            'later',
            'reject',
            '2026-04-04 15:15:00.000000',
            null,
        ];
    }

    /** @return iterable<string, array{string,string}> */
    public static function providerFailures(): iterable
    {
        yield 'incomplete' => ['incomplete', 'evaluation.incomplete_provider'];
        yield 'duplicate' => ['duplicate', 'evaluation.duplicate_original_key'];
        yield 'partial failure' => ['throw-after-first', 'invented.partial_failure'];
    }

    /** @return iterable<string, array{string}> */
    public static function dimensions(): iterable
    {
        foreach (['steps', 'outputs', 'bytes', 'depth'] as $dimension) {
            yield $dimension => [$dimension];
        }
    }

    /** Full authored payload reads; size/current-guard probes must not satisfy the batching assertion. */
    private static function authoredRuleRead(string $sql): bool
    {
        return str_contains($sql, 'FROM time_rule') && str_contains($sql, 'WHERE id IN')
            && str_contains(
                $sql,
                'parameters',
            )
            && str_contains($sql, 'temporal_digest');
    }

    public function testTwoStartsAndRepeatedPlacementsRetainEveryIdentityAtFixedAnchors(): void
    {
        $s = $this->s->source;
        $second = $this->s->place($s->root, $s->event, 2);
        $runs = [$s->run($s->alice), $s->run($s->alice, anchor: '2026-10-24', zone: 'Pacific/Apia')];
        $output = $this->read();
        self::assertCount(4, $output);
        self::assertSame(['2026-03-28', '2026-03-30', '2026-10-24', '2026-10-26'],
            array_map(static fn(TemporalOccurrence $row): ?string => $row->time->startDate, $output));
        foreach ($output as $index => $row) {
            self::assertSame((string) $runs[intdiv($index, 2)], (string) $row->target->run);
            self::assertSame((string) (0 === $index % 2 ? $this->s->path : $second), (string) $row->target->path);
            self::assertSame('unit', $row->target->originalKey);
            self::assertSame((string) $s->series, (string) $row->target->series);
        }
        self::assertSame(1, $this->s->provider->preparations);
        self::assertSame(4, $this->s->provider->evaluations);
    }

    /**
     * @phpstan-impure Current database reads can change between invocations.
     *
     * @return list<TemporalOccurrence>
     */
    private function read(?Connection $connection = null, ?AuthenticatedAccount $actor = null): array
    {
        return $this->reader(connection: $connection)->read($actor ?? $this->s->source->alice, $this->window());
    }

    private function reader(?Connection $connection = null, int $maxDays = 366): RunOccurrences
    {
        $connection ??= $this->s->source->base->connection;

        return InjectedServices::make(
            RunOccurrences::class,
            [
                $connection,
                InjectedServices::make(
                    RunEvaluation::class,
                    [new RuleRegistry([$this->s->provider, new FixedRuleProvider()]), $this->s->types],
                    InjectedServices::forConnection($connection),
                ),
                new ReadLimits($maxDays),
            ],
        );
    }

    private function window(): ReadWindow
    {
        return new ReadWindow(
            CivilDate::fromString('2026-03-01'),
            CivilDate::fromString('2026-12-01'),
            new DateTimeImmutable('2026-03-01T00:00:00Z'),
            new DateTimeImmutable('2026-12-01T00:00:00Z'),
        );
    }

    public function testNestedDaysAreResolvedBeforeElapsedSecondsWithWallDuration(): void
    {
        $s = $this->s->source;
        $this->s->relative($s->event, 'zoned', duration: 7200);
        $branch = $s->base->calendar('nested')->id;
        $outer = $this->s->place($s->root, $branch, 1, 1800);
        $inner = $this->s->place($branch, $s->event, 0, 1800);
        $s->run($s->alice);
        $rows = $this->read();
        self::assertCount(2, $rows);
        $times = [];
        foreach ($rows as $row) {
            $times[(string) $row->target->path] = $row->time;
        }
        self::assertSame('2026-03-28 00:30:00.123456', $times[(string) $this->s->path]->startUtc);
        self::assertSame('2026-03-29 01:30:00.123456', $times[(string) $outer . '/' . $inner]->startUtc);
        self::assertSame('2026-03-29 03:30:00.123456', $times[(string) $outer . '/' . $inner]->endUtc);
    }

    public function testHundredStartsShareHundredDefinitionsButResolveAllTenThousandOutputs(): void
    {
        $s = $this->s->source;
        foreach (range(1, 99) as $index) {
            $event = $s->base->event('entry-' . $index)->id;
            $this->s->relative($event, days: $index);
            $this->s->place($s->root, $event);
        }
        foreach (range(1, 100) as $index) {
            $s->run(
                $s->alice,
                anchor: 0 === $index % 2 ? '2026-03-28' : '2026-04-01',
                zone: 0 === $index % 2 ? 'Europe/Berlin' : 'Pacific/Apia',
            );
        }
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            // Generous correctness allowance; this does not establish ordinary read latency or capacity.
            $output = $this->read(connection: $connection);
            self::assertCount(10000, $output);
            self::assertCount(
                10000,
                array_unique(
                    array_map(static fn(TemporalOccurrence $row): string => bin2hex($row->target->digest()), $output),
                ),
            );
            self::assertSame(100, $this->s->provider->preparations);
            self::assertSame(
                200,
                $this->s->provider->evaluations,
                'Two temporal anchors share pure unit work; all10000 run/path identities and charges remain.',
            );
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM collection_item item'),
                ),
            );
            self::assertCount(1, array_filter($log->statements, self::authoredRuleRead(...)));
            self::assertSame(['2026-04-01', '2026-07-09', '2026-03-28', '2026-07-05'],
                [
                    $output[0]->time->startDate,
                    $output[99]->time->startDate,
                    $output[100]->time->startDate,
                    $output[199]->time->startDate,
                ]);
        } finally {
            $connection->close();
        }
    }

    public function testCurrentSpanAddsLateEntriesWithoutMovingTheAnchorOrExistingTargets(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $before = $this->read()[0];
        $event = $s->base->event('late-entry')->id;
        $this->s->relative($event, days: 200);
        $this->s->place($s->root, $event);
        $after = $this->read();
        self::assertCount(2, $after);
        self::assertTrue($before->target->sameAs($after[0]->target));
        self::assertSame('2026-03-28', $after[0]->time->startDate);
        self::assertSame('2026-10-14', $after[1]->time->startDate);
        self::assertSame('2026-03-28', $s->base->connection->fetchOne('SELECT anchor_date FROM collection_run'));
    }

    #[DataProvider('relativeTimes')]
    public function testActualSqlDefinitionsResolveDateUnknownDstAndDurationPolicy(
        string $shape,
        string $anchor,
        string $zone,
        string $clock,
        ?int $duration,
        string $mode,
        string $fold,
        string $gap,
        ?string $start,
        ?string $end,
    ): void {
        $s = $this->s->source;
        $this->s->relative($s->event, $shape, duration: $duration, clock: $clock, columns: [
            'duration_mode' => $mode,
            'fold_policy' => $fold,
            'gap_policy' => $gap,
        ]);
        $s->run($s->alice, anchor: $anchor, zone: $zone);
        $from = CivilDate::fromString($anchor)->plusDays(-1);
        $until = CivilDate::fromString($anchor)->plusDays(2);
        $window = new ReadWindow(
            $from,
            $until,
            new DateTimeImmutable((string) $from . 'T00:00:00Z'),
            new DateTimeImmutable((string) $until . 'T00:00:00Z'),
        );
        $rows = $this->reader()->read($s->alice, $window);
        self::assertCount(null === $start ? 0 : 1, $rows);
        if (null !== $start) {
            self::assertSame($shape, $rows[0]->time->shape);
            self::assertSame($start, 'zoned' === $shape ? $rows[0]->time->startUtc : $rows[0]->time->startDate);
            self::assertSame($end, 'zoned' === $shape ? $rows[0]->time->endUtc : $rows[0]->time->endDate);
        }
    }

    public function testLongOverlapBeforeWindowAndPointHalfOpenBoundary(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice, anchor: '2026-02-01');
        $this->s->relative($s->event, duration: 60);
        self::assertCount(1, $this->read());
        $this->s->relative($s->event, 'unknown', duration: null);
        self::assertSame([], $this->read());
        $s->base->connection->update('collection_run', ['anchor_date' => '2026-12-01'], ['id' => $s->runKey($run)]);
        self::assertSame([], $this->read());
        $s->base->connection->update('collection_run', ['anchor_date' => '2026-03-01'], ['id' => $s->runKey($run)]);
        self::assertCount(1, $this->read());
    }

    public function testTextAndOrderKeepTemporalInputsButCompensatingEdgesInvalidateThem(): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('strict_restart'));
        $branch = $s->base->calendar('branch')->id;
        $outer = $this->s->place($s->root, $branch, 1);
        $inner = $this->s->place($branch, $s->event, 2);
        $s->run($s->alice);
        $before = $this->temporalDigest();
        $s->base->connection->executeStatement(
            'UPDATE publication SET version=version+1 WHERE id=?',
            [$s->base->internal($s->event)],
        );
        $s->base->connection->update(
            'publication_text',
            ['title' => 'Corrected current title'],
            ['publication_id' => $s->base->internal($s->event)],
        );
        $s->base->connection->update(
            'collection_item',
            ['position' => 99],
            ['public_uuid' => $outer->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        self::assertSame($before, $this->temporalDigest());
        $first = $this->read();
        $s->base->connection->update(
            'collection_item',
            ['offset_days' => 2],
            ['public_uuid' => $outer->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $s->base->connection->update(
            'collection_item',
            ['offset_days' => 1],
            ['public_uuid' => $inner->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        self::assertNotSame($before, $this->temporalDigest());
        self::assertSame(
            array_map(static fn(TemporalOccurrence $row): array => [$row->target->tuple(), $row->time->columns()],
                $first),
            array_map(static fn(TemporalOccurrence $row): array => [$row->target->tuple(), $row->time->columns()],
                $this->read()),
        );
    }

    private function temporalDigest(): string
    {
        return InjectedServices::make(
            PersonalDiscovery::class,
            [$this->s->source->base->connection, 'policies' => $this->readPolicy],
        )->consume($this->s->source->alice, function (PersonalReadPlan $plan): string {
            [, $digests] = InjectedServices::make(
                PersonalDefinitionCapture::class,
                [new SeriesEvaluator(new RuleRegistry([$this->s->provider])), $this->s->types],
                InjectedServices::forConnection($this->s->source->base->connection),
            )->capture($plan);

            return array_values($digests)[0];
        });
    }

    public function testRemovedPlacementDoesNotRepointAnExactIgnore(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice);
        $ignored = SelectionTarget::personal(
            $s->event,
            $s->series,
            'unit',
            $run,
            PlacementPath::fromString((string) $this->s->path),
        );
        $s->mark($s->alice, 'ignore', $ignored);
        self::assertSame([], $this->read());
        $s->base->connection->delete(
            'collection_item',
            ['public_uuid' => $this->s->path->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $new = $this->s->place($s->root, $s->event);
        $rows = $this->read();
        self::assertCount(1, $rows);
        self::assertSame((string) $new, (string) $rows[0]->target->path);
        self::assertFalse($ignored->sameAs($rows[0]->target));
        self::assertSame(
            1,
            (int) $s->base->connection->fetchOne(
                'SELECT COUNT(*) FROM personal_selection WHERE account_id=?',
                [$s->base->accounts->internal($s->alice)],
            ),
        );
    }

    public function testWholeIgnorePrunesUnsupportedDefinitionAndExactIgnoreKeepsOtherPlacement(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice);
        $other = $this->s->place($s->root, $s->event, 1);
        $s->mark(
            $s->alice,
            'ignore',
            SelectionTarget::personal(
                $s->event,
                $s->series,
                'unit',
                $run,
                PlacementPath::fromString((string) $this->s->path),
            ),
        );
        self::assertSame((string) $other, (string) $this->read()[0]->target->path);
        $this->s->rule(['provider_key' => 'example.missing']);
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->event));
        self::assertSame([], $this->read());
        self::assertSame(1, $this->s->provider->preparations);
    }

    public function testMovedInIncludedExcludedAndUnknownOriginalUseTheCommonExceptionPolicy(): void
    {
        $s = $this->s->source;
        $s->run($s->alice, anchor: '2026-02-01');
        $this->override('unit', 'move', '2026-03-28');
        $this->override('extra', 'include', '2026-03-29');
        $rows = $this->read();
        self::assertSame(['extra', 'unit'],
            array_map(static fn(TemporalOccurrence $row): ?string => $row->target->originalKey, $rows));
        self::assertSame(['2026-03-29', '2026-03-28'],
            array_map(static fn(TemporalOccurrence $row): ?string => $row->time->startDate, $rows));
        $s->base->connection->executeStatement(
            "UPDATE occurrence_override SET action='exclude',replacement_shape=NULL,start_date=NULL,end_date=NULL WHERE original_key='unit'",
        );
        self::assertSame('extra', $this->read()[0]->target->originalKey);
        $this->override('missing-original', 'exclude');
        $this->expectExceptionMessage('evaluation.exception_original_missing');
        $this->read();
    }

    private function override(string $key, string $action, ?string $date = null): void
    {
        $s = $this->s->source;
        $s->base->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $s->base->connection->fetchOne(
                'SELECT id FROM time_rule WHERE public_uuid=?',
                [$s->series->bytes()],
                [ParameterType::BINARY],
            ),
            'original_key' => $key,
            'action' => $action,
            'replacement_shape' => null === $date ? null : 'date',
            'start_date' => $date,
            'end_date' => null === $date ? null : (string) CivilDate::fromString($date)->plusDays(1),
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    #[DataProvider('providerFailures')]
    public function testLateProviderFailureNeverCallsConsumerOrWritesRunCoverage(string $mode, string $message): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $this->s->provider->mode = $mode;
        $called = false;
        try {
            $this->reader()->consume($s->alice, $this->window(), static function () use (&$called): void {
                $called = true;
            });
            self::fail('An incomplete required provider must refuse the complete consumer.');
        } catch (DomainException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
        self::assertFalse($called);
        self::assertFalse($s->base->connection->isTransactionActive());
        self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
    }

    public function testCompleteZeroAndAbsentCachesLeaveAuthoredSelectionsAndRunIntact(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice);
        $s->mark(
            $s->alice,
            'agenda',
            SelectionTarget::personal(
                $s->event,
                $s->series,
                'unit',
                $run,
                PlacementPath::fromString((string) $this->s->path),
            ),
        );
        $this->s->provider->mode = 'zero';
        self::assertSame([], $this->read());
        $this->s->provider->mode = 'normal';
        self::assertCount(1, $this->read());
        self::assertSame(
            1,
            (int) $s->base->connection->fetchOne(
                'SELECT COUNT(*) FROM personal_selection WHERE account_id=?',
                [$s->base->accounts->internal($s->alice)],
            ),
        );
        self::assertSame(1, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
    }

    public function testUnsupportedLaterOutOfWindowDefinitionRefusesBeforeAnyRunEvaluation(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $event = $s->base->event('unsupported-later')->id;
        $this->s->relative($event, days: 5000, columns: ['provider_key' => 'example.absent']);
        $this->s->place($s->root, $event);
        try {
            $this->read();
            self::fail('Out-of-window required definitions must be validated.');
        } catch (DomainException $failure) {
            self::assertSame('time.provider_unavailable', $failure->getMessage());
        }
        self::assertSame(0, $this->s->provider->evaluations);
    }

    public function testAuthoredRulesAndCommonOverridesCrossFiveHundredWithoutPerRunSql(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $row = $s->base->connection->fetchAssociative(
            'SELECT * FROM time_rule WHERE content_id=?',
            [$s->base->internal($s->event)],
        );
        self::assertIsArray($row);
        unset($row['id'], $row['read_guard'], $row['read_supported'], $row['read_bytes'], $row['identity_digest'], $row['relative_result_shape'], $row['relative_start_time'], $row['relative_duration_days'], $row['parameter_bytes'], $row['relative_context_free']);
        foreach (range(1, 500) as $index) {
            $s->base->connection->insert(
                'time_rule',
                array_replace($row, ['public_uuid' => Identity::create()->bytes()]),
                ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
            );
        }
        foreach (range(1, 501) as $index) {
            $this->override(sprintf('extra-%04d', $index), 'include', '2026-03-29');
        }
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            // Boundary correctness budget only; output count is not a page/performance claim.
            $reader = $this->reader(connection: $connection);
            self::assertCount(1002, $reader->read($s->alice, $this->window()));
            self::assertSame(501, $this->s->provider->preparations);
            self::assertSame(
                2,
                $this->s->provider->evaluations,
                'One exceptional definition and 500 byte-equivalent plain definitions retain 1002 separate outputs.',
            );
            self::assertCount(2, array_filter($log->statements, self::authoredRuleRead(...)));
            self::assertCount(
                2,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM occurrence_override WHERE id IN'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testOversizedParametersAreRefusedBeforeFullPayloadRead(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $this->s->rule(
            [
                'parameters' => json_encode(
                    ['schema' => 'urn:example:payload:relative:1', 'data' => ['invented' => str_repeat('x', 66000)]],
                    \JSON_THROW_ON_ERROR,
                ),
            ],
        );
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            try {
                $this->read(connection: $connection);
                self::fail('Payload size must be admitted before materialization.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('time.parameters_too_large', $failure->getMessage());
            }
            self::assertSame([], array_values(array_filter($log->statements, self::authoredRuleRead(...))));
            self::assertSame(0, $this->s->provider->preparations);
        } finally {
            $connection->close();
        }
    }

    public function testMalformedRelativePayloadIsRejectedThroughActualRegistryBeforeProviderPrepare(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $this->s->rule(['parameters' => '{"schema":"urn:example:payload:relative:1","data":{"shape":"zoned"}}']);
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->read();
        } finally {
            self::assertSame(0, $this->s->provider->preparations);
        }
    }

    public function testOnlyExplicitlyStartableInstalledCollectionTypeCanSupplyRuns(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $s->base->connection->update(
            'publication',
            ['type_key' => 'calendify.calendar'],
            ['id' => $s->base->internal($s->root)],
        );
        $this->expectExceptionMessage('time.run_capability_unavailable');
        try {
            $this->read();
        } finally {
            self::assertSame(0, $this->s->provider->preparations);
        }
    }

    public function testCurrentPrivateIntermediateAndCanonicalContextsSuppressBeforeProviderWork(): void
    {
        $s = $this->s->source;
        $s->base->connection->delete(
            'collection_item',
            ['public_uuid' => $this->s->path->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $branch = $s->base->calendar('private-branch', 'private')->id;
        $this->s->place($s->root, $branch);
        $this->s->place($branch, $s->event);
        $s->run($s->alice);
        self::assertSame([], $this->read());
        self::assertSame(0, $this->s->provider->preparations);
        $s->base->connection->update('publication', ['visibility' => 'public'], ['id' => $s->base->internal($branch)]);
        self::assertCount(1, $this->read());
        $s->base->connection->update(
            'content',
            ['canonical_schedule_id' => $s->base->internal($branch)],
            ['id' => $s->base->internal($s->event)],
        );
        $s->base->connection->update(
            'publication',
            ['moderation_state' => 'held'],
            ['id' => $s->base->internal($branch)],
        );
        self::assertSame([], $this->read());
        self::assertSame(1, $this->s->provider->preparations);
    }

    public function testOnlyCurrentHumanParticipantReceivesOutputsAfterRevocationOrEnd(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice);
        self::assertSame([], $this->read(actor: $s->base->owner));
        self::assertCount(1, $this->read());
        $s->base->connection->update('collection_subscription', ['state' => 'ended'], ['run_id' => $s->runKey($run)]);
        self::assertSame([], $this->read());
        $s->base->connection->update(
            'account',
            ['state' => 'blocked'],
            ['id' => $s->base->accounts->internal($s->alice)],
        );
        $this->expectException(DomainException::class);
        $this->read();
    }

    public function testSelectedRunTimesCanFinishWhilePathDeletionAndOwnerRevocationCommit(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $other = SyntheticDatabase::connect();
        try {
            $this
                ->reader()->consume(
                    $s->alice,
                    $this->window(),
                    function (CalendarReadSnapshot $snapshot) use ($s, $other): void {
                        self::assertSame($s->base->connection, $snapshot->connection);
                        self::assertFalse($snapshot->connection->isTransactionActive());
                        self::assertCount(1, $snapshot->occurrences);
                        $other->beginTransaction();
                        foreach (
                            [
                                'SELECT id FROM time_rule WHERE public_uuid=? FOR UPDATE NOWAIT' => $s->series->bytes(),
                                'SELECT id FROM collection_item WHERE public_uuid=? FOR UPDATE NOWAIT' => $this->s->path->bytes(),
                                'SELECT id FROM account WHERE public_uuid=? FOR UPDATE NOWAIT' => $s->alice->id->bytes(),
                            ] as $sql => $id
                        ) {
                            self::assertNotFalse($other->fetchOne($sql, [$id], [ParameterType::BINARY]));
                        }
                        $other->executeStatement(
                            'DELETE FROM collection_item WHERE public_uuid=?',
                            [$this->s->path->bytes()],
                            [ParameterType::BINARY],
                        );
                        $other->commit();
                        InjectedServices::make(Accounts::class, [$other, $s->base->accounts->clock])->logoutEverywhere(
                            $s->alice,
                        );
                        self::assertSame(
                            0,
                            (int) $snapshot->connection->fetchOne(
                                'SELECT COUNT(*) FROM collection_item WHERE public_uuid=?',
                                [$this->s->path->bytes()],
                                [ParameterType::BINARY],
                            ),
                        );
                        self::assertCount(1, $snapshot->occurrences);
                    },
                );
            self::assertFalse($s->base->connection->isTransactionActive());
            $this->expectException(AuthenticationFailed::class);
            $this->read();
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }

    public function testEveryRunPlacementIsDistinctAndLaterProviderFailureReleasesNoPartialResult(): void
    {
        $s = $this->s->source;
        $s->run($s->alice);
        $s->run($s->alice);
        $this->s->place($s->root, $s->event, 1);
        self::assertCount(4, $this->read());
        $count = 0;
        $this->s->provider->beforeEvaluation = static function () use (&$count): void {
            if (2 === ++$count) {
                throw new DomainException('invented.later_failure');
            }
        };
        $called = false;
        try {
            $this->reader()->consume($s->alice, $this->window(), static function () use (&$called): void {
                $called = true;
            });
            self::fail('A later provider failure must suppress the entire result.');
        } catch (DomainException $failure) {
            self::assertSame('invented.later_failure', $failure->getMessage());
        }
        self::assertSame(2, $count);
        self::assertFalse($called);
        self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
    }

    public function testFirstOversizedWindowIsRejectedBeforeAnySql(): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        $log->statements = [];
        try {
            foreach ([90, 730] as $days) {
                try {
                    $from = new DateTimeImmutable('2026-01-01T00:00:00Z');
                    $until = $from->modify('+' . $days . ' days');
                    $window = new ReadWindow(
                        CivilDate::fromString('2026-01-01'),
                        CivilDate::fromString($until->format('Y-m-d')),
                        $from,
                        $until,
                    );
                    $this->reader(connection: $connection, maxDays: 31)->read($this->s->source->alice, $window);
                    self::fail('The first window must honor the installation maximum.');
                } catch (InvalidArgumentException $failure) {
                    self::assertSame('time.invalid_window', $failure->getMessage());
                }
            }
            self::assertSame([], $log->statements);
        } finally {
            $connection->close();
        }
    }

    public function testExistingUnpreparedProviderRetainsItsCallbackAndFailureValidation(): void
    {
        $s = $this->s->source;
        $absolute = $s->base->event('absolute')->id;
        $this->s->place($s->root, $absolute);
        $s->run($s->alice);
        $provider = new ControlledTimeProvider('duplicate');
        $reader = InjectedServices::make(
            RunOccurrences::class,
            [
                $s->base->connection,
                InjectedServices::make(
                    RunEvaluation::class,
                    [new RuleRegistry([$this->s->provider, $provider]), $this->s->types],
                    InjectedServices::forConnection($this->s->source->base->connection),
                ),
            ],
        );
        $this->expectExceptionMessage('evaluation.duplicate_original_key');
        try {
            $reader->read($s->alice, $this->window());
        } finally {
            self::assertSame(1, $provider->evaluations);
        }
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->s = new RelativeRunScenario();
    }

    protected function tearDown(): void
    {
        $this->s->source->base->connection->close();
    }
}
