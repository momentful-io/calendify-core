<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportPlacement;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Http\Serializer\OccurrencePageValues;
use Calendify\Core\Module\Calendar\Preparation\CandidateOrderPreparation;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Importing\ImportGraphs;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Orchestration\ImportGraphWorkflow;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Clock\MockClock;

final class CandidateRecoveryTest extends TestCase
{
    private PublicationScenario $s;
    private Connection $connection;
    private CoreServices $core;
    private MockClock $clock;

    /** @return iterable<string,array{string,list<int>}> */
    public static function nativeRecoveryFailures(): iterable
    {
        yield 'native timeout' => ['SELECT 1 WHERE SLEEP(0.2)=0', [1969, 3024]];
        yield 'native engine interrupt' => [
            "SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=188, MESSAGE_TEXT='synthetic native interrupt'",
            [188],
        ];
    }

    /** @return iterable<string,array{string,string,string,string,string,FoldPolicy,FoldPolicy,string}> */
    public static function rejectedPreparationWindows(): iterable
    {
        yield 'ambiguous start' => [
            '2026-11-01',
            '2026-05-01',
            '2026-12-01',
            '01:30:00',
            '02:30:00',
            FoldPolicy::Reject,
            FoldPolicy::Later,
            'time.ambiguous',
        ];
        yield 'reversed fold interval' => [
            '2026-11-01',
            '2026-05-01',
            '2026-12-01',
            '01:00:00',
            '01:30:00',
            FoldPolicy::Later,
            FoldPolicy::Earlier,
            'time.invalid_bounds',
        ];
        yield 'future gap' => [
            '2027-01-01',
            '2026-10-01',
            '2027-04-01',
            '02:30:00',
            '03:30:00',
            FoldPolicy::Reject,
            FoldPolicy::Later,
            'time.gap',
        ];
    }

    public function testFreshRootStartsReadyAndCheckSeparatesCleanSourceFromUnavailableOrdering(): void
    {
        $root = $this->root('fresh-recovery');
        $query = $this->query();
        self::assertTrue($this->header($root)['ready']);
        $maintenance = $this->core->preparationMaintenance();
        self::assertTrue($maintenance->execute(MaintenanceAction::Check, $root, $query)['prepared']);
        $this->connection->transactional(function () use ($root): void {
            $header = $this->header($root);
            $header['ready'] = false;
            $state = InjectedServices::make(ReadFreshness::class, [$this->connection])->forMaintenance();
            InjectedServices::make(CollectionReadMetadata::class, [$this->connection])->publishCandidate(
                $this->s->internal($root),
                $header,
                $state,
            );
        });
        $checked = $maintenance->execute(MaintenanceAction::Check, $root, $query);
        self::assertTrue($checked['clean']);
        self::assertTrue($checked['source_valid']);
        self::assertFalse($checked['prepared']);
        self::assertFalse($checked['candidate_ready']);
        self::assertTrue($checked['candidate']['environment_current']);
        self::assertFalse($this->header($root)['ready'], 'Check performs no recovery writes.');
        self::assertTrue($maintenance->execute(MaintenanceAction::Repair, $root, $query)['prepared']);
        $status = $maintenance->status();
        self::assertArrayHasKey('candidate_availability', $status);
        self::assertSame(
            0,
            $status['candidate_availability']['roots']['ready'],
            'A repaired week does not certify the wider ordinary status window.',
        );
        self::assertSame(1, $status['candidate_availability']['roots']['unavailable']);
    }

