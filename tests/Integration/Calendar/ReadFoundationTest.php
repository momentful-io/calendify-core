<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class ReadFoundationTest extends TestCase
{
    protected ReadPolicy $readPolicy;

    public function testSourceColdWarmTextAndTimeEditsMatchCanonicalDocuments(): void
    {
        $s = new PublicationScenario();
        try {
            $root = $s->calendar()->id;
            $event = $s->event()->id;
            $this->attach($s, $root, $event);
            $first = $this->reader($s)->read(null, $root, $this->query());
            self::assertCount(1, $first->items);
            self::assertEquals($this->reader($s, true)->read(null, $root, $this->query())->items, $first->items);
            $before = $this->facts($s);
            $edits = InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types]);
            $edits->update($s->owner, $event, $s->version($event), EntryPatch::in('en')->withTitle('Updated display'));
            self::assertSame($before, $this->facts($s));
            self::assertSame(
                'Updated display',
                $this
                    ->reader($s)->read(null, $root, $this->query())->items[0]->publication->title,
            );
            $series = Identity::fromBytes((string) $s->connection->fetchOne('SELECT public_uuid FROM time_rule'));
            $edits->update(
                $s->owner,
                $event,
                $s->version($event),
                EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-04'), series: $series),
            );
            self::assertSame(
                '2026-11-04',
                $this
                    ->reader($s)->read(null, $root, $this->query())->items[0]->time->startDate,
            );
            $s->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
            self::assertEquals(
                $this
                    ->reader($s, true)->read(null, $root, $this->query())->items,
                $this
                    ->reader($s)->read(null, $root, $this->query())->items,
            );
        } finally {
            $s->connection->close();
        }
    }

    private function attach(PublicationScenario $s, Identity $root, Identity $event): void
    {
        InjectedServices::make(Memberships::class, [$s->connection, $s->accounts->clock, $s->types])->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($root, $event),
            $s->version($root),
        );
    }

    private function reader(
        PublicationScenario $s,
        bool $reference = false,
        ?Connection $connection = null,
    ): CollectionOccurrences {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $connection ?? $s->connection,
                        $s->accounts->clock,
                        new RuleRegistry([new FixedRuleProvider()]),
                        'prepareFixed' => !$reference,
                        'policies' => $this->readPolicy,
                    ],
                ),
                $s->types,
                new SignedReadCursor($s->accounts->clock, str_repeat('synthetic-read-foundation-', 4)),
            ],
        );
    }

    private function query(?string $after = null, int $size = 15): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $size, after: $after);
    }

    /** @return array<string,mixed>|false
     * @phpstan-impure Reads mutable SQL cache state after actual Core operations.
     */
    private function facts(PublicationScenario $scenario): array|false
    {
        return $scenario->connection->fetchAssociative(
            'SELECT source_revision,metadata,seal FROM cache_collection_read_metadata ORDER BY root_id LIMIT 1',
        );
    }

    public function testSourceRulesAreSharedAcrossCallersCalendarsAndScopedMaintenance(): void
    {
        $s = new PublicationScenario();
        try {
            $one = $s->calendar('one')->id;
            $two = $s->calendar('two')->id;
            $event = $s->event()->id;
            $this->attach($s, $one, $event);
            $this->attach($s, $two, $event);
            $this->reader($s)->read(null, $one, $this->query());
            $before = $this->facts($s);
            $this->reader($s)->read($s->owner, $two, $this->query());
            self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
            self::assertSame($before, $this->facts($s));
            $maintenance = InjectedServices::make(
                PreparationMaintenance::class,
                [$s->connection, $s->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
            );
            $maintenance->execute(MaintenanceAction::Rebuild, $one, $this->query());
            $maintenance->execute(MaintenanceAction::Rebuild, $two, $this->query());
            self::assertSame(2, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
            $prepared = $this->facts($s);
            self::assertIsArray($prepared);
            $this->reader($s)->read($s->owner, $two, $this->query());
            self::assertSame($prepared, $this->facts($s));
            self::assertCount(1, $this->reader($s)->read(null, $one, $this->query())->items);
            self::assertFalse($maintenance->status()['maintenance']);
        } finally {
            $s->connection->close();
        }
    }

    public function testRawAtomicTimeEditDuringHydrationKeepsTheViewAndAppearsOnTheNextRead(): void
    {
        $scenario = new PublicationScenario();
        $connection = null;
        try {
            $root = $scenario->calendar()->id;
            $one = $scenario->event('first')->id;
            $two = $scenario->event('second')->id;
            $this->attach($scenario, $root, $one);
            $this->attach($scenario, $root, $two);
            $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
            $before = $this->reader($scenario)->read(null, $root, $this->query());
            $scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
            $changed = false;
            $gate = new InstallationQueryGate(static function () use ($scenario, &$changed): void {
                $scenario->connection->transactional(static function () use ($scenario): void {
                    $scenario->connection->executeStatement(
                        "UPDATE time_rule SET start_date='2026-11-04',end_date='2026-11-05'",
                    );
                });
                $changed = true;
            }, 'SELECT publication_id,locale,title,summary,body FROM publication_text');
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $first = $this->reader($scenario, connection: $connection)->read(null, $root, $this->query());
            self::assertTrue($changed, 'The raw source mutation must commit during hydration.');
            self::assertSame(['2026-11-01', '2026-11-01'],
                array_map(static fn($item): ?string => $item->time->startDate, $first->items));
            self::assertEquals($before->items, $first->items);
            self::assertFalse($connection->isTransactionActive());
            $actual = $this->reader($scenario, connection: $connection)->read(null, $root, $this->query());
            self::assertCount(2, $actual->items);
            self::assertSame(['2026-11-04', '2026-11-04'],
                array_map(static fn($item): ?string => $item->time->startDate, $actual->items));
            self::assertEquals(
                $this
                    ->reader($scenario, true)->read(null, $root, $this->query())->items,
                $actual->items,
            );
        } finally {
            $connection?->close();
            $scenario->connection->close();
        }
    }

    public function testMigrationRetiresCopiesAndSameAccountReadersCanOverlap(): void
    {
        $scenario = new PublicationScenario();
        $second = SyntheticDatabase::connect();
        try {
            SyntheticDatabase::assertMigrations($scenario->connection);
            self::assertSame(
                0,
                (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'),
            );
            $second->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
            $scenario->connection->beginTransaction();
            $first = InjectedServices::make(CurrentAccount::class, [$scenario->connection])->read($scenario->owner);
            $second->beginTransaction();
            $other = InjectedServices::make(CurrentAccount::class, [$second])->read($scenario->owner);
            self::assertSame($first['id'], $other['id']);
            $second->commit();
            $scenario->connection->commit();
        } finally {
            if ($second->isTransactionActive()) {
                $second->rollBack();
            }
            if ($scenario->connection->isTransactionActive()) {
                $scenario->connection->rollBack();
            }
            $second->close();
            $scenario->connection->close();
        }
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
    }
}
