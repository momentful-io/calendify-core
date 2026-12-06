<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

final class ReadSnapshotReliabilityTest extends TestCase
{
    public function testAutocommitSelectsObserveACommitWithoutRetryingTheWholeRead(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $s = new PublicationScenario();
        $connection = null;
        try {
            $factory = new CoreServices($s->connection, $s->accounts->clock);
            $api = $factory->resources();
            $event = $s->event();
            $root = $s->calendar();
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($root->id, $event->id),
                $s->version($root->id),
            );
            $query = new OccurrenceQuery('2026-11-01', '2026-11-10');
            $factory->preparationMaintenance()->execute(MaintenanceAction::Rebuild, $root->id, $query);
            $rule = (string) $s->connection->fetchOne(
                'SELECT id FROM time_rule WHERE content_id=?',
                [$s->internal($event->id)],
            );
            $writer = function (int $attempt) use ($api, $s, $event, $rule): string {
                $api->entries->update(
                    $s->owner,
                    $event->id,
                    $s->version($event->id),
                    EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-0' . ($attempt + 1))),
                );

                return (string) $s->connection->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$rule]);
            };
            $gate = new class ($writer, $rule) extends AbstractLogger {
                public ?Connection $reader = null;
                public bool $enabled = false;
                public int $attempts = 0;
                /** @var list<bool> */
                public array $snapshotCurrent = [];

                public function __construct(private readonly Closure $writer, private readonly string $rule) {}

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    if (!$this->enabled) {
                        return;
                    }
                    if (!str_starts_with(
                        (string) ($context['sql'] ?? ''),
                        'SELECT epoch,seal_key,maintenance FROM read_freshness',
                    )) {
                        return;
                    }
                    $this->enabled = false;
                    ++$this->attempts;
                    $reader = $this->reader ?? throw new LogicException('synthetic.reader_missing');
                    // Two ordinary SELECTs around an actual Core write observe its committed guard.
                    TestCase::assertFalse($reader->isTransactionActive());
                    $reader->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$this->rule]);
                    $current = ($this->writer)($this->attempts);
                    $observed = (string) $reader->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$this->rule],
                    );
                    $this->snapshotCurrent[] = hash_equals($current, $observed);
                    // One intended interleaving in the requested read. Optional
                    // after-read preparation is a separate transaction/case.
                    $this->enabled = false;
                }
            };
            $connection = SyntheticDatabase::connect(
                queryGate: $gate,
                classificationCache: ClassificationCacheMode::OnWrite,
            );
            $gate->reader = $connection;
            $sessionIsolation = $connection->getTransactionIsolation();
            $reader = (new CoreServices($connection, $s->accounts->clock))->collectionOccurrences(
                str_repeat('read-snapshot-key-', 3),
            );
            $gate->enabled = true;
            $page = $reader->read(null, $root->id, $query);
            $gate->enabled = false;
            self::assertCount(1, $page->items);
            self::assertSame('2026-11-02', $page->items[0]->time->startDate);
            self::assertSame(1, $gate->attempts);
            self::assertSame([true], $gate->snapshotCurrent);
            self::assertSame($sessionIsolation, $connection->getTransactionIsolation());
            self::assertFalse($connection->isTransactionActive());
            self::assertSame('2026-11-02', $reader->read(null, $root->id, $query)->items[0]->time->startDate);
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }
}