    private function root(string $slug): Identity
    {
        return $this->core->resources()->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.calendar', 'en', $slug, $slug,
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        )->id;
    }

    private function query(): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100);
    }

    /** @return array<string,mixed>
     * @phpstan-impure
     */
    private function header(Identity $root): array
    {
        $document = json_decode(
            (string) $this->connection->fetchOne(
                'SELECT metadata FROM cache_collection_read_metadata WHERE root_id=?',
                [$this->s->internal($root)],
            ),
            true,
            16,
            \JSON_THROW_ON_ERROR,
        );

        return $document['candidate'];
    }

    public function testCompleteStoreLossRecoversWithoutSchedulingAndContinuationSurvivesThePlanChange(): void
    {
        $root = $this->root('loss-recovery');
        $this->attach(
            $root,
            $this->event('loss-event', FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 7)),
        );
        $before = $this->connection->fetchAllAssociative(
            'SELECT id,version,access_version FROM publication ORDER BY id',
        );
        $this->losePreparation();
        $reader = $this->core->collectionOccurrences(str_repeat('recovery-cursor-', 3));
        $cursor = null;
        $dates = [];
        do {
            $page = $reader->read(
                null,
                $root,
                new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2, after: $cursor),
            );
            array_push($dates, ...array_map(static fn($item): ?string => $item->time->startDate, $page->items));
            $cursor = $page->nextCursor;
            self::assertTrue($this->header($root)['ready']);
        } while (null !== $cursor);
        self::assertSame(array_map(static fn(int $day): string => '2026-11-0' . $day, range(1, 7)), $dates);
        self::assertSame(
            $before,
            $this->connection->fetchAllAssociative('SELECT id,version,access_version FROM publication ORDER BY id'),
        );
        $this->assertCanonical($root);
    }

    private function attach(Identity $root, Identity $entry): void
    {
        $this->core->resources()->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
    }

    private function event(string $slug, FixedTimeDefinition $time): Identity
    {
        return $this->core->resources()->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.event', 'en', $slug, $slug,
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
            ),
        )->id;
    }

    private function losePreparation(): void
    {
        foreach (
            [
                'cache_collection_read_metadata',
                'cache_collection_order',
                'cache_occurrence',
                'cache_evaluation_coverage',
            ] as $table
        ) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
    }

    private function assertCanonical(Identity $root): void
    {
        $key = str_repeat('recovery-cursor-', 3);
        $actual = $this->core->collectionOccurrences($key)->read(null, $root, $this->query());
        $expected = $this->core
            ->collectionOccurrences($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead))->read(
                null,
                $root,
                $this->query(),
            );
        $values = new OccurrencePageValues();
        self::assertSame(
            json_encode(array_map(fn($item) => $values->item($item, $expected->locale), $expected->items),
                \JSON_THROW_ON_ERROR),
            json_encode(array_map(fn($item) => $values->item($item, $actual->locale), $actual->items),
                \JSON_THROW_ON_ERROR),
        );
    }

    /** @param list<int> $codes */
    #[DataProvider('nativeRecoveryFailures')]
    public function testPersonalRecoveryInterruptionRollsBackReleasesItsLeaseAndNeverReturnsAPartialPage(
        string $statement,
        array $codes,
    ): void {
        $root = $this->root('personal-deadline');
        $entry = $this->event('personal-deadline-event', FixedTimeDefinition::date('2026-11-02'));
        $this->attach($root, $entry);
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $this->losePreparation();
        $before = $this->connection->fetchAllAssociative(
            'SELECT id,version,access_version FROM publication ORDER BY id',
        );
        $gate = new class ($statement) extends AbstractLogger {
            public ?Connection $connection = null;
            public bool $entered = false;

            public function __construct(private readonly string $statement) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (!$this->entered && isset($context['sql']) && \is_string($context['sql'])
                    && str_contains(
                        $context['sql'],
                        'INSERT IGNORE INTO cache_collection_order',
                    )) {
                    $this->entered = true;
                    ($this->connection ?? throw new LogicException('synthetic.connection_required'))->fetchOne(
                        $this->statement,
                    );
                }
            }
        };
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            statementTimeoutMilliseconds: 50,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        $gate->connection = $connection;
        try {
            $reader = (new CoreServices($connection, $this->clock))->personalStreamReader(
                str_repeat('recovery-deadline-', 3),
            );
            try {
                $reader->read($this->s->owner, $this->query());
                self::fail('A failed recovery must refuse the response after its prepared page.');
            } catch (DomainException $failure) {
                self::assertSame('evaluation.incomplete', $failure->getMessage());
                self::assertInstanceOf(DriverException::class, $failure->getPrevious());
                self::assertContains((int) $failure->getPrevious()->getCode(), $codes);
            }
            self::assertTrue($gate->entered);
            self::assertFalse($connection->isTransactionActive());
            self::assertNull(
                InjectedServices::service($connection, OperationScope::class, 'calendify.core.operation_scope')
                    ->current(),
            );
            foreach (
                [
                    'cache_collection_read_metadata',
                    'cache_collection_order',
                    'cache_occurrence',
                    'cache_evaluation_coverage',
                ] as $table
            ) {
                self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
            }
            self::assertSame(
                $before,
                $connection->fetchAllAssociative('SELECT id,version,access_version FROM publication ORDER BY id'),
            );
            $lock = 'calendify:freshness:' . substr(hash('sha256', $connection->getDatabase() . ':' . $root), 0, 40);
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT GET_LOCK(?,0)', [$lock]));
            $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            $page = $reader->read($this->s->owner, $this->query());
            self::assertSame([(string) $entry],
                array_map(static fn($item): string => (string) $item->target->publication, $page->items));
            self::assertTrue($this->header($root)['ready']);
        } finally {
            $connection->close();
        }
    }

    public function testDurablePartialRecoveryKeepsCompletedUnitsCurrentAcrossASupportedWrite(): void
    {
        $root = $this->root('bounded-recovery');
        $entries = [];
        foreach (range(1, 9) as $index) {
            $entries[] = $entry = $this->event(
                'bounded-event-' . $index,
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 1000),
            );
            $this->attach($root, $entry);
        }
        $this->losePreparation();
        $this->core
            ->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(
                null,
                $root,
                new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2),
            );
        self::assertTrue($this->header($root)['building']);
        self::assertFalse($this->header($root)['ready']);
        $kept = $this->connection->fetchOne(
            "SELECT e.generation_token FROM cache_evaluation_coverage e JOIN time_rule r ON e.unit_kind='series' AND e.unit_id=r.id WHERE r.content_id=?",
            [$this->s->internal($entries[1])],
        );
        $this->core->resources()->entries->update(
            $this->s->owner,
            $entries[0],
            $this->s->version($entries[0]),
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-02')->repeating('DAILY', count: 1000),
            ),
        );
        self::assertTrue($this->header($root)['building']);
        // A new consumer resumes from durable existing unit completions, not a PHP cursor.
        $other = SyntheticDatabase::withClassificationCache($this->connection, ClassificationCacheMode::OnWrite);
        try {
            (new CoreServices($other, $this->clock))
                ->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(null, $root, $this->query());
        } finally {
            $other->close();
        }
        self::assertTrue($this->header($root)['ready']);
        self::assertSame(
            $kept,
            $this->connection->fetchOne(
                "SELECT e.generation_token FROM cache_evaluation_coverage e JOIN time_rule r ON e.unit_kind='series' AND e.unit_id=r.id WHERE r.content_id=?",
                [$this->s->internal($entries[1])],
            ),
        );
        $this->assertCanonical($root);
    }

    public function testOrdinaryWindowRolloverRecoversCurrentCoverage(): void
    {
        $root = $this->root('rollover-recovery');
        $this->attach($root, $this->event('rollover-event', FixedTimeDefinition::date('2027-03-05')));
        self::assertSame('2027-03-01', $this->header($root)['date_until']);
        $this->clock->modify('+4 months');
        $page = $this->core
            ->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(
                null,
                $root,
                new OccurrenceQuery('2027-03-01', '2027-04-01'),
            );
        self::assertSame(['2027-03-05'], array_map(static fn($item): ?string => $item->time->startDate, $page->items));
        self::assertSame('2027-02-01', $this->header($root)['date_from']);
        self::assertSame('2027-07-01', $this->header($root)['date_until']);
        self::assertTrue($this->header($root)['ready']);
    }

    public function testDisabledPoliciesAndOperatorBarriersDoNotTriggerOrReleaseRecovery(): void
    {
        $root = $this->root('policy-recovery');
        $this->attach($root, $this->event('policy-event', FixedTimeDefinition::date('2026-11-01')));
        $this->losePreparation();
        foreach ([ClassificationCacheMode::Disabled, ClassificationCacheMode::RebuildOnly] as $mode) {
            $connection = SyntheticDatabase::withClassificationCache($this->connection, $mode);
            try {
                $page = (new CoreServices($connection, $this->clock))
                    ->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(null, $root, $this->query());
                self::assertCount(1, $page->items);
                self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
            } finally {
                $connection->close();
            }
        }
        $maintenance = $this->core->preparationMaintenance();
        $maintenance->begin($root);
        try {
            $this->core->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(null, $root, $this->query());
            self::fail('Explicit operator maintenance must remain a read barrier.');
        } catch (DomainException $failure) {
            self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
        }
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT maintenance FROM calendar_read_maintenance WHERE root_id=?',
                [$this->s->internal($root)],
            ),
        );
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
        self::assertTrue($maintenance->execute(MaintenanceAction::Repair, $root, $this->query())['prepared']);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT maintenance FROM calendar_read_maintenance WHERE root_id=?',
                [$this->s->internal($root)],
            ),
        );
    }

    public function testExistingRootLeaseCoalescesRecoveryAndAnActiveReadResumesAfterRelease(): void
    {
        $root = $this->root('lease-recovery');
        $this->attach($root, $this->event('lease-event', FixedTimeDefinition::date('2026-11-01')));
        $this->losePreparation();
        $holder = SyntheticDatabase::withClassificationCache($this->connection, ClassificationCacheMode::OnWrite);
        $lock = 'calendify:freshness:' . substr(hash('sha256', $this->connection->getDatabase() . ':' . $root), 0, 40);
        try {
            self::assertSame(1, (int) $holder->fetchOne('SELECT GET_LOCK(?,0)', [$lock]));
            $page = $this->core
                ->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(null, $root, $this->query());
            self::assertCount(1, $page->items);
            self::assertSame(
                0,
                (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'),
            );
        } finally {
            $holder->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            $holder->close();
        }
        $page = $this->core
            ->collectionOccurrences(str_repeat('recovery-cursor-', 3))->read(null, $root, $this->query());
        self::assertCount(1, $page->items);
        self::assertTrue($this->header($root)['ready']);
    }

    public function testOperatorStatusSurvivesAnInstallationBarrier(): void
    {
        $this->root('status-barrier');
        $this->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
        $status = $this->core->preparationMaintenance()->status();
        self::assertTrue($status['core_maintenance']);
        self::assertTrue($status['maintenance']);
        self::assertSame(['status' => 'unavailable', 'reason' => 'installation.incompatible_or_maintenance'],
            $status['candidate_availability']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT maintenance FROM core_installation WHERE id=1'));
    }

    #[DataProvider('rejectedPreparationWindows')]
    public function testFutureDstRejectionInPreparationDoesNotRejectAValidWriteOrRequestedWindow(
        string $now,
        string $start,
        string $until,
        string $startClock,
        string $endClock,
        FoldPolicy $startFold,
        FoldPolicy $endFold,
        string $code,
    ): void {
        $this->clock = new MockClock($now . 'T10:00:00Z');
        $this->core = new CoreServices($this->connection, $this->clock);
        $ordinary = CandidateOrderPreparation::ordinaryWindow($this->clock->now());
        $requestedFrom = $this->clock->now()->modify('first day of previous month')->format('Y-m-10');
        $requestedUntil = $this->clock->now()->modify('first day of previous month')->format('Y-m-17');
        $root = $this->root('dst-recovery');
        $time = FixedTimeDefinition::zoned(
            $start . 'T' . $startClock,
            $start . 'T' . $endClock,
            'America/New_York',
            $startFold,
            $endFold,
        )->repeating('DAILY', endDate: $until, gapPolicy: 'reject');
        $entry = $this->event('dst-event', $time);
        $this->attach($root, $entry);
        self::assertFalse($this->header($root)['ready']);
        self::assertSame($code, $this->header($root)['reason']);
        $reader = $this->core->collectionOccurrences(str_repeat('recovery-cursor-', 3));
        $dates = [];
        $cursor = null;
        do {
            $page = $reader->read(
                null,
                $root,
                new OccurrenceQuery($requestedFrom, $requestedUntil, pageSize: 2, after: $cursor),
            );
            foreach ($page->items as $item) {
                $dates[] = substr((string) $item->time->startUtc, 0, 10);
            }
            $cursor = $page->nextCursor;
            self::assertTrue($this->header($root)['ready']);
            self::assertSame($requestedFrom, $this->header($root)['date_from']);
            self::assertSame($requestedUntil, $this->header($root)['date_until']);
        } while (null !== $cursor);
        self::assertSame(array_map(static fn(int $day): string => substr($requestedFrom, 0, 8) . $day, range(10, 16)),
            $dates);
        // A supported policy correction makes the wider window resolvable again.
        $this->core->resources()->entries->update(
            $this->s->owner,
            $entry,
            $this->s->version($entry),
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::zoned(
                    $start . 'T' . $startClock,
                    $start . 'T' . $endClock,
                    'America/New_York',
                    FoldPolicy::Earlier,
                    FoldPolicy::Later,
                )->repeating('DAILY', endDate: $until),
            ),
        );
        $page = $reader->read(
            null,
            $root,
            new OccurrenceQuery(
                $now, $this->clock
                ->now()->modify('+7 days')->format('Y-m-d'),
            ),
        );
        self::assertCount(7, $page->items);
        self::assertTrue($this->header($root)['ready']);
        self::assertSame((string) $ordinary->dateFrom, $this->header($root)['date_from']);
        self::assertSame((string) $ordinary->dateUntil, $this->header($root)['date_until']);
    }

    public function testRecoveryCannotPublishAnOldProviderSetAfterAnEarlierConsistentRead(): void
    {
        $root = $this->root('current-recovery');
        $entry = $this->event('current-event', FixedTimeDefinition::date('2026-11-01'));
        $this->attach($root, $entry);
        $this->losePreparation();
        $rule = (string) $this->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->s->internal($entry)],
        );
        $writer = function () use ($entry, $rule): string {
            (new CoreServices($this->s->connection, $this->clock))->resources()->entries->update(
                $this->s->owner,
                $entry,
                $this->s->version($entry),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 7),
                ),
            );

            return (string) $this->s->connection->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$rule]);
        };
        $gate = new class ($writer, $rule) extends AbstractLogger {
            public ?Connection $reader = null;
            public bool $raced = false;
            public bool $current = false;
            private bool $leased = false;

            public function __construct(private readonly Closure $writer, private readonly string $rule) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $sql = (string) ($context['sql'] ?? '');
                if (str_contains($sql, 'GET_LOCK(')) {
                    $this->leased = true;
                }
                if (!$this->leased || $this->raced
                    || !str_starts_with(
                        $sql,
                        'SELECT epoch,seal_key,maintenance FROM read_freshness',
                    )) {
                    return;
                }
                $this->raced = true;
                $reader = $this->reader ?? throw new LogicException('synthetic.reader_missing');
                $reader->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$this->rule]);
                $expected = ($this->writer)();
                $this->current = hash_equals(
                    $expected,
                    (string) $reader->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$this->rule]),
                );
            }
        };
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        $gate->reader = $connection;
        $isolation = $connection->getTransactionIsolation();
        try {
            $reader = (new CoreServices($connection, $this->clock))->collectionOccurrences(
                str_repeat('recovery-cursor-', 3),
            );
            // The first DTO linearizes before the concurrent authored write.
            self::assertCount(1, $reader->read(null, $root, $this->query())->items);
            self::assertTrue($gate->raced);
            self::assertNotFalse(
                $connection->fetchOne(
                    'SELECT metadata FROM cache_collection_read_metadata WHERE root_id=?',
                    [$this->s->internal($root)],
                ),
                'Recovery must publish current coverage after the concurrent supported provider change.',
            );
            self::assertTrue($this->header($root)['ready']);
            self::assertCount(7, $reader->read(null, $root, $this->query())->items);
            self::assertContains('calendify.recurrence', $this->header($root)['providers']);
            self::assertTrue($gate->current);
            self::assertSame($isolation, $connection->getTransactionIsolation());
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    public function testImportedRootMembershipAndRuleChangesKeepCandidateCoverageCurrent(): void
    {
        $source = InjectedServices::make(ImportSources::class, [$this->connection, $this->clock])->register(
            $this->s->owner,
            $this->s->publisher,
            'recovery-import',
            'synthetic.nodes:1',
        );
        $graphs = InjectedServices::make(
            ImportGraphs::class,
            [
                'connection' => $this->connection,
                'clock' => $this->clock,
                'workflow' => InjectedServices::make(
                    ImportGraphWorkflow::class,
                    [$this->connection, $this->s->types, $this->clock, 1000, 100000, InheritanceScope::SamePublisher],
                ),
            ],
        );
        $rootDraft = new PublicationDraft(
            $this->s->publisher, 'calendify.calendar', 'en', 'import-root', 'import-root',
            '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
        );
        $root = $graphs->apply(
            $this->s->owner,
            $source->id,
            '1',
            new ImportGraph(
                new ImportPublication('calendar', 'root', $rootDraft),
            ),
        );
        self::assertTrue($this->header($root->id)['ready']);
        foreach (
            [
                FixedTimeDefinition::date('2026-11-02')->repeating('DAILY', count: 3),
                FixedTimeDefinition::date('2026-11-05'),
            ] as $index => $time
        ) {
            $draft = new PublicationDraft(
                $this->s->publisher, 'calendify.event', 'en', 'import-event', 'import-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
            );
            $child = $graphs->apply(
                $this->s->owner,
                $source->id,
                (string) (2 + $index),
                new ImportGraph(
                    new ImportPublication('event', 'child', $draft),
                    [new ImportPlacement(new ExternalKey('calendar', 'root'))],
                ),
            );
            self::assertTrue($child->changed);
            self::assertTrue($this->header($root->id)['ready']);
            self::assertTrue(
                $this->core
                    ->preparationMaintenance()->execute(
                        MaintenanceAction::Check,
                        $root->id,
                        $this->query(),
                    )['candidate_ready'],
            );
            $this->assertCanonical($root->id);
        }
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->connection = SyntheticDatabase::withClassificationCache(
            $this->s->connection,
            ClassificationCacheMode::OnWrite,
        );
        $this->clock = new MockClock('2026-11-01T10:00:00Z');
        $this->core = new CoreServices($this->connection, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $this->s->connection->close();
    }
}
