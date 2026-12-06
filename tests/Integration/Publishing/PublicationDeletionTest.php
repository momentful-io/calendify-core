<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\PersonalUse\PersonalMarksInterface;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Personal\MarkedOwners;
use Calendify\Core\Tests\Fixtures\Publishing\MainCollectionWrites;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class PublicationDeletionTest extends TestCase
{
    private PublicationScenario $base;
    private PublicationDeletion $deletion;
    private PersonalMarksInterface $marks;
    private Memberships $members;
    private RecordingOperationLogger $logs;
    private ?string $logDirectory = null;

    /** @return iterable<string,array{string,string}> */
    public static function unsupportedDeletionReferences(): iterable
    {
        yield 'publication cascade' => ['publication', 'CASCADE'];
        yield 'publication set null' => ['publication', 'SET NULL'];
        yield 'content cascade' => ['content', 'CASCADE'];
        yield 'authored rule cascade' => ['time_rule', 'CASCADE'];
    }

    public function testFiveHundredDependentMarksAreRemovedWithoutOwnerReadsCountsOrAuthorityExpansion(): void
    {
        $target = $this->base->event();
        $other = $this->base->event('other-event');
        $this->marks->set($this->base->admin, $other->id, 'like', true);
        MarkedOwners::seed($this->base->connection, $target->id, $this->base->internal($target->id));
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording, operationLogger: $this->logs);
        $started = hrtime(true);
        $result = InjectedServices::make(
            PublicationDeletion::class,
            [$connection, $this->base->accounts->clock, $this->base->types],
        )->deleteMany($this->base->owner, $this->plan($target->id)->targets);
        $elapsed = (hrtime(true) - $started) / 1000000;
        $connection->close();
        self::assertSame(['deleted'], array_keys(get_object_vars($result)));
        self::assertSame([(string) $target->id], $result->deleted);
        self::assertSame(1, $this->rowCount('personal_selection'));
        self::assertTrue($this->marks->has($this->base->admin, $other->id, 'like'));
        self::assertSame(
            500,
            (int) $this->base->connection->fetchOne(
                "SELECT COUNT(*) FROM account WHERE username LIKE 'InventedMarker%' AND security_version=1",
            ),
        );
        foreach ($recording->statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/\bSELECT\b[\s\S]*\bpersonal_selection\b/i', $sql);
            self::assertDoesNotMatchRegularExpression('/\bSELECT\b[\s\S]*\bpublication_text\b/i', $sql);
        }
        $events = array_values(
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => 'publication.delete' === $event['event'],
            ),
        );
        self::assertCount(1, $events);
        self::assertSame((string) $target->id, $events[0]['resource']);
        self::assertSame('1', $events[0]['resourceVersion']);
        self::assertSame('1', $events[0]['accessVersion']);
        self::assertArrayNotHasKey('reasonCode', $events[0]);
        file_put_contents('/tmp/calendify-deletion-500.json', json_encode([
            'scope' => 'One complete Core deletion with 500 invented dependent marks; no registration/import/HTTP throughput claim',
            'dependent_fixture_marks' => 500,
            'elapsed_ms' => $elapsed,
            'sql_statements' => count($recording->statements),
            'peak_process_bytes_including_fixture' => memory_get_peak_usage(true),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $parents
     * @param array<string, string> $clearMain
     */
    private function plan(
        Identity $target,
        string $version = '1',
        array $parents = [],
        array $clearMain = [],
    ): DeletionPlan {
        return new DeletionPlan([(string) $target => $version], $parents, $clearMain);
    }

    private function rowCount(string $table): int
    {
        return (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    public function testWholeAndExactMarksOwnedRulesExceptionsAndDisposableCoverageAreRemovedTogether(): void
    {
        $target = $this->base->event();
        $this->marks->set($this->base->admin, $target->id, 'like', true);
        $this->seedExactAndCache($target->id);
        $this->deletion->deleteMany($this->base->owner, $this->plan($target->id)->targets);
        foreach (
            [
                'publication',
                'publication_text',
                'content',
                'personal_selection',
                'time_rule',
                'occurrence_override',
                'cache_occurrence',
                'cache_evaluation_coverage',
            ] as $table
        ) {
            self::assertSame(0, $this->rowCount($table), $table);
        }
    }

    private function seedExactAndCache(Identity $target): void
    {
        $connection = $this->base->connection;
        $rule = $connection->fetchAssociative('SELECT id,public_uuid FROM time_rule');
        self::assertIsArray($rule);
        $series = Identity::fromBytes((string) $rule['public_uuid']);
        $selection = SelectionTarget::occurrence($target, $series, '2026-11-01');
        $content = $this->base->internal($target);
        $connection->insert('personal_selection', [
            'account_id' => $this->base->accounts->internal($this->base->admin),
            'kind' => 'agenda',
            'publication_id' => $content,
            'series_id' => $rule['id'],
            'original_key' => '2026-11-01',
            'target_key' => $selection->digest(),
            'created_at' => '2026-10-25 12:00:00',
        ], ['target_key' => ParameterType::BINARY]);
        $connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule['id'],
            'original_key' => '2026-11-01',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:invented:future-override:99","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $generation = Identity::create()->bytes();
        $fingerprint = hash('sha256', 'invented cache fingerprint', true);
        $connection->insert('cache_evaluation_coverage', [
            'unit_kind' => 'series',
            'unit_id' => $rule['id'],
            'generation_token' => $generation,
            'date_from' => '2026-11-01',
            'date_until' => '2026-11-02',
            'utc_from' => '2026-11-01 00:00:00',
            'utc_until' => '2026-11-02 00:00:00',
            'fingerprint' => $fingerprint,
            'expected_row_count' => 1,
            'completed_at' => '2026-10-25 12:00:00',
        ], ['generation_token' => ParameterType::BINARY, 'fingerprint' => ParameterType::BINARY]);
        $connection->insert(
            'cache_occurrence',
            [
                'occurrence_key' => $selection->digest(),
                'unit_kind' => 'series',
                'unit_id' => $rule['id'],
                'generation_token' => $generation,
                'content_id' => $content,
                'series_id' => $rule['id'],
                'original_key' => '2026-11-01',
                'placement_path' => '',
                'shape' => 'date',
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-02',
                'fingerprint' => $fingerprint,
            ],
            [
                'occurrence_key' => ParameterType::BINARY,
                'generation_token' => ParameterType::BINARY,
                'fingerprint' => ParameterType::BINARY,
            ],
        );
    }

    public function testDeleteAuthorityIsDistinctFromPrivateReadManageAndDefaultAdministration(): void
    {
        $target = $this->base->event();
        $this->marks->set($this->base->admin, $target->id, 'like', true);
        InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->update(
            $this->base->owner,
            $target->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $manager = $this->base->editor('OnlyManager', ['event.manage']);
        $deleter = $this->base->editor('OnlyDeleter', ['publication.delete']);
        $plan = $this->plan($target->id, '2');
        $this->denied(fn() => $this->deletion->deleteMany($manager, $plan->targets), 'resource.not_found');
        $this->denied(fn() => $this->deletion->deleteMany($this->base->admin, $plan->targets), 'resource.not_found');
        $readableManager = $this->base->editor('ReadableManager', ['event.manage', 'publication.read_private']);
        $this->denied(fn() => $this->deletion->deleteMany($readableManager, $plan->targets), 'access.denied');
        self::assertNull($this->base->publications->get($deleter, $target->id));
        $this->deletion->deleteMany($deleter, $plan->targets);
        self::assertSame(0, $this->rowCount('publication'));
        self::assertSame(0, $this->rowCount('personal_selection'));
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('A refused Core operation succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testStaleVersionAndRevokedActorCannotRemoveAnything(): void
    {
        $target = $this->base->event();
        $this->marks->set($this->base->admin, $target->id, 'agenda', true);
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $this->plan($target->id, '2')->targets),
            'write.precondition_failed');
        $this->base->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE username=?',
            ['Owner'],
        );
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $this->plan($target->id)->targets),
            'authentication.no_longer_valid');
        self::assertSame(1, $this->rowCount('publication'));
        self::assertSame(1, $this->rowCount('personal_selection'));
    }

    public function testOneUnauthorizedTargetRejectsTheWholeBatchWithoutPartialCleanup(): void
    {
        $owned = $this->base->event();
        $this->marks->set($this->base->admin, $owned->id, 'like', true);
        // A valid invented foreign publisher/content graph, with no grant to the caller.
        $this->base->connection->insert('account', [
            'public_uuid' => Identity::create()->bytes(),
            'kind' => 'managed',
            'state' => 'active',
            'display_name' => 'Invented foreign publisher',
            'created_at' => '2026-10-25 12:00:00',
            'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
            'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
            'profile_visibility' => 'private',
        ], ['public_uuid' => ParameterType::BINARY]);
        $publisher = (string) $this->base->connection->lastInsertId();
        $foreign = Identity::create();
        $this->base->connection->insert('publication', [
            'public_uuid' => $foreign->bytes(),
            'publisher_id' => $publisher,
            'kind' => 'content',
            'type_key' => 'calendify.event',
            'visibility' => 'private',
            'state' => 'published',
            'default_locale' => 'en',
            'slug' => 'foreign-invented',
            'created_at' => '2026-10-25 12:00:00',
            'updated_at' => '2026-10-25 12:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $internal = (string) $this->base->connection->lastInsertId();
        $this->base->connection->insert(
            'content',
            ['id' => $internal, 'attributes' => '{"schema":"urn:calendify:payload:content-event:1","data":{}}'],
        );
        $this->base->connection->transactional(
            fn() => InjectedServices::make(AuthoredRuleWorkflow::class, [$this->base->connection])->insert(
                $internal,
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $plan = new DeletionPlan([(string) $owned->id => '1', (string) $foreign => '1']);
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $plan->targets), 'resource.not_found');
        self::assertSame(2, $this->rowCount('publication'));
        self::assertSame(2, $this->rowCount('time_rule'));
        self::assertSame(1, $this->rowCount('personal_selection'));
        self::assertSame(0, $this->deletionAuditCount());
        $this->base->connection->executeStatement("UPDATE publication SET visibility='public' WHERE id=?", [$internal]);
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $plan->targets), 'access.denied');
        self::assertSame(2, $this->rowCount('publication'));
        self::assertSame(2, $this->rowCount('time_rule'));
        self::assertSame(1, $this->rowCount('personal_selection'));
        self::assertSame(0, $this->deletionAuditCount());
    }

    private function deletionAuditCount(): int
    {
        return \count(
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => 'publication.delete' === $event['event'],
            ),
        );
    }

    public function testIncomingMembershipParentsNeedCurrentAuthorityAndCoreManagesTheirVersions(): void
    {
        $target = $this->base->event();
        $one = $this->base->calendar('parent-one');
        $two = $this->base->calendar('parent-two');
        $unused = $this->base->calendar('unused-parent');
        $this->members->attach($this->base->owner, Identity::create(), new MembershipDraft($one->id, $target->id), '1');
        $this->members->attach($this->base->owner, Identity::create(), new MembershipDraft($two->id, $target->id), '1');
        $this->marks->set($this->base->admin, $target->id, 'like', true);
        $deleter = $this->base->editor('NoParentManagement', ['publication.delete']);
        $this->denied(fn() => $this->deletion->deleteOne($deleter, $target->id, '1'), 'access.denied');
        (new CoreServices($this->base->connection, $this->base->accounts->clock))->resources()->collections->update(
            $this->base->owner,
            $one->id,
            '2',
            CollectionPatch::in('en')->withTitle('Independently changed parent'),
        );
        self::assertSame(2, $this->rowCount('collection_item'));
        $this->deletion->deleteOne($this->base->owner, $target->id, '1');
        self::assertSame('4', $this->base->version($one->id));
        self::assertSame('3', $this->base->version($two->id));
        self::assertSame('1', $this->base->version($unused->id));
        self::assertSame(0, $this->rowCount('collection_item'));
        self::assertSame(0, $this->rowCount('personal_selection'));
        self::assertSame(3, $this->rowCount('collection_subscription')); // Unrelated owner follows survive.
    }

    public function testCollectionDeletionRequiresSeparateAuthorityForASurvivingMainAndPreservesContent(): void
    {
        $target = $this->base->calendar();
        $content = $this->base->event();
        $this->members->attach(
            $this->base->owner,
            Identity::create(),
            new MembershipDraft($target->id, $content->id),
            '1',
        );
        InjectedServices::make(
            MainCollectionWrites::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->set($this->base->owner, $content->id, '1', $target->id);
        $this->marks->set($this->base->admin, $target->id, 'follow', true);
        $this->marks->set($this->base->admin, $content->id, 'like', true);
        $plan = $this->plan($target->id, '2', clearMain: [(string) $content->id => '2']);
        $deleter = $this->base->editor('NoContentManagement', ['publication.delete']);
        $this->denied(fn() => $this->deletion->deleteMany($deleter, $plan->targets), 'access.denied');
        $this->deletion->deleteMany($this->base->owner, $plan->targets);
        self::assertSame(1, $this->rowCount('content'));
        self::assertSame(1, $this->rowCount('time_rule'));
        self::assertNull(
            $this->base->connection->fetchOne("SELECT main_collection_id FROM publication WHERE kind='content'"),
        );
        self::assertSame('3', $this->base->version($content->id));
        self::assertTrue($this->marks->has($this->base->admin, $content->id, 'like'));
        self::assertSame(1, $this->rowCount('personal_selection'));
        $this->assertTopologyFree();
    }

    private function assertTopologyFree(): void
    {
        $connection = SyntheticDatabase::connect();
        self::assertSame('released', (new TopologyLock($connection, 0))->run(static fn(): string => 'released'));
        $connection->close();
    }

    public function testCanonicalReferencesNeedExplicitTargetsAndAnAtomicWholeGraphPlan(): void
    {
        $parent = $this->base->event('canonical-parent');
        $schedule = $this->base->calendar('canonical-schedule');
        $session = $this->base->event('canonical-session');
        // Set canonical references directly to isolate whole-graph deletion checks.
        $this->base->connection->update(
            'collection',
            ['context_content_id' => $this->base->internal($parent->id)],
            ['id' => $this->base->internal($schedule->id)],
        );
        $this->base->connection->update(
            'content',
            ['canonical_schedule_id' => $this->base->internal($schedule->id)],
            ['id' => $this->base->internal($session->id)],
        );
        $this->marks->set($this->base->admin, $session->id, 'agenda', true);
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $this->plan($parent->id)->targets),
            'deletion.references_require_resolution');
        $partial = new DeletionPlan([(string) $parent->id => '1', (string) $schedule->id => '1']);
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $partial->targets),
            'deletion.references_require_resolution');
        $all = new DeletionPlan(
            [(string) $session->id => '1', (string) $schedule->id => '1', (string) $parent->id => '1'],
        );
        $result = $this->deletion->deleteMany($this->base->owner, $all->targets);
        self::assertCount(3, $result->deleted);
        self::assertSame(0, $this->rowCount('publication'));
        self::assertSame(0, $this->rowCount('personal_selection'));
        self::assertSame(0, $this->rowCount('time_rule'));
        $this->assertTopologyFree();
    }

    public function testUnexpectedExtensionForeignKeyRollsBackAllPriorCleanupAndMapsToASafeFailure(): void
    {
        $target = $this->base->event();
        $this->marks->set($this->base->admin, $target->id, 'like', true);
        $this->base->connection->executeStatement(
            'CREATE TABLE invented_extension_reference (publication_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, FOREIGN KEY (publication_id) REFERENCES publication(id) ON DELETE RESTRICT) ENGINE=InnoDB',
        );
        $this->base->connection->insert(
            'invented_extension_reference',
            ['publication_id' => $this->base->internal($target->id)],
        );
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $this->plan($target->id)->targets),
            'deletion.references_require_resolution');
        self::assertSame(1, $this->rowCount('publication'));
        self::assertSame(1, $this->rowCount('personal_selection'));
        self::assertSame(1, $this->rowCount('time_rule'));
        self::assertSame(0, $this->deletionAuditCount());
    }

    #[DataProvider('unsupportedDeletionReferences')]
    public function testUnsupportedDeletionReferencesPreserveTheWholePublication(string $table, string $rule): void
    {
        $target = $this->base->event();
        $this->marks->set($this->base->admin, $target->id, 'like', true);
        $internal = $this->base->internal($target->id);
        $reference = 'time_rule' === $table ? $this->base->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$internal],
        ) : $internal;
        $this->base->connection->executeStatement(
            'CREATE TABLE invented_delete_dependent (reference_id BIGINT UNSIGNED NULL, note VARCHAR(32) NOT NULL, FOREIGN KEY (reference_id) REFERENCES '
            . $table . '(id) ON DELETE ' . $rule . ') ENGINE=InnoDB',
        );
        $this->base->connection->insert(
            'invented_delete_dependent',
            ['reference_id' => $reference, 'note' => 'Invented dependent'],
        );
        try {
            $failure = null;
            try {
                $this->deletion->deleteMany($this->base->owner, $this->plan($target->id)->targets);
            } catch (DomainException $caught) {
                $failure = $caught->getMessage();
            }
            self::assertSame(
                1,
                (int) $this->base->connection->fetchOne(
                    'SELECT COUNT(*) FROM invented_delete_dependent WHERE reference_id=?',
                    [$reference],
                ),
            );
            self::assertSame('deletion.references_require_resolution', $failure);
            self::assertSame(1, $this->rowCount('publication'));
            self::assertSame(1, $this->rowCount('personal_selection'));
            self::assertSame(1, $this->rowCount('time_rule'));
            self::assertSame('1', $this->base->version($target->id));
            self::assertSame(0, $this->deletionAuditCount());
        } finally {
            $this->base->connection->executeStatement('DROP TABLE invented_delete_dependent');
        }
    }

    public function testExplicitErasureDoesNotExecuteUnknownOrDisabledPayloadSemantics(): void
    {
        $target = $this->base->event();
        $this->base->connection->executeStatement(
            'UPDATE content SET attributes=?',
            ['{"schema":"urn:calendify:payload:content-event:99","data":{"future":true}}'],
        );
        $disabled = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, new TypeRegistry([new CalendarType()])],
        );
        $disabled->deleteMany($this->base->owner, $this->plan($target->id)->targets);
        self::assertSame(0, $this->rowCount('publication'));
    }

    public function testFailureAfterMarkAndMainCleanupRollsBackReferencesVersionsAndAuditAndReleasesTopology(): void
    {
        $target = $this->base->calendar();
        $content = $this->base->event();
        $this->members->attach(
            $this->base->owner,
            Identity::create(),
            new MembershipDraft($target->id, $content->id),
            '1',
        );
        InjectedServices::make(
            MainCollectionWrites::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->set($this->base->owner, $content->id, '1', $target->id);
        $this->marks->set($this->base->admin, $target->id, 'follow', true);
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_delete_failure BEFORE DELETE ON publication FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented final deletion failure'",
        );
        try {
            $this->deletion->deleteMany(
                $this->base->owner,
                $this->plan($target->id, '2', clearMain: [(string) $content->id => '2'])->targets,
            );
            self::fail('Injected failure must roll back the entire plan.');
        } catch (DatabaseException) {
            self::assertSame(2, $this->rowCount('publication'));
            self::assertSame(0, $this->rowCount('personal_selection'));
            self::assertSame(2, $this->rowCount('collection_subscription'));
            self::assertSame(1, $this->rowCount('collection_item'));
            self::assertSame(
                $this->base->internal($target->id),
                (string) $this->base->connection->fetchOne(
                    "SELECT main_collection_id FROM publication WHERE kind='content'",
                ),
            );
            self::assertSame('2', $this->base->version($content->id));
            self::assertSame(0, $this->deletionAuditCount());
        }
        $this->assertTopologyFree();
    }

    public function testFileLogFailureCannotRestoreTheDeletedTargetOrDependentMarks(): void
    {
        $target = $this->base->event();
        $this->marks->set($this->base->admin, $target->id, 'like', true);
        $parameters = $this->base->connection->getParams();
        $parameters['calendify_operation_logger'] = new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('synthetic.file_log_unavailable');
            }
        };
        $connection = DriverManager::getConnection($parameters);
        $file = tempnam(sys_get_temp_dir(), 'calendify-delete-log-failure-');
        self::assertIsString($file);
        $previous = ini_set('error_log', $file);
        self::assertIsString($previous);
        try {
            $result = InjectedServices::make(
                PublicationDeletion::class,
                [$connection, $this->base->accounts->clock, $this->base->types],
            )->deleteOne($this->base->owner, $target->id, '1');
            self::assertSame([(string) $target->id], $result->deleted);
            self::assertSame(0, $this->rowCount('publication'));
            self::assertSame(0, $this->rowCount('personal_selection'));
            $diagnostics = file_get_contents($file);
            self::assertIsString($diagnostics);
            self::assertStringContainsString('calendify.operation_log_write_failed', $diagnostics);
            self::assertStringNotContainsString('synthetic.file_log_unavailable', $diagnostics);
            self::assertFalse(
                $connection->fetchOne(
                    "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='write_receipt'",
                ),
            );
        } finally {
            ini_set('error_log', $previous);
            $connection->close();
            unlink($file);
        }
    }

    public function testRepeatedDeletionReportsAbsentAndStillRechecksRevokedActors(): void
    {
        $one = $this->base->event('deleted-one');
        $two = $this->base->event('deleted-two');
        $targets = [(string) $two->id => '1', (string) $one->id => '1'];
        $first = $this->deletion->deleteMany($this->base->owner, $targets);
        self::assertCount(2, $first->deleted);
        self::assertSame(2, $this->deletionAuditCount());
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $targets), 'resource.not_found');
        $this->denied(fn() => $this->deletion->deleteMany($this->base->admin, $targets), 'resource.not_found');
        $this->denied(fn() => $this->deletion->deleteOne($this->base->owner, $one->id, '1'), 'resource.not_found');
        $this->base->accounts->clock->modify('+2 days');
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $targets), 'resource.not_found');
        self::assertSame(2, $this->deletionAuditCount());
        $this->base->connection->executeStatement(
            "UPDATE account SET security_version=security_version+1 WHERE username='Owner'",
        );
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $targets),
            'authentication.no_longer_valid');
        self::assertFalse(
            $this->base->connection->fetchOne(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='write_receipt'",
            ),
        );
    }

    public function testSourceMappingsAndProgrammeExecutionsRequireTheirOwnLifecycleResolution(): void
    {
        $target = $this->base->event();
        $this->base->connection->insert(
            'external_identity',
            [
                'public_uuid' => Identity::create()->bytes(),
                'publication_id' => $this->base->internal($target->id),
                'target_uuid' => $target->id->bytes(),
                'scope_hash' => hash('sha256', 'invented source mapping', true),
                'source_tuple' => '{"schema":"urn:calendify:payload:external-source-tuple:1","data":{}}',
            ],
            [
                'public_uuid' => ParameterType::BINARY,
                'target_uuid' => ParameterType::BINARY,
                'scope_hash' => ParameterType::BINARY,
            ],
        );
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $this->plan($target->id)->targets),
            'deletion.references_require_resolution');
        $calendar = $this->base->calendar();
        // Execution-reference fixture only, not programme type/start authoring acceptance.
        $this->base->connection->insert('collection_run', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $this->base->internal($calendar->id),
            'created_by' => $this->base->accounts->internal($this->base->admin),
            'anchor_date' => '2026-11-01',
            'timezone' => 'UTC',
            'created_at' => '2026-10-25 12:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->denied(fn() => $this->deletion->deleteMany($this->base->owner, $this->plan($calendar->id)->targets),
            'deletion.references_require_resolution');
        self::assertSame(2, $this->rowCount('publication'));
        self::assertSame(1, $this->rowCount('collection_run'));
        self::assertSame(0, $this->rowCount('personal_selection'));
        self::assertSame(1, $this->rowCount('collection_subscription'));
    }

    public function testScopedGrantsAndCredentialReferencesAreRemovedWithCurrentGrantRecipientInvalidation(): void
    {
        $target = $this->base->event();
        $other = $this->base->event('still-public');
        $recipient = $this->base->accounts->active('ScopeRecipient', 'scope-recipient@example.invalid');
        $role = $this->base->accounts->role(['publication.read_private']);
        $roleId = Identity::fromBytes(
            (string) $this->base->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->base->connection, $this->base->accounts->clock])->assign(
            $this->base->admin,
            $recipient->id,
            $roleId,
            TestAccounts::roleVersionFor($this->base->connection, $roleId),
            RoleScope::publication($target->id),
        );
        $current = $this->base->accounts->login->password(
            'ScopeRecipient',
            TestAccounts::PASSWORD,
            $this->base->accounts->address,
        );
        $this->base->connection->insert('api_client_credential', [
            'public_uuid' => Identity::create()->bytes(),
            'account_id' => $this->base->accounts->internal($current),
            'publication_id' => $this->base->internal($target->id),
            'token_hash' => hash('sha256', 'invented credential only', true),
            'security_version' => $current->securityVersion,
            'created_at' => '2026-10-25 12:00:00',
            'expires_at' => '2026-11-25 12:00:00',
        ], ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY]);
        $credential = (string) $this->base->connection->lastInsertId();
        $this->base->connection->insert('api_client_scope', ['credential_id' => $credential, 'action_key' => 'api.read'],
        );
        $this->deletion->deleteMany($this->base->owner, $this->plan($target->id, '2')->targets);
        self::assertSame(0, $this->rowCount('api_client_credential'));
        self::assertSame(0, $this->rowCount('api_client_scope'));
        self::assertSame(
            0,
            (int) $this->base->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE publication_id IS NOT NULL',
            ),
        );
        $this->denied(fn() => $this->base->publications->get($current, $other->id), 'authentication.no_longer_valid');
    }

    public function testAuthorizedOwnerCanEraseHeldContentWithoutInspectingOrReleasingIt(): void
    {
        $target = $this->base->event('held-erasure', 'private');
        InjectedServices::make(Moderation::class, [$this->base->connection, $this->base->accounts->clock])->hold(
            $this->base->admin,
            $target->id,
            '1',
            'Invented held content',
        );
        self::assertNull($this->base->publications->get($this->base->owner, $target->id));
        $this->deletion->deleteMany($this->base->owner, $this->plan($target->id, '2')->targets);
        self::assertSame(0, $this->rowCount('publication'));
        self::assertCount(
            0,
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => \in_array(
                    $event['event'],
                    ['moderation.inspect', 'moderation.release'],
                    true,
                ),
            ),
        );
    }

    public function testConcurrentMarkCannotSurviveACommittedTargetDeletion(): void
    {
        $target = $this->base->event()->id;
        $owner = $this->base->owner;
        $marker = $this->base->admin;
        $this->base->connection->close();
        $results = ParallelWorkers::run([
            static function () use ($owner, $target): string {
                $connection = SyntheticDatabase::connect();
                try {
                    self::deletion($connection)->deleteMany(
                        $owner,
                        (new DeletionPlan([(string) $target => '1']))->targets,
                    );

                    return 'deleted';
                } finally {
                    $connection->close();
                }
            },
            static function () use ($marker, $target): string {
                $connection = SyntheticDatabase::connect();
                try {
                    (new CoreServices($connection, self::clock()))
                        ->personalMarks()->set($marker, $target, 'like', true);

                    return 'marked_before_delete';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        ]);
        self::assertSame('deleted', $results[0]);
        self::assertContains($results[1], ['marked_before_delete', 'resource.not_found']);
        $connection = SyntheticDatabase::connect();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
        $connection->close();
    }

    private static function deletion(Connection $connection): PublicationDeletion
    {
        return InjectedServices::make(
            PublicationDeletion::class,
            [$connection, self::clock(), new TypeRegistry([new EventType(), new CalendarType()])],
        );
    }

    private static function clock(): MockClock
    {
        return new MockClock('2026-10-25T12:00:00+00:00');
    }

    public function testConcurrentIdenticalDeletionHasOneCommitEventAndOneAbsentResult(): void
    {
        $target = $this->base->event()->id;
        $owner = $this->base->owner;
        $this->logDirectory = sys_get_temp_dir() . '/calendify-delete-events-' . bin2hex(random_bytes(8));
        $directory = $this->logDirectory;
        $this->base->connection->close();
        $work = static function () use ($owner, $target, $directory): string {
            $connection = SyntheticDatabase::connect(operationLogger: new JsonFileLogger($directory));
            try {
                $result = self::deletion($connection)->deleteOne($owner, $target, '1');

                return implode(',', $result->deleted);
            } catch (DomainException $failure) {
                return $failure->getMessage();
            } finally {
                $connection->close();
            }
        };
        $results = ParallelWorkers::run([$work, $work]);
        $expected = [(string) $target, 'resource.not_found'];
        sort($expected);
        sort($results);
        self::assertSame($expected, $results);
        $logger = new JsonFileLogger($directory);
        self::assertCount(1, $logger->read(self::clock()->now(), action: 'publication.delete')['items']);
        $connection = SyntheticDatabase::connect();
        try {
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM publication'));
            self::assertFalse(
                $connection->fetchOne(
                    "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='write_receipt'",
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testConcurrentAttachmentEitherPrecedesManagedCleanupOrSeesTheDeletedTarget(): void
    {
        $parent = $this->base->calendar()->id;
        $target = $this->base->event()->id;
        $owner = $this->base->owner;
        $editor = $this->base->editor('AttachmentRacer', ['calendar.manage']);
        $this->marks->set($this->base->admin, $target, 'like', true);
        $this->base->connection->close();
        $results = ParallelWorkers::run([
            static function () use ($owner, $target): string {
                $connection = SyntheticDatabase::connect();
                try {
                    self::deletion($connection)->deleteOne($owner, $target, '1');

                    return 'deleted';
                } finally {
                    $connection->close();
                }
            },
            static function () use ($editor, $parent, $target): string {
                $connection = SyntheticDatabase::connect();
                try {
                    InjectedServices::make(
                        Memberships::class,
                        [$connection, self::clock(), new TypeRegistry([new EventType(), new CalendarType()])],
                    )->attach($editor, Identity::create(), new MembershipDraft($parent, $target), '1');

                    return 'attached';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        ]);
        self::assertSame('deleted', $results[0]);
        self::assertContains($results[1], ['attached', 'resource.not_found']);
        $connection = SyntheticDatabase::connect();
        try {
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_subscription'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM publication'));
        } finally {
            $connection->close();
        }
    }

    public function testConcurrentScopedGrantCannotAppearAfterACommittedDeletion(): void
    {
        $target = $this->base->event()->id;
        $owner = $this->base->owner;
        $grantor = $this->base->admin;
        $recipient = $this->base->accounts->active('GrantRacer', 'grant-racer@example.invalid')->id;
        $role = $this->base->accounts->role(['publication.read_private']);
        $roleId = Identity::fromBytes(
            (string) $this->base->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $this->base->connection->close();
        $results = ParallelWorkers::run([
            static function () use ($owner, $target): string {
                $connection = SyntheticDatabase::connect();
                try {
                    self::deletion($connection)->deleteMany(
                        $owner,
                        (new DeletionPlan([(string) $target => '1']))->targets,
                    );

                    return 'deleted';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
            static function () use ($grantor, $recipient, $roleId, $target): string {
                $connection = SyntheticDatabase::connect();
                try {
                    InjectedServices::make(RoleAssignments::class, [$connection, self::clock()])->assign(
                        $grantor,
                        $recipient,
                        $roleId,
                        TestAccounts::roleVersionFor($connection, $roleId),
                        RoleScope::publication($target),
                    );

                    return 'granted';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        ]);
        $connection = SyntheticDatabase::connect();
        if ('deleted' === $results[0]) {
            self::assertSame('roles.scope_missing', $results[1]);
            self::assertSame(
                0,
                (int) $connection->fetchOne('SELECT COUNT(*) FROM role_assignment WHERE publication_id IS NOT NULL'),
            );
            self::assertFalse($connection->fetchOne('SELECT version FROM publication'));
        } else {
            self::assertSame(['write.precondition_failed', 'granted'], $results);
            self::assertSame(
                1,
                (int) $connection->fetchOne('SELECT COUNT(*) FROM role_assignment WHERE publication_id IS NOT NULL'),
            );
            self::assertSame('2', (string) $connection->fetchOne('SELECT version FROM publication'));
        }
        $connection->close();
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->logs);
        $this->deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $this->marks = (new CoreServices($this->base->connection, $this->base->accounts->clock))->personalMarks();
        $this->members = InjectedServices::make(
            Memberships::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
        if (null !== $this->logDirectory) {
            (new Filesystem())->remove($this->logDirectory);
        }
    }
}
