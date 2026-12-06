<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Operations\Setup\TimeDataUpgrade;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

/** Actual existing upgrade/assurance operations over invented pre-policy source footprints. */
final class CollectionPeriodMaintenanceTest extends TestCase
{
    private PublicationScenario $scenario;
    private CalendifyApi $api;
    private Identity $schedule;
    private Identity $session;

    public function testExistingRepairPreservesSourceAndCheckRemainsReadOnly(): void
    {
        $source = $this->source();
        $connection = $this->scenario->connection;
        // Derived period loss is a current maintenance input, independent of development upgrades.
        $connection->executeStatement(
            'UPDATE collection SET derived_period_complete=0,derived_date_from=NULL,derived_date_until=NULL,
            derived_start_utc=NULL,derived_end_utc=NULL,derived_time_version=NULL WHERE id=?',
            [$this->scenario->internal($this->schedule)],
        );
        self::assertSame($source, $this->source());
        $flags = $connection->fetchAssociative(
            'SELECT resolve_relative_from_context,derive_period_from_members FROM collection WHERE id=?',
            [$this->scenario->internal($this->schedule)],
        );
        self::assertNotFalse($flags);
        self::assertSame(1, (int) $flags['resolve_relative_from_context']);
        self::assertSame(1, (int) $flags['derive_period_from_members']);
        self::assertFalse($this->api->find(null, $this->schedule)?->period?->complete);
        // The audit window excludes the session: period metadata still covers its whole source.
        $query = new OccurrenceQuery('2026-01-01', '2026-01-02');
        $maintenance = InjectedServices::make(
            PreparationMaintenance::class,
            [$connection, $this->scenario->accounts->clock, RuleRegistry::builtins()],
        );
        self::assertSame(
            'repaired',
            $maintenance->execute(MaintenanceAction::Repair, $this->schedule, $query)['status'],
        );
        $period = $this->api->find(null, $this->schedule)?->period;
        self::assertNotNull($period);
        self::assertTrue($period->complete);
        self::assertSame('2026-11-01 09:00:00.000000', $period->startUtc);
        self::assertSame('2026-11-01 10:00:00.000000', $period->endUtc);
        // This rebuild-only fixture prepares classification explicitly before isolating period corruption.
        $maintenance->execute(MaintenanceAction::Rebuild, $this->schedule, $query);
        $connection->executeStatement(
            'UPDATE collection SET derived_start_utc=? WHERE id=?',
            ['2026-10-01 09:00:00.000000', $this->scenario->internal($this->schedule)],
        );
        $before = $connection->fetchAssociative(
            'SELECT * FROM collection WHERE id=?',
            [$this->scenario->internal($this->schedule)],
        );
        $recording = new QueryRecording();
        $reader = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $check = InjectedServices::make(
                PreparationMaintenance::class,
                [$reader, $this->scenario->accounts->clock, RuleRegistry::builtins()],
            )->execute(MaintenanceAction::Check, $this->schedule, $query);
            self::assertSame('discrepancy', $check['status']);
            self::assertSame(1, $check['discrepancies_found']);
            self::assertSame(0, $check['derived_units_written']);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b/i',
                    $sql,
                );
            }
        } finally {
            $reader->close();
        }
        self::assertSame(
            $before,
            $connection->fetchAssociative(
                'SELECT * FROM collection WHERE id=?',
                [$this->scenario->internal($this->schedule)],
            ),
        );
        self::assertSame(
            'repaired',
            $maintenance->execute(MaintenanceAction::Repair, $this->schedule, $query)['status'],
        );
        self::assertSame(
            'verified',
            $maintenance->execute(MaintenanceAction::Check, $this->schedule, $query)['status'],
        );
        self::assertSame($source, $this->source());
        self::assertNull($this->api->find(null, $this->session));
    }

    /** @return array<string,mixed> Authoritative fields only; no derived period metadata. */
    private function source(): array
    {
        $connection = $this->scenario->connection;

        return [
            'publications' => $connection->fetchAllAssociative('SELECT * FROM publication ORDER BY id'),
            'collections' => $connection->fetchAllAssociative(
                'SELECT id,settings,context_content_id,read_revision FROM collection ORDER BY id',
            ),
            'contents' => $connection->fetchAllAssociative('SELECT * FROM content ORDER BY id'),
            'memberships' => $connection->fetchAllAssociative('SELECT * FROM collection_item ORDER BY id'),
            'rules' => $connection->fetchAllAssociative('SELECT * FROM time_rule ORDER BY id'),
        ];
    }

    public function testTimeDataRebaseRefreshesTheAggregateBeforeServingReopens(): void
    {
        $connection = $this->scenario->connection;
        $authored = $connection->fetchAllAssociative(
            'SELECT id,public_uuid,local_start,local_end,timezone,parameters FROM time_rule ORDER BY id',
        );
        $connection->executeStatement(
            'UPDATE core_installation SET time_data_version=? WHERE id=1',
            ['synthetic-earlier-period-time-data'],
        );
        $connection->executeStatement(
            'UPDATE time_rule SET start_utc=?,end_utc=? WHERE content_id=?',
            ['2026-11-01 08:00:00.000000', '2026-11-01 09:00:00.000000', $this->scenario->internal($this->session)],
        );
        $upgrade = InjectedServices::make(
            TimeDataUpgrade::class,
            [$connection, $this->scenario->accounts->clock, RuleRegistry::builtins()],
        );
        self::assertFalse($upgrade->start()['complete']);
        self::assertFalse($upgrade->advance(1)['complete']);
        try {
            $this->api->find(null, $this->schedule);
            self::fail('Serving must remain blocked during the time-data transition.');
        } catch (DomainException $failure) {
            self::assertSame('installation.incompatible_or_maintenance', $failure->getMessage());
        }
        self::assertTrue($upgrade->advance(1)['complete']);
        $period = $this->api->find(null, $this->schedule)?->period;
        self::assertNotNull($period);
        self::assertTrue($period->complete);
        self::assertSame('2026-11-01 09:00:00.000000', $period->startUtc);
        self::assertSame('2026-11-01 10:00:00.000000', $period->endUtc);
        self::assertSame(
            $authored,
            $connection->fetchAllAssociative(
                'SELECT id,public_uuid,local_start,local_end,timezone,parameters FROM time_rule ORDER BY id',
            ),
        );
    }

    public function testImportedTimeMovesRefreshAnEnabledPeriodAndUnchangedReplayKeepsItsMetadata(): void
    {
        $s = $this->scenario;
        $calendar = $s->calendar('import-period');
        // Valid generic operator configuration: runtime follows the persisted collection policy.
        $s->connection->update('collection', ['derive_period_from_members' => 1], ['id' => $s->internal($calendar->id)],
        );
        $imports = (new ImportServices())->create(
            $s->connection,
            $s->accounts->clock,
            [new CalendarType(), new EventType()],
        );
        $source = $imports->sources->register($s->owner, $s->publisher, 'period-import', 'synthetic.nodes:1');
        $item = fn(string $date): ImportPublication => new ImportPublication(
            'event', 'period-event', new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Imported period event',
                'imported-period-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date($date),
            ),
        );
        $first = $imports->items->apply($s->owner, $source->id, $source->version, $item('2026-11-05'));
        $this->api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $first->id),
            '1',
        );
        $before = $s->connection->fetchAssociative('SELECT * FROM collection WHERE id=?', [$s->internal($calendar->id)],
        );
        $series = $this->api->find($s->owner, $first->id)?->rules[0]['id'];
        $same = $imports->items->apply($s->owner, $source->id, $first->sourceVersion, $item('2026-11-05'));
        self::assertFalse($same->changed);
        self::assertSame(
            $before,
            $s->connection->fetchAssociative('SELECT * FROM collection WHERE id=?', [$s->internal($calendar->id)]),
        );
        $moved = $imports->items->apply($s->owner, $source->id, $same->sourceVersion, $item('2026-11-09'));
        self::assertTrue($moved->changed);
        self::assertEquals($first->id, $moved->id);
        self::assertSame($series, $this->api->find($s->owner, $first->id)?->rules[0]['id']);
        $period = $this->api->find(null, $calendar->id)?->period;
        self::assertNotNull($period);
        self::assertTrue($period->complete);
        self::assertSame('2026-11-09', $period->dateFrom);
        self::assertSame('2026-11-10', $period->dateUntil);
        self::assertNull($period->startUtc);
    }

    public function testConcurrentSiblingTimeEditsPublishBothFinalBounds(): void
    {
        $s = $this->scenario;
        $second = $this->api->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.session',
                'en',
                'Concurrent sibling',
                'concurrent-period-sibling',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T08:00:00', '2026-11-01T09:00:00', 'Europe/Berlin'),
                context: $this->schedule,
                contextVersion: '2',
            ),
        )->id;
        $changes = [[$this->session, '07:00:00', '08:00:00'], [$second, '13:00:00', '14:00:00']];
        $workers = [];
        $directory = sys_get_temp_dir() . '/calendify-period-race-' . bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        foreach ($changes as $index => [$id, $from, $until]) {
            $view = $this->api->find($s->owner, $id);
            self::assertNotNull($view);
            $series = Identity::fromString((string) $view->rules[0]['id']);
            $workers[] = static function () use ($s, $id, $series, $from, $until, $directory, $index): string {
                $gate = new InstallationQueryGate(static function () use ($directory, $index): void {
                    file_put_contents($directory . '/ready-' . $index, 'ready');
                    $deadline = hrtime(true) + 5000000000;
                    while (true) {
                        clearstatcache();
                        if (is_file($directory . '/ready-' . (1 - $index))) {
                            return;
                        }
                        if (hrtime(true) > $deadline) {
                            throw new RuntimeException('synthetic.period_write_barrier_timeout');
                        }
                        usleep(1000);
                    }
                    // Source revisions now serialize sibling edits before leaf locks.
                    // Both workers must enter before that shared-source prelock; a
                    // barrier after leaf admission would wait on the other waiter.
                }, 'SELECT DISTINCT collection_id FROM collection_item WHERE child_id=? ORDER BY collection_id');
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    return (new CoreFactory($connection, $s->accounts->clock))->resources()->entries->update(
                        $s->owner,
                        $id,
                        '1',
                        EntryPatch::in('en')->withFixedTime(
                            FixedTimeDefinition::zoned('2026-11-01T' . $from, '2026-11-01T' . $until, 'Europe/Berlin'),
                            series: $series,
                        ),
                    )->version;
                } finally {
                    $connection->close();
                }
            };
        }
        $s->connection->close();
        try {
            self::assertSame(['2', '2'], ParallelWorkers::run($workers));
        } finally {
            foreach (new FilesystemIterator($directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($directory);
        }
        $reader = SyntheticDatabase::connect();
        try {
            $period = (new CoreFactory($reader, $s->accounts->clock))
                ->resources()->find(null, $this->schedule)?->period;
            self::assertNotNull($period);
            self::assertTrue($period->complete);
            self::assertSame('2026-11-01 06:00:00.000000', $period->startUtc);
            self::assertSame('2026-11-01 13:00:00.000000', $period->endUtc);
        } finally {
            $reader->close();
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->api = (new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock))->resources();
        $event = $this->scenario->event('period-maintenance-event');
        $this->schedule = $this->api->collections->create(
            $this->scenario->owner,
            new PublicationDraft(
                $this->scenario->publisher,
                'calendify.schedule',
                'en',
                'Existing period schedule',
                'existing-period-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: $event->version,
            ),
        )->id;
        $this->session = $this->api->entries->create(
            $this->scenario->owner,
            new PublicationDraft(
                $this->scenario->publisher,
                'calendify.session',
                'en',
                'Existing private session',
                'existing-period-session',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'Europe/Berlin'),
                context: $this->schedule,
                contextVersion: '1',
            ),
        )->id;
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
