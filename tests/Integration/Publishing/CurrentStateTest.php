<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use DomainException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CurrentStateTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testPublisherCreationQuotaIncludesACommitAfterTheEarlierSchemaSnapshot(): void
    {
        $owner = $this->scenario->owner;
        $editor = $this->scenario->editor('CreationEditor', ['collection.create', 'collection.publish']);
        $draft = fn(string $slug): PublicationDraft => new PublicationDraft(
            $this->scenario->publisher,
            'calendify.calendar',
            'en',
            'Invented capacity',
            $slug,
            '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
            'public',
            'published',
        );
        $one = $draft('first-created');
        $two = $draft('second-refused');
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($owner, $one): string {
                $connection = SyntheticDatabase::connect();
                InjectedServices::make(Publications::class, [$connection, self::clock(), self::types(), 1])->create(
                    $owner,
                    $one,
                );
                $connection->close();

                return 'first_created';
            },
            static function (InstallationQueryGate $gate) use ($editor, $two): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    InjectedServices::make(Publications::class, [$connection, self::clock(), self::types(), 1])->create(
                        $editor,
                        $two,
                    );

                    return 'unexpected_over_capacity';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['first_created', 'limits.collections_exhausted'], $results);
        $connection = SyntheticDatabase::connect();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection'));
        self::assertSame(
            1,
            (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM collection_subscription WHERE state='active' AND run_id IS NULL",
            ),
        );
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
        $connection->close();
    }

    private static function clock(): MockClock
    {
        return new MockClock('2026-10-25T12:00:00+00:00');
    }

    private static function types(): TypeRegistry
    {
        return new TypeRegistry([new EventType(), new CalendarType()]);
    }

    public function testFixedRuleChecksCurrentInstalledTimeDataBeyondItsSchemaSnapshot(): void
    {
        $owner = $this->scenario->owner;
        $draft = new PublicationDraft(
            $this->scenario->publisher,
            'calendify.event',
            'en',
            'Invented time version',
            'time-version-race',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01'),
        );
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function (): string {
                $connection = SyntheticDatabase::connect();
                // Operator-metadata change fixture, not a completed maintenance/upgrade flow.
                $connection->executeStatement(
                    "UPDATE core_installation SET time_data_version='invented changed time-data version' WHERE id=1",
                );
                $connection->close();

                return 'metadata_changed';
            },
            static function (InstallationQueryGate $gate) use ($owner, $draft): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    InjectedServices::make(Publications::class, [$connection, self::clock(), self::types()])->create(
                        $owner,
                        $draft,
                    );

                    return 'unexpected_old_time_accepted';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['metadata_changed', 'time.data_upgrade_required'], $results);
        $connection = SyntheticDatabase::connect();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
        $connection->close();
    }

    public function testDefinitionHydrationMatchesTheCurrentLockedResourceVersion(): void
    {
        $event = $this->scenario->event();
        $owner = $this->scenario->owner;
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($owner, $event): string {
                $connection = SyntheticDatabase::connect();
                InjectedServices::make(PublicationEdits::class, [$connection, self::clock(), self::types()])->update(
                    $owner,
                    $event->id,
                    '1',
                    EntryPatch::in('en')->withTitle('Current committed title'),
                );
                $connection->close();

                return 'title_changed';
            },
            static function (InstallationQueryGate $gate) use ($event): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                $view = InjectedServices::make(Publications::class, [$connection, self::clock(), self::types()])->get(
                    null,
                    $event->id,
                );
                $connection->close();

                return null === $view ? 'unexpected_missing' : $view->version . ':' . $view->title;
            },
        );
        self::assertSame(['title_changed', '2:Current committed title'], $results);
    }

    public function testPersonalReadSeesItsOwnersCommittedMarkBeyondTheEarlierSchemaSnapshot(): void
    {
        $event = $this->scenario->event();
        $owner = $this->scenario->owner;
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($owner, $event): string {
                $connection = SyntheticDatabase::connect();
                (new CoreServices($connection, self::clock()))->personalMarks()->set($owner, $event->id, 'like', true);
                $connection->close();

                return 'mark_created';
            },
            static function (InstallationQueryGate $gate) use ($owner, $event): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                $found = (new CoreServices($connection, self::clock()))
                    ->personalMarks()->has($owner, $event->id, 'like');
                $connection->close();

                return $found ? 'current_mark_found' : 'unexpected_old_snapshot';
            },
        );
        self::assertSame(['mark_created', 'current_mark_found'], $results);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
