<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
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
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/** Actual complete second-connection read during scoped CLI verification, not compatible-lock SQL alone. */
final class ScopedPreparationConcurrencyTest extends TestCase
{
    private PublicationScenario $scenario;
    private Identity $first;
    private Identity $second;
    private Identity $event;

    public function testUnchangedScopedReconciliationAllowsAnotherRootToReadItsSharedEvent(): void
    {
        $read = false;
        $recording = new QueryRecording();
        $gate = new InstallationQueryGate(function () use (&$read): void {
            $page = $this->reader($this->scenario->connection)->read(null, $this->second, $this->query());
            self::assertCount(1, $page->items);
            self::assertSame((string) $this->event, (string) $page->items[0]->target->publication);
            self::assertSame('2026-11-01', $page->items[0]->time->startDate);
            $read = true;
        }, 'SELECT id,public_uuid,content_id,provider_key');
        $logger = new class ($gate, $recording) extends AbstractLogger {
            public function __construct(
                private readonly InstallationQueryGate $gate,
                private readonly QueryRecording $recording,
            ) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->recording->log($level, $message, $context);
                $this->gate->log($level, $message, $context);
            }
        };
        $connection = SyntheticDatabase::connect(queryGate: $logger);
        try {
            $maintenance = InjectedServices::make(
                PreparationMaintenance::class,
                [$connection, $this->scenario->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
            );
            self::assertSame(
                'rebuilt',
                $maintenance->execute(MaintenanceAction::Rebuild, $this->first, $this->query())['status'],
            );
            self::assertTrue($read, 'Root B must complete while root A retains its actual verification transaction.');
            self::assertFalse($maintenance->status()['maintenance']);
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_starts_with($sql, 'UPDATE time_rule'),
                    ),
                ));
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_starts_with(
                            $sql,
                            'DELETE FROM cache_collection_read_metadata',
                        ),
                    ),
                ));
            self::assertCount(
                1,
                $this
                    ->reader($this->scenario->connection)->read(null, $this->first, $this->query())->items,
            );
        } finally {
            $connection->close();
        }
    }

    private function reader(Connection $connection): CollectionOccurrences
    {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [$connection, $this->scenario->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
                ),
                $this->scenario->types,
                new SignedReadCursor($this->scenario->accounts->clock, str_repeat('synthetic-scoped-maintenance-', 3)),
            ],
        );
    }

    private function query(): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08');
    }

    public function testCacheLossReadDoesNotWriteMetadataOrAuthoritativeValidationTickets(): void
    {
        $ticket = $this->scenario->connection->fetchOne('SELECT read_guard FROM time_rule');
        $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $page = $this->reader($connection)->read(null, $this->first, $this->query());
            self::assertCount(1, $page->items);
            self::assertSame((string) $this->event, (string) $page->items[0]->target->publication);
            self::assertSame($ticket, $this->scenario->connection->fetchOne('SELECT read_guard FROM time_rule'));
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => str_starts_with($sql, 'UPDATE time_rule'),
                    ),
                ));
            self::assertSame(
                0,
                (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'),
            );
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => 1 === preg_match(
                            '/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i',
                            $sql,
                        ),
                    ),
                ));
        } finally {
            $connection->close();
        }
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->first = $this->scenario->calendar('first')->id;
        $this->second = $this->scenario->calendar('second')->id;
        $this->event = $this->scenario->event()->id;
        $memberships = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        foreach ([$this->first, $this->second] as $root) {
            $memberships->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($root, $this->event),
                $this->scenario->version($root),
            );
        }
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
