<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Time;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\CollectionOccurrencesInterface;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClassificationCacheLifecycleTest extends TestCase
{
    private PublicationScenario $scenario;
    private Identity $root;
    private Identity $event;

    public function testCoupledSaveBuildsEachAffectedCollectionOnceAndUnrelatedTitleDoesNotRebuild(): void
    {
        $other = $this->scenario->calendar('shared-cache-root')->id;
        $this->attach($other, $this->event);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $rule = Identity::fromBytes(
                (string) $connection->fetchOne(
                    'SELECT public_uuid FROM time_rule WHERE content_id=?',
                    [$this->scenario->internal($this->event)],
                ),
            );
            $recording->statements = [];
            $edits = InjectedServices::make(
                PublicationEdits::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            );
            $edits->update(
                $this->scenario->owner,
                $this->event,
                $this->scenario->version($this->event),
                EntryPatch::in('en')->withVisibility('private')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-03'),
                    series: $rule,
                ),
            );
            self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
            $writes = array_filter(
                $recording->statements,
                static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO cache_collection_read_metadata'),
            );
            self::assertCount(2, $writes, 'Two invalidations in one save must publish each root only once.');
            foreach ([$this->root, $other] as $root) {
                $this->assertCurrent($connection, $root);
            }
            $before = $connection->fetchAllAssociative('SELECT * FROM cache_collection_read_metadata ORDER BY root_id');
            $recording->statements = [];
            $edits->update(
                $this->scenario->owner,
                $this->event,
                $this->scenario->version($this->event),
                EntryPatch::in('en')->withTitle('Display-only change'),
            );
            self::assertSame(
                $before,
                $connection->fetchAllAssociative('SELECT * FROM cache_collection_read_metadata ORDER BY root_id'),
            );
            /** @var list<string> $captured Driver middleware mutates the recorder outside PHP's local dataflow. */
            $captured = $recording->statements;
            self::assertSame([],
                array_values(
                    array_filter(
                        $captured,
                        static fn(string $sql): bool => str_starts_with(
                            $sql,
                            'INSERT INTO cache_collection_read_metadata',
                        ),
                    ),
                ));
            self::assertSame([],
                $this
                    ->reader($connection)->read(null, $this->root, $this->query())->items,
                'Current rights still exclude private content.');
        } finally {
            $connection->close();
        }
    }

    private function assertCurrent(Connection $connection, Identity $root): void
    {
        $id = $this->scenario->internal($root);
        self::assertSame(
            InjectedServices::make(CollectionClassification::class, [$connection])->read($id),
            InjectedServices::make(CollectionReadMetadata::class, [$connection])->load($id),
        );
    }

    private function reader(Connection $connection): CollectionOccurrencesInterface
    {
        return (new CoreServices($connection, $this->scenario->accounts->clock))->collectionOccurrences(
            str_repeat('synthetic-classification-cache-', 3),
        );
    }

    private function query(): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08');
    }

    public function testMembershipRemovalLeavesCurrentEmptyClassificationAndTheNextReadUsesTheCache(): void
    {
        $connection = SyntheticDatabase::connect(classificationCache: ClassificationCacheMode::OnWrite);
        try {
            $other = $this->scenario->event('second-cached-entry')->id;
            $membership = Identity::create();
            InjectedServices::make(
                Memberships::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->attach(
                $this->scenario->owner,
                $membership,
                new MembershipDraft($this->root, $other),
                $this->scenario->version($this->root),
            );
            $this->assertCurrent($connection, $this->root);
            InjectedServices::make(
                Memberships::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->remove(
                $this->scenario->owner,
                $this->root,
                $membership,
                $this->scenario->version($this->root),
            );
            $this->assertCurrent($connection, $this->root);
            self::assertCount(1, $this->reader($connection)->read(null, $this->root, $this->query())->items);
            $recording = new QueryRecording();
            $reader = SyntheticDatabase::connect(
                queryGate: $recording,
                classificationCache: ClassificationCacheMode::OnWrite,
            );
            try {
                self::assertCount(1, $this->reader($reader)->read(null, $this->root, $this->query())->items);
                self::assertSame([],
                    array_values(
                        array_filter(
                            $recording->statements,
                            static fn(string $sql): bool => str_contains($sql, 'SUM(COUNT(*)) OVER'),
                        ),
                    ));
                $placement = Identity::fromBytes(
                    (string) $connection->fetchOne(
                        'SELECT public_uuid FROM collection_item WHERE collection_id=? AND child_id=?',
                        [$this->scenario->internal($this->root), $this->scenario->internal($this->event)],
                    ),
                );
                InjectedServices::make(
                    Memberships::class,
                    [$connection, $this->scenario->accounts->clock, $this->scenario->types],
                )->remove(
                    $this->scenario->owner,
                    $this->root,
                    $placement,
                    $this->scenario->version($this->root),
                );
                $this->assertCurrent($connection, $this->root);
                self::assertSame([], $this->reader($reader)->read(null, $this->root, $this->query())->items);
            } finally {
                $reader->close();
            }
        } finally {
            $connection->close();
        }
    }

    public function testPureVisibilityChangesMaintainRepresentativeSuccessorsAndReuseUnaffectedGroups(): void
    {
        $second = $this->scenario->event('next-representative')->id;
        $third = $this->scenario->event('private-representative', 'private')->id;
        $this->attach($this->root, $second);
        $this->attach($this->root, $third);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $this->maintenance($connection)->execute(MaintenanceAction::Repair, $this->root, $this->query());
            $edits = InjectedServices::make(
                PublicationEdits::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            );
            foreach (
                [
                    [$this->event, 'private', 1],
                    [$second, 'private', 1],
                    [$third, 'public', 0],
                ] as [$entry, $visibility, $successors]
            ) {
                $recording->statements = [];
                $edits->update(
                    $this->scenario->owner,
                    $entry,
                    $this->scenario->version($entry),
                    EntryPatch::in('en')->withVisibility($visibility),
                );
                /** @var list<string> $statements Driver callbacks record the executed write. */
                $statements = $recording->statements;
                self::assertSame([],
                    array_values(
                        array_filter(
                            $statements,
                            static fn(string $sql): bool => str_contains($sql, 'SUM(COUNT(*)) OVER'),
                        ),
                    ));
                self::assertCount(
                    $successors,
                    array_filter(
                        $statements,
                        static fn(string $sql): bool => str_contains($sql, 'ORDER BY item.child_id LIMIT 1'),
                    ),
                );
                $this->assertCurrent($connection, $this->root);
            }
            $items = $this->reader($connection)->read(null, $this->root, $this->query())->items;
            self::assertCount(1, $items);
            self::assertSame((string) $third, (string) $items[0]->target->publication);
        } finally {
            $connection->close();
        }
    }

    private function maintenance(Connection $connection): PreparationMaintenance
    {
        return InjectedServices::make(
            PreparationMaintenance::class,
            [$connection, $this->scenario->accounts->clock, RuleRegistry::builtins()],
        );
    }

    public function testVisibilityChangeFallsBackToFullClassificationForADamagedPreimage(): void
    {
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $this->maintenance($connection)->execute(MaintenanceAction::Repair, $this->root, $this->query());
            $connection->executeStatement(
                'UPDATE cache_collection_read_metadata SET seal=REPEAT(CHAR(0),32) WHERE root_id=?',
                [$this->scenario->internal($this->root)],
            );
            $recording->statements = [];
            InjectedServices::make(
                PublicationEdits::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $this->event,
                $this->scenario->version($this->event),
                EntryPatch::in('en')->withVisibility('private'),
            );
            /** @var list<string> $statements Driver callbacks record the executed write. */
            $statements = $recording->statements;
            self::assertNotEmpty(
                array_filter($statements, static fn(string $sql): bool => str_contains($sql, 'SUM(COUNT(*)) OVER')),
            );
            $this->assertCurrent($connection, $this->root);
            self::assertSame([], $this->reader($connection)->read(null, $this->root, $this->query())->items);
        } finally {
            $connection->close();
        }
    }

    public function testReschedulePreservesClassificationUntilNativeEligibilityChanges(): void
    {
        $connection = SyntheticDatabase::connect(classificationCache: ClassificationCacheMode::OnWrite);
        try {
            $root = $this->scenario->calendar('reschedule-cache-root')->id;
            $services = new CoreServices($connection, $this->scenario->accounts->clock);
            $api = $services->resources();
            $owner = $this->scenario->owner;
            $event = $this->event;
            $api->collections->attach(
                $owner,
                Identity::create(),
                new MembershipDraft($root, $event),
                $this->scenario->version($root),
            );
            $rootId = $this->scenario->internal($root);
            $series = Identity::fromBytes(
                (string) $connection->fetchOne(
                    'SELECT public_uuid FROM time_rule WHERE content_id=?',
                    [$this->scenario->internal($event)],
                ),
            );
            $metadata = InjectedServices::make(CollectionReadMetadata::class, [$connection]);
            $before = $connection->fetchAssociative(
                'SELECT * FROM cache_collection_read_metadata WHERE root_id=?',
                [$rootId],
            );
            self::assertNotFalse($before);
            self::assertTrue($metadata->load($rootId)['fixed'] ?? false);

            $fixed = FixedTimeDefinition::date('2026-11-03');
            $first = $api->entries->update(
                $owner,
                $event,
                $this->scenario->version($event),
                EntryPatch::in('en')->withFixedTime($fixed, $series),
            );
            self::assertSame(
                $before,
                $connection->fetchAssociative('SELECT * FROM cache_collection_read_metadata WHERE root_id=?', [$rootId]),
            );
            self::assertSame(['2026-11-03'],
                array_map(static fn($item) => $item->time->startDate,
                    $this
                        ->reader($connection)->read(null, $root, $this->query())->items));

            $repeating = $fixed->repeating('DAILY', count: 2);
            $second = $api->entries->update(
                $owner,
                $event,
                $first->version,
                EntryPatch::in('en')->withFixedTime($repeating, $series),
            );
            self::assertFalse($metadata->load($rootId)['fixed'] ?? true);
            self::assertSame(['2026-11-03', '2026-11-04'],
                array_map(static fn($item) => $item->time->startDate,
                    $this
                        ->reader($connection)->read(null, $root, $this->query())->items));

            $api->entries->update(
                $owner,
                $event,
                $second->version,
                EntryPatch::in('en')->withFixedTime($fixed, $series),
            );
            self::assertTrue($metadata->load($rootId)['fixed'] ?? false);
            $items = $this->reader($connection)->read(null, $root, $this->query())->items;
            self::assertCount(1, $items);
            self::assertSame('2026-11-03', $items[0]->time->startDate);
            self::assertSame((string) $series, (string) $items[0]->target->series);
        } finally {
            $connection->close();
        }
    }

    public function testRebuildOnlyModeNeverFillsOnReadWriteOrRepairAndRebuildRefreshesIt(): void
    {
        $connection = SyntheticDatabase::withClassificationCache(
            $this->scenario->connection,
            ClassificationCacheMode::RebuildOnly,
        );
        try {
            // A cache-loss fixture must not depend on the default fixture cache mode during source creation.
            $connection->executeStatement('DELETE FROM cache_collection_read_metadata');
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
            self::assertCount(1, $this->reader($connection)->read(null, $this->root, $this->query())->items);
            $maintenance = $this->maintenance($connection);
            $repair = $maintenance->execute(MaintenanceAction::Repair, $this->root, $this->query());
            self::assertFalse($repair['classification_checked']);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
            $maintenance->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
            $this->assertCurrent($connection, $this->root);
            $stored = $connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata');
            InjectedServices::make(
                PublicationEdits::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $this->event,
                $this->scenario->version($this->event),
                EntryPatch::in('en')->withVisibility('private'),
            );
            self::assertSame($stored, $connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'));
            self::assertSame([], $this->reader($connection)->read(null, $this->root, $this->query())->items);
            self::assertSame($stored, $connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'));
            $maintenance->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
            $this->assertCurrent($connection, $this->root);
            self::assertNotSame($stored, $connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'));
        } finally {
            $connection->close();
        }
    }

    public function testDisabledModeIgnoresExistingCacheAndExplicitRebuildDoesNotFillIt(): void
    {
        $this
            ->maintenance($this->scenario->connection)->execute(
                MaintenanceAction::Rebuild,
                $this->root,
                $this->query(),
            );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::Disabled,
        );
        try {
            $stored = $connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata');
            $recording->statements = [];
            self::assertCount(1, $this->reader($connection)->read(null, $this->root, $this->query())->items);
            /** @var list<string> $captured Driver middleware mutates the recorder outside PHP's local dataflow. */
            $captured = $recording->statements;
            self::assertSame([],
                array_values(
                    array_filter(
                        $captured,
                        static fn(string $sql): bool => str_contains($sql, 'cache_collection_read_metadata'),
                    ),
                ));
            InjectedServices::make(
                PublicationEdits::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $this->event,
                $this->scenario->version($this->event),
                EntryPatch::in('en')->withVisibility('private'),
            );
            self::assertSame([], $this->reader($connection)->read(null, $this->root, $this->query())->items);
            $result = $this->maintenance($connection)->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
            self::assertFalse($result['classification_checked']);
            self::assertSame($stored, $connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'));
        } finally {
            $connection->close();
        }
    }

    public function testCachePublicationFailureRollsBackTheSourceAndAggregateVersion(): void
    {
        $version = $this->scenario->version($this->event);
        $gate = new InstallationQueryGate(static fn() => throw new RuntimeException('synthetic.cache_write_failure'),
            'INSERT INTO cache_collection_read_metadata');
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        $before = $connection->fetchAllAssociative('SELECT * FROM cache_collection_read_metadata ORDER BY root_id');
        try {
            try {
                InjectedServices::make(
                    PublicationEdits::class,
                    [$connection, $this->scenario->accounts->clock, $this->scenario->types],
                )->update(
                    $this->scenario->owner,
                    $this->event,
                    $version,
                    EntryPatch::in('en')->withVisibility('private'),
                );
                self::fail('Cache publication and source changes must commit atomically.');
            } catch (RuntimeException $failure) {
                self::assertSame('synthetic.cache_write_failure', $failure->getMessage());
            }
            self::assertSame($version, $this->scenario->version($this->event));
            self::assertSame(
                'public',
                $connection->fetchOne(
                    'SELECT visibility FROM publication WHERE id=?',
                    [$this->scenario->internal($this->event)],
                ),
            );
            self::assertSame(
                $before,
                $connection->fetchAllAssociative('SELECT * FROM cache_collection_read_metadata ORDER BY root_id'),
            );
        } finally {
            $connection->close();
        }
    }

    public function testWriterWithAnOlderSnapshotPublishesCurrentConcurrentSource(): void
    {
        $other = $this->scenario->event('concurrent-cache-entry')->id;
        $this->attach($this->root, $other);
        $changed = false;
        /** @var Connection|null $connection Assigned before the deferred SQL gate executes. */
        $connection = null;
        $gate = new InstallationQueryGate(function () use ($other, &$changed, &$connection): void {
            $snapshot = $connection ?? throw new LogicException('synthetic.connection_required');
            $internal = $this->scenario->internal($other);
            self::assertSame(
                'public',
                $snapshot->fetchOne('SELECT visibility FROM publication WHERE id=?', [$internal]),
            );
            InjectedServices::make(
                PublicationEdits::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $other,
                $this->scenario->version($other),
                EntryPatch::in('en')->withVisibility('private'),
            );
            // The second on-write client commits before the first takes any publication/root locks.
            // A consistent read still sees the old source; classification must use current locking reads.
            self::assertSame(
                'public',
                $snapshot->fetchAssociative('SELECT visibility FROM publication WHERE id=?', [$internal])['visibility']
                ?? null,
            );
            $changed = true;
        });
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            InjectedServices::make(
                PublicationEdits::class,
                [$connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $this->event,
                $this->scenario->version($this->event),
                EntryPatch::in('en')->withVisibility('private'),
            );
            self::assertTrue($changed);
            $this->assertCurrent($connection, $this->root);
            self::assertSame([], $this->reader($connection)->read(null, $this->root, $this->query())->items);
        } finally {
            $connection->close();
        }
    }

    public function testCreationAndDeletionMaintainSurvivingRootsWithoutRecreatingDeletedCollections(): void
    {
        $connection = SyntheticDatabase::connect(classificationCache: ClassificationCacheMode::OnWrite);
        try {
            $api = (new CoreServices($connection, $this->scenario->accounts->clock))->resources();
            $created = $api->collections->create(
                $this->scenario->owner,
                new PublicationDraft(
                    $this->scenario->publisher,
                    'calendify.calendar',
                    'en',
                    'Empty cached collection',
                    'empty-cache-creation',
                    '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                    'public',
                    'published',
                ),
            );
            $this->assertCurrent($connection, $created->id);
            $internal = $this->scenario->internal($created->id);
            $api->entries->deleteOne($this->scenario->owner, $this->event, $this->scenario->version($this->event));
            $this->assertCurrent($connection, $this->root);
            self::assertSame([], $this->reader($connection)->read(null, $this->root, $this->query())->items);
            $api->collections->deleteOne($this->scenario->owner, $created->id, $this->scenario->version($created->id));
            self::assertSame(
                0,
                (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM cache_collection_read_metadata WHERE root_id=?',
                    [$internal],
                ),
            );
        } finally {
            $connection->close();
        }
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->root = $this->scenario->calendar()->id;
        $this->event = $this->scenario->event()->id;
        $this->attach($this->root, $this->event);
    }

    private function attach(Identity $root, Identity $entry): void
    {
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->scenario->version($root),
        );
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
