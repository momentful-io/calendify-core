<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Operations\Console\TimeDataCommand;
use Calendify\Core\Module\Operations\Setup\TimeDataUpgrade;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

/** Real durable recovery operations. The environment tag/stale bounds are synthetic here;
 * a package-level time-zone transition needs its own runtime rehearsal.
 */
final class TimeDataUpgradeTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testBatchesResumeAcrossConnectionsAndRebaseOnlyDerivedBoundsFromUnchangedLocalSource(): void
    {
        $root = $this->scenario->calendar()->id;
        $first = $this->zoned('first');
        $this->zoned('second');
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($root, $first),
            $this->scenario->version($root),
        );
        $authored = $this->source();
        $this->outdated();
        $this->scenario->connection->executeStatement(
            "UPDATE time_rule SET start_utc='2026-11-01 11:00:00',end_utc='2026-11-01 12:00:00'",
        );
        self::assertFalse($this->upgrade()->start()['complete']);
        $partial = $this->upgrade()->advance(1);
        self::assertFalse($partial['complete']);
        self::assertSame(1, $partial['checked_rules']);
        $this->denied(
            fn() => InjectedServices::make(InstallationGuard::class, [$this->scenario->connection])->checkTemporal(),
            'installation.incompatible_or_maintenance',
        );
        $connection = SyntheticDatabase::connect();
        try {
            self::assertSame($partial['after_rule'], $this->upgrade($connection)->start()['after_rule']);
            $complete = $this->upgrade($connection)->advance(1);
            self::assertTrue($complete['complete']);
            self::assertSame(2, $complete['checked_rules']);
            self::assertSame(2, $complete['changed_rules']);
            self::assertSame($complete, $this->upgrade($connection)->advance());
        } finally {
            $connection->close();
        }
        self::assertSame($authored, $this->source());
        self::assertSame(['2026-11-01 12:00:00.000000', '2026-11-01 12:00:00.000000'],
            $this->scenario->connection->fetchFirstColumn('SELECT start_utc FROM time_rule ORDER BY id'));
        $reader = InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $this->scenario->connection,
                        $this->scenario->accounts->clock,
                        new RuleRegistry([new FixedRuleProvider()]),
                    ],
                ),
                $this->scenario->types,
                new SignedReadCursor($this->scenario->accounts->clock, str_repeat('invented-upgrade-key', 4)),
            ],
        );
        self::assertCount(1, $reader->read(null, $root, new OccurrenceQuery('2026-11-01', '2026-11-02'))->items);
    }

    private function zoned(string $slug): Identity
    {
        $event = $this->scenario->event($slug)->id;
        $series = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->scenario->internal($event)],
            ),
        );
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $event,
            $this->scenario->version($event),
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::zoned('2026-11-01T12:00:00', '2026-11-01T13:00:00', 'Europe/Lisbon'),
                series: $series,
            ),
        );

        return $event;
    }

    /** @return list<array<string,mixed>> */
    private function source(): array
    {
        return $this->scenario->connection->fetchAllAssociative(
            'SELECT id,content_id,public_uuid,local_start,local_end,timezone,fold_policy,end_fold_policy,duration_mode FROM time_rule ORDER BY id',
        );
    }

    private function outdated(): void
    {
        $this->scenario->connection->executeStatement(
            "UPDATE core_installation SET time_data_version='invented-previous-environment'",
        );
    }

    private function upgrade(?Connection $connection = null): TimeDataUpgrade
    {
        return InjectedServices::make(
            TimeDataUpgrade::class,
            [
                $connection ?? $this->scenario->connection,
                $this->scenario->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
            ],
        );
    }

    private function denied(Closure $operation, ?string $code = null): void
    {
        try {
            $operation();
            self::fail('The unsafe transition must refuse.');
        } catch (DomainException|InvalidArgumentException $failure) {
            if (null !== $code) {
                self::assertSame($code, $failure->getMessage());
            }
        }
    }

    public function testFailedBatchRollsBackItsChangesAndKeepsTheLastCommittedCursorUntilSourceIsRepaired(): void
    {
        $this->zoned('first');
        $this->zoned('second');
        $this->outdated();
        $this->upgrade()->start();
        $partial = $this->upgrade()->advance(1);
        $last = $this->scenario->connection->fetchOne('SELECT MAX(id) FROM time_rule');
        $this->scenario->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"unavailable","data":{}}'],
            ['id' => $last],
        );
        $before = $this->scenario->connection->fetchAllAssociative('SELECT * FROM time_rule ORDER BY id');
        $this->denied(fn() => $this->upgrade()->advance(1));
        $failed = $this->upgrade()->status();
        self::assertTrue($failed['maintenance']);
        self::assertSame($partial['after_rule'], $failed['after_rule']);
        self::assertSame('time.upgrade_failed', $failed['last_failure_code']);
        self::assertSame(
            $before,
            $this->scenario->connection->fetchAllAssociative('SELECT * FROM time_rule ORDER BY id'),
        );
        $this->scenario->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"urn:calendify:payload:time-fixed:1","data":{}}'],
            ['id' => $last],
        );
        self::assertTrue($this->upgrade()->advance(1)['complete']);
    }

    public function testUnknownProviderWithStoredNativeBoundsCannotBeSilentlyReinterpreted(): void
    {
        $this->zoned('custom');
        $this->scenario->connection->executeStatement("UPDATE time_rule SET provider_key='custom.unavailable'");
        $this->outdated();
        $this->upgrade()->start();
        $this->denied(fn() => $this->upgrade()->advance(), 'time.provider_upgrade_unavailable');
        self::assertTrue($this->upgrade()->status()['maintenance']);
        self::assertSame(0, $this->upgrade()->status()['checked_rules']);
        self::assertSame('time.provider_upgrade_unavailable', $this->upgrade()->status()['last_failure_code']);
    }

    public function testUnrelatedMaintenanceAndConcurrentJobsCannotBeClaimedOrCleared(): void
    {
        $this->scenario->connection->executeStatement('UPDATE core_installation SET maintenance=1');
        $this->denied(fn() => $this->upgrade()->start(), 'time.unrelated_maintenance');
        self::assertTrue($this->upgrade()->status()['maintenance']);
        $key = 'calendify:time-data:' . substr(
            hash('sha256', (string) $this->scenario->connection->getDatabase()),
            0,
            40,
        );
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT GET_LOCK(?,0)', [$key]));
        $connection = SyntheticDatabase::connect();
        try {
            $this->denied(fn() => $this->upgrade($connection)->start(), 'time.upgrade_in_progress');
        } finally {
            $this->scenario->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            $connection->close();
        }
    }

    public function testChangedTargetRequiresExplicitRestartFromTheBeginning(): void
    {
        $this->zoned('first');
        $this->zoned('second');
        $this->outdated();
        $this->upgrade()->start();
        self::assertFalse($this->upgrade()->advance(1)['complete']);
        $this->scenario->connection->executeStatement(
            "UPDATE core_installation SET time_upgrade_target='invented-other-target'",
        );
        $this->denied(fn() => $this->upgrade()->advance(1), 'time.upgrade_target_changed');
        $restart = $this->upgrade()->start(true);
        self::assertSame('0', $restart['after_rule']);
        self::assertSame(0, $restart['checked_rules']);
        self::assertTrue($this->upgrade()->advance()['complete']);
    }

    public function testCliDistinguishesPendingFromCompleteAndNeverPrintsInvalidSource(): void
    {
        $this->scenario->event();
        $this->outdated();
        $command = new CommandTester(new TimeDataCommand($this->upgrade(), new NullLogger()));
        self::assertSame(1, $command->execute(['operation' => 'start']));
        self::assertFalse(json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['complete']);
        self::assertSame(0, $command->execute(['operation' => 'resume', '--limit' => '1']));
        self::assertTrue(json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['complete']);
        self::assertSame(2, $command->execute(['operation' => 'resume', '--limit' => '501']));
        self::assertSame('{"code":"time_data.invalid_input"}', trim($command->getDisplay()));
        self::assertSame(
            (new TimeDataVersion())->current(),
            InjectedServices::make(InstallationGuard::class, [$this->scenario->connection])->checkTemporal(),
        );
    }

    public function testCliClassifiesMalformedStoredPayloadAsFailedMaintenanceWithoutPrintingIt(): void
    {
        $this->scenario->event();
        $this->outdated();
        $this->scenario->connection->executeStatement(
            'UPDATE time_rule SET parameters=?',
            ['{"schema":"invented-secret-marker","data":{}}'],
        );
        $command = new CommandTester(new TimeDataCommand($this->upgrade(), new NullLogger()));
        self::assertSame(1, $command->execute(['operation' => 'start']));
        self::assertSame(1, $command->execute(['operation' => 'resume']));
        self::assertSame(['code' => 'time.upgrade_failed', 'complete' => false],
            json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('invented-secret-marker', $command->getDisplay());
        self::assertTrue($this->upgrade()->status()['maintenance']);
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
