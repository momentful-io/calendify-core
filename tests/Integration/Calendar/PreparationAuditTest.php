<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Console\FreshnessCommand;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

/** Effects, recovery, private coverage and resumable receipts over the real Core pipeline. */
final class PreparationAuditTest extends TestCase
{
    protected ReadPolicy $readPolicy;
    private PublicationScenario $scenario;
    private Identity $root;
    private Identity $event;

    public function testCheckOnlyReportsMissingPreparationWithoutAnyDmlAndRepairMakesTheSameCheckClean(): void
    {
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $result = $this->maintenance($connection)->execute(MaintenanceAction::Check, $this->root, $this->query());
            self::assertTrue($result['complete']);
            self::assertFalse($result['clean']);
            self::assertSame(0, $result['derived_units_written']);
            self::assertSame(1, $result['checked_rules']);
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => 1 === preg_match(
                            '/\A\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b/i',
                            $sql,
                        ),
                    ),
                ));
            self::assertFalse($this->maintenance()->status()['maintenance']);
            $repaired = $this->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query());
            self::assertTrue($repaired['clean']);
            self::assertSame(1, $repaired['derived_units_written']);
            self::assertTrue(
                $this
                    ->maintenance()->execute(MaintenanceAction::Check, $this->root, $this->query())['clean'],
            );
            self::assertSame(
                0,
                $this
                    ->maintenance()->execute(
                        MaintenanceAction::Repair,
                        $this->root,
                        $this->query(),
                    )['derived_units_written'],
            );
        } finally {
            $connection->close();
        }
    }

    private function maintenance(?Connection $connection = null): PreparationMaintenance
    {
        $configured = SyntheticDatabase::withClassificationCache(
            $connection ?? $this->scenario->connection,
            ClassificationCacheMode::OnWrite,
        );

        return InjectedServices::make(
            PreparationMaintenance::class,
            [
                $configured,
                $this->scenario->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                $this->readPolicy,
            ],
        );
    }

    private function query(): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08');
    }

    public function testSameCountGeneralTimeCorruptionIsDetectedWithoutWritesThenRebuiltThroughTheCanonicalEvaluator(
    ): void {
        $rule = $this->scenario->connection->fetchOne('SELECT id FROM time_rule');
        $this->scenario->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'replace',
            'replacement_shape' => 'date',
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-04',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $result = $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        self::assertTrue($result['clean']);
        self::assertSame(
            '2026-11-03',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        $this->scenario->connection->executeStatement(
            "UPDATE cache_occurrence SET start_date='2026-11-05',end_date='2026-11-06'",
        );
        $before = $this->scenario->connection->fetchAllAssociative('SELECT * FROM cache_occurrence');
        self::assertFalse(
            $this
                ->maintenance()->execute(MaintenanceAction::Check, $this->root, $this->query())['clean'],
        );
        self::assertSame($before, $this->scenario->connection->fetchAllAssociative('SELECT * FROM cache_occurrence'));
        self::assertTrue(
            $this
                ->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query())['clean'],
        );
        self::assertSame(
            '2026-11-03',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
    }

    private function reader(): CollectionOccurrences
    {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $this->scenario->connection,
                        $this->scenario->accounts->clock,
                        new RuleRegistry([new FixedRuleProvider()]),
                        'policies' => $this->readPolicy,
                    ],
                ),
                $this->scenario->types,
                new SignedReadCursor($this->scenario->accounts->clock, str_repeat('synthetic-preparation-audit-', 3)),
            ],
        );
    }

    public function testFailedMaintenanceRetainsItsBarrierAndSuccessfulRepairReopensTheRoot(): void
    {
        $original = $this->scenario->connection->fetchOne('SELECT parameters FROM time_rule');
        $this->scenario->connection->executeStatement(
            'UPDATE time_rule SET parameters=?',
            ['{"schema":"unavailable","data":{}}'],
        );
        try {
            $this->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query());
            self::fail('Invalid source cannot be declared repaired.');
        } catch (DomainException) {
            self::assertTrue($this->maintenance()->status()['maintenance']);
            self::assertSame('freshness.reconciliation_failed', $this->maintenance()->status()['last_failure_code']);
        }
        $this->scenario->connection->executeStatement('UPDATE time_rule SET parameters=?', [$original]);
        self::assertTrue(
            $this
                ->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query())['clean'],
        );
        self::assertFalse($this->maintenance()->status()['maintenance']);
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testOverlappingRootJobsAreRejectedAndTheConnectionLeaseIsReleasedAfterSuccess(): void
    {
        $lock = 'calendify:freshness:' . substr(
            hash('sha256', $this->scenario->connection->getDatabase() . ':' . $this->root),
            0,
            40,
        );
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT GET_LOCK(?,0)', [$lock]));
        $connection = SyntheticDatabase::connect();
        try {
            try {
                $this->maintenance($connection)->execute(MaintenanceAction::Check, $this->root, $this->query());
                self::fail('A concurrent root job must not be silently superseded.');
            } catch (DomainException $failure) {
                self::assertSame('freshness.operation_in_progress', $failure->getMessage());
            }
            $this->scenario->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            self::assertTrue(
                $this
                    ->maintenance($connection)->execute(
                        MaintenanceAction::Check,
                        $this->root,
                        $this->query(),
                    )['complete'],
            );
            self::assertTrue(
                $this
                    ->maintenance()->execute(MaintenanceAction::Check, $this->root, $this->query())['complete'],
            );
        } finally {
            $this->scenario->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            $connection->close();
        }
    }

    public function testBoundedRootSweepResumesWithoutClaimingAnIncompleteSweepIsCleanCoverage(): void
    {
        $this->scenario->calendar('other-root');
        $after = null;
        $count = 0;
        do {
            $result = $this->maintenance()->sweep(MaintenanceAction::Repair, $this->query(), 1, $after);
            $count += $result['completed_roots'];
            self::assertTrue($result['clean']);
            if (null !== $result['next']) {
                self::assertFalse($result['complete']);
            }
            $after = null === $result['next'] ? null : Identity::fromString($result['next']);
        } while (null !== $after);
        self::assertTrue($result['complete']);
        self::assertSame(2, $count);
    }

    public function testCliReturnsFailureForADiscrepancyAndSuccessfulRepairHasExplicitEffects(): void
    {
        $command = new CommandTester(new FreshnessCommand($this->maintenance(), new NullLogger()));
        $arguments = ['value' => (string) $this->root, '--from' => '2026-11-01', '--until' => '2026-11-08'];
        self::assertSame(1, $command->execute(['operation' => 'check'] + $arguments));
        self::assertSame(
            'discrepancy',
            json_decode($command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['status'],
        );
        self::assertSame(0, $command->execute(['operation' => 'repair'] + $arguments));
        self::assertSame('repaired', json_decode($command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['status']);
        self::assertSame(0, $command->execute(['operation' => 'verify'] + $arguments));
    }

    public function testVerifyOnReadUsesCanonicalSourceAndOnlyExplicitRepairChangesDerivedRows(): void
    {
        $this->scenario->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $this->scenario->connection->fetchOne('SELECT id FROM time_rule'),
            'original_key' => 'unit',
            'action' => 'replace',
            'replacement_shape' => 'date',
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-04',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query());
        $this->scenario->connection->executeStatement(
            "UPDATE cache_occurrence SET start_date='2026-11-05',end_date='2026-11-06'",
        );
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        self::assertSame(
            '2026-11-03',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        self::assertSame(
            '2026-11-05',
            $this->scenario->connection->fetchOne('SELECT start_date FROM cache_occurrence'),
            'The read leaves corrupt derived rows untouched.',
        );
        self::assertTrue(
            $this
                ->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query())['clean'],
        );
        self::assertSame(
            '2026-11-03',
            $this->scenario->connection->fetchOne('SELECT start_date FROM cache_occurrence'),
        );
    }

    public function testSupportedMembershipChangeRejectsAStaleMaintenanceFillAndRequiresSuccessfulRetry(): void
    {
        $other = $this->scenario->event('concurrent-audit-member')->id;
        $changed = false;
        // The trailing space excludes the earlier nonlocking revision reads;
        // the lock suffix is dialect-specific (MySQL rewrites it to FOR SHARE).
        $gate = new InstallationQueryGate(function () use ($other, &$changed): void {
            InjectedServices::make(
                Memberships::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($this->root, $other),
                $this->scenario->version($this->root),
            );
            $changed = true;
        }, 'SELECT read_revision FROM collection WHERE id=? ');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            try {
                $this->maintenance($connection)->execute(MaintenanceAction::Repair, $this->root, $this->query());
                self::fail('A stale scope must not become successful prepared state.');
            } catch (DomainException $failure) {
                self::assertTrue($changed);
                self::assertSame('freshness.publication_busy', $failure->getMessage());
            }
            self::assertTrue($this->maintenance()->status()['maintenance']);
            self::assertSame(
                0,
                (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'),
            );
        } finally {
            $connection->close();
        }
        $result = $this->maintenance()->execute(MaintenanceAction::Repair, $this->root, $this->query());
        self::assertTrue($result['clean']);
        self::assertSame(2, $result['checked_rules']);
        self::assertFalse($this->maintenance()->status()['maintenance']);
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->scenario = new PublicationScenario();
        $this->root = $this->scenario->calendar()->id;
        $this->event = $this->scenario->event()->id;
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($this->root, $this->event),
            $this->scenario->version($this->root),
        );
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
