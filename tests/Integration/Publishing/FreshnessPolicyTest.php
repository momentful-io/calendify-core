<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Calendar\Console\FreshnessCommand;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/** Actual default pipeline and operator contract; no raw SQL or cached grant replaces current policy. */
final class FreshnessPolicyTest extends TestCase
{
    protected ReadPolicy $readPolicy;
    private PublicationScenario $s;
    private Identity $root;
    private int $sequence = 0;

    public function testIntendedDefaultColdAndWarmFullDocumentsEqualTheCanonicalReference(): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-03', null, true));
        $this->event(FixedTimeDefinition::zoned('2026-11-04T00:00:00.000001', null, 'UTC'));
        self::assertSame('controlled_writes', $this->maintenance()->status()['policy']);
        self::assertSame($this->document(reference: true), $this->document());
        self::assertSame(0, $this->headers(), 'Cold reads evaluate current source without implicit preparation.');
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            self::assertSame($this->document(reference: true), $this->document(connection: $connection));
            self::assertSame([],
                array_values(
                    array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, 'hash_preimage')),
                ));
            self::assertNotEmpty(
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'cache_collection_read_metadata'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    private function event(?FixedTimeDefinition $time = null): Identity
    {
        $time ??= FixedTimeDefinition::date('2026-11-02');
        $event = $this->s->event('freshness-' . (++$this->sequence))->id;
        $series = Identity::fromBytes(
            (string) $this->s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->s->internal($event)],
            ),
        );
        InjectedServices::make(
            PublicationEdits::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        )->update(
            $this->s->owner,
            $event,
            $this->s->version($event),
            EntryPatch::in('en')->withFixedTime($time, series: $series),
        );
        InjectedServices::make(Memberships::class, [$this->s->connection, $this->s->accounts->clock, $this->s->types])
            ->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($this->root, $event),
                $this->s->version($this->root),
            );

        return $event;
    }

    private function maintenance(?Connection $connection = null): PreparationMaintenance
    {
        return InjectedServices::make(
            PreparationMaintenance::class,
            [
                $connection ?? $this->s->connection,
                $this->s->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                $this->readPolicy,
            ],
        );
    }

    /** @return array<string, mixed> */
    private function document(bool $reference = false, ?Connection $connection = null): array
    {
        $page = $this->reader($connection, $reference)->read(null, $this->root, $this->query());
        $document = json_decode((new CalendarPageEncoder())->encode($page), true, flags: \JSON_THROW_ON_ERROR);
        unset($document['nextCursor']);

        return $document;
    }

    private function reader(
        ?Connection $connection = null,
        bool $reference = false,
        ?RuleRegistry $registry = null,
    ): CollectionOccurrences {
        $connection ??= $this->s->connection;

        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $connection,
                        $this->s->accounts->clock,
                        $registry ?? new RuleRegistry([new FixedRuleProvider()]),
                        'prepareFixed' => !$reference,
                        'policies' => $this->readPolicy,
                    ],
                ),
                $this->s->types,
                new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-freshness-', 4)),
            ],
        );
    }

    private function query(?string $after = null, int $size = 30): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $size, after: $after);
    }

    private function headers(): int
    {
        return (int) ((int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata') > 0);
    }

    public function testEmptyPreparationDoesNotRequireAnUnusedFixedProvider(): void
    {
        $registry = new RuleRegistry([]);
        self::assertSame([], $this->reader(registry: $registry)->read(null, $this->root, $this->query())->items);
        $this->reader(registry: $registry)->read(null, $this->root, $this->query());
        self::assertSame(
            0,
            $this->headers(),
            'An absent fixed provider uses the canonical empty path without a temporal copy.',
        );
    }

    public function testConfiguredPolicyChangeHasNoSqlEffectsAndKeepsUnchangedSemanticContinuation(): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-03'));
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $first = $this->reader()->read(null, $this->root, $this->query(size: 1));
        self::assertNotNull($first->nextCursor);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        $log->statements = [];
        try {
            $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
            self::assertSame([], $log->statements, 'Configuration is composed in memory and writes no SQL.');
            self::assertSame(1, $this->headers());
            $next = $this->reader()->read(null, $this->root, $this->query($first->nextCursor, 1));
            self::assertCount(1, $next->items);
            self::assertSame(1, $this->headers(), 'Policy changes do not make reads write preparation.');
            self::assertSame(
                'rebuilt',
                $this
                    ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
            );
            self::assertSame(1, $this->headers());
            self::assertEquals(
                $next->items,
                $this
                    ->reader()->read(null, $this->root, $this->query($first->nextCursor, 1))->items,
            );
            $this->readPolicy = new ReadPolicy(FreshnessPolicy::ControlledWrites, $this->readPolicy->pagination);
            self::assertEquals(
                $next->items,
                $this
                    ->reader()->read(null, $this->root, $this->query($first->nextCursor, 1))->items,
            );
        } finally {
            $connection->close();
        }
    }

    public function testCoreTimeAndTextWritesInvalidatePreparedFactsAndReadCurrentSource(): void
    {
        $event = $this->event();
        $this->document();
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $root = $this->s->internal($this->root);
        $classificationSql = 'SELECT c.read_revision, m.source_revision, m.metadata, m.seal FROM collection c
            JOIN cache_collection_read_metadata m ON m.root_id=c.id WHERE c.id=?';
        $classification = $this->s->connection->fetchAssociative($classificationSql, [$root]);
        self::assertIsArray($classification);
        self::assertSame((string) $classification['read_revision'], (string) $classification['source_revision']);
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        );
        $series = Identity::fromBytes(
            (string) $this->s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->s->internal($event)],
            ),
        );
        $edits->update(
            $this->s->owner,
            $event,
            $this->s->version($event),
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-05'), series: $series),
        );
        self::assertSame(
            '2026-11-05',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        $edits->update(
            $this->s->owner,
            $event,
            $this->s->version($event),
            EntryPatch::in('en')->withTitle('Current Core title'),
        );
        self::assertSame(
            'Current Core title',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->publication->title,
        );
        self::assertSame(
            $classification,
            $this->s->connection->fetchAssociative($classificationSql, [$root]),
            'A fixed reschedule and title edit preserve classification while reads use the current authored values.',
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame($this->document(reference: true), $this->document());
        self::assertSame(1, $this->headers());
    }

    public function testCoreMembershipChangesInvalidateTheRootAndKeepAllMatches(): void
    {
        $this->event();
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $this->document();
        $new = $this->s->event('new-member')->id;
        $membership = Identity::create();
        $members = InjectedServices::make(
            Memberships::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        );
        $placement = $members->attach(
            $this->s->owner,
            $membership,
            new MembershipDraft($this->root, $new),
            $this->s->version($this->root),
        );
        self::assertCount(2, $this->reader()->read(null, $this->root, $this->query())->items);
        $members->remove($this->s->owner, $this->root, $placement->id, $this->s->version($this->root));
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testExternalTimeChangeCanBeObservedBeforeExplicitReconciliationCompletes(): void
    {
        $event = $this->event();
        $this->document();
        $this->s->connection->update(
            'time_rule',
            ['start_date' => '2026-11-05', 'end_date' => '2026-11-06'],
            ['content_id' => $this->s->internal($event)],
        );
        self::assertSame(
            '2026-11-05',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(
            '2026-11-05',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        self::assertFalse($this->maintenance()->status()['maintenance']);
        self::assertNotNull($this->maintenance()->status()['last_reconciled_at']);
    }

    public function testVerifyOnReadUsesTheCurrentRawSourceAndDetectsUnversionedChanges(): void
    {
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            PaginationPolicy::StrictRestart,
            $this->readPolicy->checkOverride ? $this->readPolicy->checks : null,
        );
        $event = $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-03'));
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $first = $this->reader()->read(null, $this->root, $this->query(size: 1));
        $this->s->connection->update(
            'time_rule',
            ['end_fold_policy' => 'earlier'],
            ['content_id' => $this->s->internal($event)],
        );
        $this->expectExceptionMessage('cursor.restart_required');
        $this->reader()->read(null, $this->root, $this->query($first->nextCursor, 1));
    }

    public function testRawRevocationIsCheckedBeforePaginationAcrossFilteredBatches(): void
    {
        $ids = [];
        for ($i = 0; $i < 40; ++$i) {
            $ids[] = $this->event();
        }
        $this->document();
        foreach (\array_slice($ids, 0, 32) as $id) {
            $this->s->connection->update('publication', ['visibility' => 'private'], ['id' => $this->s->internal($id)]);
        }
        $seen = [];
        $after = null;
        do {
            $page = $this->reader()->read(null, $this->root, $this->query($after, 2));
            foreach ($page->items as $item) {
                $seen[] = (string) $item->publication->id;
            }
            $after = $page->nextCursor;
        } while (null !== $after);
        self::assertCount(8, $seen);
        self::assertSame(8, \count(array_unique($seen)));
        self::assertEqualsCanonicalizing(array_map(strval(...), \array_slice($ids, 32)), $seen);
    }

    public function testRawHeldCanonicalContextDoesNotVetoCurrentChildAuthorization(): void
    {
        $leaf = $this->event();
        $parent = $this->s->calendar('canonical-parent')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($parent)],
            ['id' => $this->s->internal($leaf)],
        );
        $this->document();
        $this->s->connection->update(
            'publication',
            ['moderation_state' => 'held'],
            ['id' => $this->s->internal($parent)],
        );
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testCanonicalHoldAndReleaseLeaveItemLocalAudienceReadable(): void
    {
        $leaf = $this->event();
        $parent = $this->s->calendar('held-parent')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($parent)],
            ['id' => $this->s->internal($leaf)],
        );
        $moderation = InjectedServices::make(Moderation::class, [$this->s->connection, $this->s->accounts->clock]);
        $moderation->hold($this->s->admin, $parent, $this->s->version($parent), 'Invented hold');
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
        $moderation->release($this->s->admin, $parent, $this->s->version($parent), 'Invented release');
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testCacheLossKeepsAuthoredIdentityAndUnchangedContinuation(): void
    {
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-03'));
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $first = $this->reader()->read(null, $this->root, $this->query(size: 1));
        $expected = $this->reader()->read(null, $this->root, $this->query($first->nextCursor, 1));
        $this->s->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'),
        );
        self::assertEquals(
            $expected->items,
            $this
                ->reader()->read(null, $this->root, $this->query($first->nextCursor, 1))->items,
        );
    }

    public function testSameCountClassificationCorruptionCannotHideCurrentSourceInVerifiedReads(): void
    {
        $this->event();
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $this->document();
        $corrupt = '{"ids":[],"direct":true,"fixed":true,"rules":false}';
        $this->s->connection->executeStatement('UPDATE cache_collection_read_metadata SET metadata=?', [$corrupt]);
        self::assertSame(
            '2026-11-02',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        self::assertSame(
            $corrupt,
            $this->s->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
            'Canonical fallback does not repair derived rows during a read.',
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        self::assertNotSame(
            $corrupt,
            $this->s->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
        );
    }

    public function testMissingFactForcesReconstructionInsteadOfFalseEmpty(): void
    {
        $this->event();
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $this->document();
        $this->s->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testVerifiedReadRejectsOversizedExternalParametersBeforeFetchingTheirBody(): void
    {
        $this->event();
        $this->document();
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $this->s->connection->executeStatement(
            "UPDATE time_rule SET parameters=JSON_OBJECT('padding',REPEAT('x',2000000))",
        );
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            try {
                $this->reader($connection)->read(null, $this->root, $this->query());
                self::fail('Invalid external source cannot become a complete empty page.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('time.parameters_too_large', $failure->getMessage());
            }
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_starts_with(
                            $sql,
                            'SELECT id,public_uuid,content_id,provider_key',
                        ),
                    ),
                ));
        } finally {
            $connection->close();
        }
    }

    public function testExplicitMaintenanceBarrierAndFailedRebuildAreObservableAndRecoverable(): void
    {
        $event = $this->event();
        $this->document();
        $this->maintenance()->begin($this->root);
        try {
            $this->document();
            self::fail('Ordinary prepared reads must respect explicit operator maintenance.');
        } catch (DomainException $failure) {
            self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
        }
        $this->s->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"urn:calendify:payload:time-fixed:1","data":{"bad":true}}'],
            ['content_id' => $this->s->internal($event)],
        );
        try {
            $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
            self::fail('A configured invocation is not a successful reconciliation.');
        } catch (DomainException) {
            self::assertTrue($this->maintenance()->status()['maintenance']);
            self::assertSame('freshness.reconciliation_failed', $this->maintenance()->status()['last_failure_code']);
        }
        $this->s->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"urn:calendify:payload:time-fixed:1","data":{}}'],
            ['content_id' => $this->s->internal($event)],
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testRedundantGlobalResumePreservesTheReleasedEpochAndRebuiltPreparation(): void
    {
        $this->event();
        $expected = $this->document();
        $this->maintenance()->begin();
        $barrier = $this->s->connection->fetchOne('SELECT epoch FROM read_freshness WHERE id=1');
        $this->maintenance()->resume();
        $released = $this->s->connection->fetchOne('SELECT epoch FROM read_freshness WHERE id=1');
        self::assertNotSame($barrier, $released);
        self::assertSame(0, $this->headers());
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $header = $this->s->connection->fetchAllAssociative('SELECT * FROM cache_collection_read_metadata');
        self::assertCount(1, $header);
        $this->maintenance()->resume();
        $this->maintenance()->resume();
        self::assertSame($released, $this->s->connection->fetchOne('SELECT epoch FROM read_freshness WHERE id=1'));
        self::assertSame(
            $header,
            $this->s->connection->fetchAllAssociative('SELECT * FROM cache_collection_read_metadata'),
        );
        self::assertSame($expected, $this->document());
        self::assertFalse($this->maintenance()->status()['maintenance']);
    }

    public function testCliUsesTheSharedOperationAndReportsInvalidInputWithoutRawDiagnostics(): void
    {
        $this->event();
        $tester = new CommandTester(new FreshnessCommand($this->maintenance(), new NullLogger()));
        self::assertSame(
            0,
            $tester->execute(
                [
                    'operation' => 'rebuild',
                    'value' => (string) $this->root,
                    '--from' => '2026-11-01',
                    '--until' => '2026-11-08',
                ],
            ),
        );
        self::assertSame(
            'rebuilt',
            json_decode(trim($tester->getDisplay()), true, flags: \JSON_THROW_ON_ERROR)['status'],
        );
        self::assertSame(2, $tester->execute(['operation' => 'policy', 'value' => 'periodic']));
        self::assertSame('{"code":"freshness.invalid_input"}', trim($tester->getDisplay()));
        self::assertSame(0, $tester->execute(['operation' => 'status']));
        self::assertStringNotContainsString('seal_key', $tester->getDisplay());
    }

    public function testFailedCoreWriteRollsBackSourceVersionAndLeavesTheValidPreparation(): void
    {
        $event = $this->event();
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $before = $this->document();
        $version = $this->s->version($event);
        $header = $this->s->connection->fetchAssociative(
            'SELECT source_revision,metadata,seal FROM cache_collection_read_metadata',
        );
        $gate = new InstallationQueryGate(static fn() => throw new RuntimeException('synthetic.revision_failure'),
            'UPDATE publication SET version=version+1');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            InjectedServices::make(PublicationEdits::class, [$connection, $this->s->accounts->clock, $this->s->types])
                ->update($this->s->owner, $event, $version, EntryPatch::in('en')->withTitle('Must roll back'));
            self::fail('A failed supported operation must roll back both source and version.');
        } catch (RuntimeException $failure) {
            self::assertSame('synthetic.revision_failure', $failure->getMessage());
        } finally {
            $connection->close();
        }
        self::assertSame($version, $this->s->version($event));
        self::assertSame($before, $this->document());
        self::assertSame(
            $header,
            $this->s->connection->fetchAssociative(
                'SELECT source_revision,metadata,seal FROM cache_collection_read_metadata',
            ),
        );
    }

    public function testImportChangeAndDeletionInvalidatePreparationThroughCoreVersions(): void
    {
        $source = InjectedServices::make(ImportSources::class, [$this->s->connection, $this->s->accounts->clock])
            ->register($this->s->owner, $this->s->publisher, 'freshness-import', 'synthetic.nodes:1');
        $items = InjectedServices::make(
            ImportItems::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        );
        $draft = fn(string $date): ImportPublication => new ImportPublication(
            'event', 'freshness-item', new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Imported freshness event',
                'freshness-imported',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date($date),
            ),
        );
        $first = $items->apply($this->s->owner, $source->id, $source->version, $draft('2026-11-02'));
        InjectedServices::make(Memberships::class, [$this->s->connection, $this->s->accounts->clock, $this->s->types])
            ->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($this->root, $first->id),
                $this->s->version($this->root),
            );
        $this->document();
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        $changed = $items->apply($this->s->owner, $source->id, $first->sourceVersion, $draft('2026-11-05'));
        self::assertSame((string) $first->id, (string) $changed->id);
        self::assertSame(
            '2026-11-05',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        $other = $this->event();
        $this->document();
        InjectedServices::make(
            PublicationDeletion::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        )->deleteMany(
            $this->s->owner,
            (new DeletionPlan([(string) $other => $this->s->version($other)],
                [(string) $this->root => $this->s->version($this->root)]))->targets,
        );
        $remaining = $this->reader()->read(null, $this->root, $this->query())->items;
        self::assertCount(1, $remaining);
        self::assertSame((string) $first->id, (string) $remaining[0]->publication->id);
        self::assertSame(
            1,
            (int) $this->s->connection->fetchOne(
                'SELECT m.source_revision<>c.read_revision FROM collection c JOIN cache_collection_read_metadata m ON m.root_id=c.id WHERE c.id=?',
                [$this->s->internal($this->root)],
            ),
            'The retained preparation is invalidated and reads do not refill it.',
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame($this->document(reference: true), $this->document());
        self::assertSame(1, $this->headers());
    }

    public function testWarmPrivateCandidateRequiresTheCurrentRoleEvenAfterUnversionedRevocation(): void
    {
        $event = $this->event();
        InjectedServices::make(
            PublicationEdits::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        )->update(
            $this->s->owner,
            $event,
            $this->s->version($event),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $client = new ClientAuthorityScenario($this->s, ['publication.read', 'publication.read_private']);
        $actor = $client->credential(['publication.read', 'publication.read_private']);
        self::assertCount(1, $this->reader()->read($actor, $this->root, $this->query())->items);
        $rules = FixturePolicies::roles($this->s->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->withoutActions(['publication.read_private']);
        self::assertSame([], $this->reader()->read($actor, $this->root, $this->query())->items);
    }

    public function testWarmCacheCannotBypassCurrentCredentialRevocation(): void
    {
        $this->event();
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $client = new ClientAuthorityScenario($this->s, ['publication.read']);
        $actor = $client->credential(['publication.read']);
        self::assertCount(1, $this->reader()->read($actor, $this->root, $this->query())->items);
        $this->s->connection->executeStatement(
            'UPDATE api_client_credential SET revoked_at=? WHERE public_uuid=?',
            ['2026-10-25 12:00:00', $actor->clientCredential?->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->expectExceptionMessage('authentication.no_longer_valid');
        $this->reader()->read($actor, $this->root, $this->query());
    }

    public function testCorruptHeaderSealCannotAuthorizeItsPayloadOrProduceFalseEmpty(): void
    {
        $this->event();
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $before = $this->document();
        $this->s->connection->executeStatement(
            'UPDATE cache_collection_read_metadata SET seal=?',
            [str_repeat("\0", 32)],
            [ParameterType::BINARY],
        );
        self::assertSame($before, $this->document());
        self::assertSame(
            str_repeat("\0", 32),
            $this->s->connection->fetchOne('SELECT seal FROM cache_collection_read_metadata'),
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        self::assertNotSame(
            str_repeat("\0", 32),
            $this->s->connection->fetchOne('SELECT seal FROM cache_collection_read_metadata'),
        );
    }

    public function testEarlierReconcilerCannotReleaseALaterMaintenanceBarrier(): void
    {
        $this->event();
        $gate = new InstallationQueryGate(fn() => $this
            ->maintenance()->begin($this->root),
            'SELECT epoch FROM calendar_read_maintenance WHERE root_id=? FOR UPDATE');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $this->maintenance($connection)->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
            self::fail('A superseded reconciliation cannot claim completion or release a newer barrier.');
        } catch (DomainException $failure) {
            self::assertSame('freshness.operation_superseded', $failure->getMessage());
        } finally {
            $connection->close();
        }
        self::assertTrue($this->maintenance()->status()['maintenance']);
        self::assertNull($this->maintenance()->status()['last_reconciled_at']);
        self::assertSame(1, $this->headers(), 'A new scoped barrier preserves unchanged shared facts.');
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
    }

    public function testReinstallationPreservesPolicyAndValidPreparationAfterCurrentMigration(): void
    {
        $event = $this->event();
        $installer = InjectedServices::make(Installer::class, [$this->s->connection, $this->s->accounts->clock]);
        $namespace = $installer->install();
        $versions = $this->s->connection->fetchFirstColumn(
            'SELECT version FROM calendify_migration_versions ORDER BY version',
        );
        // Greenfield development uses the one current baseline; repeated installation preserves current state.
        self::assertSame((string) $namespace, (string) $installer->install());
        self::assertNotEmpty($versions);
        self::assertSame(
            $versions,
            $this->s->connection->fetchFirstColumn('SELECT version FROM calendify_migration_versions ORDER BY version'),
        );
        self::assertSame('controlled_writes', $this->maintenance()->status()['policy']);
        self::assertSame(
            (string) $event,
            (string) $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->publication->id,
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $generation = $this->s->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata');
        $installer->install();
        $this->document();
        self::assertSame(
            $generation,
            $this->s->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
            'Reinstallation preserves key/state, so a valid preparation remains reusable.',
        );
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $installer->install();
        self::assertSame('verify_on_read', $this->maintenance()->status()['policy']);
    }

    public function testWarmFactsAreSharedAcrossWindowsAndViewerZonesWithoutChangingDateOrFoldSemantics(): void
    {
        $this->event();
        $this->event(
            FixedTimeDefinition::zoned(
                '2026-10-25T01:30:00',
                '2026-10-25T02:30:00',
                'Europe/Lisbon',
                FoldPolicy::Later,
                FoldPolicy::Later,
            ),
        );
        $this->event(FixedTimeDefinition::date('2026-10-25', null, true));
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query())['status'],
        );
        self::assertSame(1, $this->headers());
        $this->document(); // Explicit preparation includes facts outside this November page.
        $generation = $this->s->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata');
        $query = new OccurrenceQuery('2026-10-24', '2026-10-27', 'America/New_York');
        $expected = $this->reader(reference: true)->read(null, $this->root, $query);
        $actual = $this->reader()->read(null, $this->root, $query);
        self::assertCount(2, $actual->items);
        self::assertEquals($expected->items, $actual->items);
        self::assertSame(
            $generation,
            $this->s->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
        );
    }

    public function testConfiguredConnectionControlsReadersAndStatusWithoutStoredPolicyOrImplicitBarrierRelease(): void
    {
        $this->event();
        $configured = SyntheticDatabase::withReadPolicy(
            $this->s->connection,
            new ReadPolicy(
                FreshnessPolicy::VerifyOnRead, PaginationPolicy::StrictRestart,
            ),
        );
        try {
            $rules = new RuleRegistry([new FixedRuleProvider()]);
            $maintenance = InjectedServices::make(
                PreparationMaintenance::class,
                [$configured, $this->s->accounts->clock, $rules],
            );
            $reader = InjectedServices::make(
                CollectionOccurrences::class,
                [
                    InjectedServices::make(CalendarOccurrences::class, [$configured, $this->s->accounts->clock, $rules],
                    ),
                    $this->s->types,
                    new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-configured-policy-', 3)),
                ],
            );
            self::assertSame('verify_on_read', $maintenance->status()['policy']);
            self::assertSame('strict_restart', $maintenance->status()['pagination']);
            self::assertSame('calendify_core.read_policy', $maintenance->status()['configuration_source']);
            self::assertSame(
                'verify_on_read',
                $reader->read(null, $this->root, $this->query())->readPolicy?->freshness->value,
            );
            $columns = $configured->createSchemaManager()->listTableColumns('read_freshness');
            foreach (['policy', 'pagination', 'check_list'] as $removed) {
                self::assertArrayNotHasKey($removed, $columns);
            }
            $maintenance->begin();
            try {
                $reader->read(null, $this->root, $this->query());
                self::fail('A configured client must retain the explicit maintenance barrier.');
            } catch (DomainException $failure) {
                self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
            }
            $tester = new CommandTester(new FreshnessCommand($maintenance, new NullLogger()));
            foreach (
                [
                    'policy' => 'controlled_writes',
                    'pagination' => 'live_keyset',
                    'checks' => 'none',
                ] as $operation => $value
            ) {
                self::assertSame(2, $tester->execute(['operation' => $operation, 'value' => $value]));
                self::assertTrue($maintenance->status()['maintenance']);
            }
            self::assertSame(0, $tester->execute(['operation' => 'resume']));
            self::assertFalse($maintenance->status()['maintenance']);
            self::assertCount(1, $reader->read(null, $this->root, $this->query())->items);
        } finally {
            $configured->close();
        }
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->s = new PublicationScenario();
        $this->root = $this->s->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
