<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\ModerationInspection as ModerationQueries;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\SchemaMigrations;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PublicationSetupTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private AuthenticatedAccount $admin;
    private AuthenticatedAccount $owner;
    private Identity $publisher;
    private TypeRegistry $types;
    private Publications $publications;
    private RecordingOperationLogger $logs;

    public function testCalendarContextCreatesAnEventAndMembershipInOneOperation(): void
    {
        $calendar = $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.calendar', 'en', 'Invented context calendar', 'context-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
            ),
        );
        $event = $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.event', 'en', 'Invented contextual event', 'context-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', time: FixedTimeDefinition::date(
                    '2026-11-01',
                ), context: $calendar->id, contextVersion: $calendar->version,
            ),
        );
        $placements = $this->connection->fetchAllAssociative(
            'SELECT parent.public_uuid parent_uuid,child.public_uuid child_uuid FROM collection_item item JOIN publication parent ON parent.id=item.collection_id JOIN publication child ON child.id=item.child_id',
        );
        self::assertCount(1, $placements);
        self::assertSame($calendar->id->bytes(), $placements[0]['parent_uuid']);
        self::assertSame($event->id->bytes(), $placements[0]['child_uuid']);
        self::assertNull(
            $this->connection->fetchOne(
                'SELECT canonical_schedule_id FROM content WHERE id=(SELECT id FROM publication WHERE public_uuid=?)',
                [$event->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame('2', $this->publications->get($this->owner, $calendar->id)?->version);
    }

    public function testInstallerRepeatPreservesNamespaceRoleEditsAndNoDefaultAccounts(): void
    {
        $installer = InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock]);
        $before = $installer->install();
        $versions = $this->connection->fetchFirstColumn(
            'SELECT version FROM calendify_migration_versions ORDER BY version',
        );
        $this->connection->executeStatement(
            "UPDATE role SET label='Operator customized label' WHERE role_key='calendify.provider'",
        );
        self::assertSame((string) $before, (string) $installer->install());
        self::assertSame(
            'Operator customized label',
            $this->connection->fetchOne("SELECT label FROM role WHERE role_key='calendify.provider'"),
        );
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='user'"));
        self::assertNotEmpty($versions);
        self::assertSame(
            $versions,
            $this->connection->fetchFirstColumn('SELECT version FROM calendify_migration_versions ORDER BY version'),
        );
    }

    public function testBootstrapDoesNotReopenAfterEveryGrantIsRemoved(): void
    {
        $this->connection->executeStatement('DELETE FROM role_assignment');
        $this->denied(
            fn() => InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])
                ->claimFirstAdministrator($this->owner->id),
            'setup.bootstrap_closed',
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT bootstrap_complete FROM core_installation'));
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

    public function testUnknownOrIncompleteSchemaRefusesUseAndAutomaticDowngrade(): void
    {
        $this->connection->insert('calendify_migration_versions', ['version' => 'Unknown\\FutureMigration']);
        $this->denied(fn() => InjectedServices::make(SchemaMigrations::class, [$this->connection])->migrate(),
            'installation.unsupported_schema');
        $this->denied(fn() => $this->publications->get(null, Identity::create()),
            'installation.unsupported_or_incomplete_schema');
    }

    public function testGrantReplayDoesNotBumpAgainAndRevokeInvalidatesOldContext(): void
    {
        $recipient = $this->accounts->active('Reader', 'reader@example.invalid');
        $roles = InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock]);
        $id = $roles->assign(
            $this->admin,
            $recipient->id,
            $this->role('calendify.provider'),
            TestAccounts::roleVersionFor($this->connection, $this->role('calendify.provider')),
            RoleScope::global(),
        );
        $fresh = $this->login('Reader');
        self::assertSame('3', $fresh->securityVersion);
        self::assertSame(
            (string) $id,
            (string) $roles->assign(
                $this->admin,
                $recipient->id,
                $this->role('calendify.provider'),
                TestAccounts::roleVersionFor($this->connection, $this->role('calendify.provider')),
                RoleScope::global(),
            ),
        );
        self::assertSame('3', $this->login('Reader')->securityVersion);
        $this->denied(
            fn() => $roles->assign(
                $fresh,
                $fresh->id,
                $this->role('calendify.administrator'),
                TestAccounts::roleVersionFor($this->connection, $this->role('calendify.administrator')),
                RoleScope::global(),
            ),
            'access.denied',
        );
        $roles->revoke($this->admin, $id);
        $this->denied(
            fn() => InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->createManaged(
                $fresh,
                'Denied stale user',
            ),
            'authentication.no_longer_valid',
        );
        $this->denied(
            fn() => InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->createManaged(
                $this->login('Reader'),
                'Denied revoked user',
            ),
            'access.denied',
        );
    }

    public function testStandaloneEventPersistsItsOwnTimeAndNoHiddenCalendar(): void
    {
        $result = $this->publications->create($this->owner, $this->event('event-one'));
        $view = $this->publications->get(null, $result->id);
        self::assertSame('Invented event', $view?->title);
        self::assertSame('2026-11-01', $view->rules[0]['startDate']);
        self::assertSame('2026-11-02', $view->rules[0]['endDate']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertNull(
            $this->connection->fetchOne("SELECT main_collection_id FROM publication WHERE kind='content'"),
        );
    }

    private function event(string $slug, string $visibility = 'public'): PublicationDraft
    {
        return new PublicationDraft(
            $this->publisher, 'calendify.event', 'en', 'Invented event', $slug,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}', $visibility, 'published',
            FixedTimeDefinition::date('2026-11-01'), body: 'Invented private body',
        );
    }

    public function testPublicationAudienceAndManageAreIndependentOfPrivateRead(): void
    {
        $private = $this->publications->create($this->owner, $this->event('private-one', 'private'));
        self::assertNull($this->publications->get(null, $private->id));
        self::assertNotNull($this->publications->get($this->owner, $private->id));
        self::assertNull($this->publications->get($this->admin, $private->id));
        $registered = $this->publications->create($this->owner, $this->event('registered-one', 'registered'));
        self::assertNull($this->publications->get(null, $registered->id));
        self::assertNotNull($this->publications->get($this->admin, $registered->id));
    }

    public function testStandaloneAuthorNeedsNoCalendarCreateManageOrPublishPermission(): void
    {
        $writer = $this->accounts->active('Writer', 'writer@example.invalid');
        $internal = $this->accounts->role(['event.create', 'event.publish', 'publication.read_private']);
        $role = Identity::fromBytes(
            (string) $this->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$internal]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $writer->id,
            $role,
            TestAccounts::roleVersionFor($this->connection, $role),
            RoleScope::publisher($this->publisher),
        );
        $result = $this->publications->create($this->login('Writer'), $this->event('no-calendar-rights'));
        self::assertNotNull($this->publications->get(null, $result->id));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection'));
    }

    public function testCalendarAutoFollowAndOwnMarksCannotBeReadOrRemovedThroughEditorialAuthority(): void
    {
        $calendar = $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.calendar', 'en', 'Invented calendar', 'private-marks',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        $marks = (new CoreServices($this->connection, $this->accounts->clock))->personalMarks();
        self::assertTrue($marks->has($this->owner, $calendar->id, 'follow'));
        self::assertFalse($marks->has($this->admin, $calendar->id, 'follow'));
        $marks->set($this->admin, $calendar->id, 'follow', false);
        self::assertTrue($marks->has($this->owner, $calendar->id, 'follow'));
        $marks->set($this->owner, $calendar->id, 'follow', true);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_subscription'));
        $marks->set($this->admin, $calendar->id, 'follow', true);
        $marks->set($this->owner, $calendar->id, 'follow', false);
        self::assertTrue($marks->has($this->admin, $calendar->id, 'follow'));
        self::assertFalse($marks->has($this->owner, $calendar->id, 'follow'));
    }

    public function testModerationSeparatesHoldStatusInspectionAndRelease(): void
    {
        $event = $this->publications->create($this->owner, $this->event('held-one', 'private'));
        $moderation = InjectedServices::make(Moderation::class, [$this->connection, $this->accounts->clock]);
        $queries = InjectedServices::make(
            ModerationQueries::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $held = $moderation->hold($this->admin, $event->id, '1', 'Invented review reason');
        self::assertSame('2', $held->version);
        $audit = $this->logs->matching('moderation.hold')[0] ?? null;
        self::assertIsArray($audit);
        self::assertSame('2', (string) $audit['resourceVersion']);
        self::assertSame('2', (string) $audit['accessVersion']);
        self::assertSame('Invented review reason', $audit['moderationReason']);
        self::assertNull($this->publications->get($this->owner, $event->id));
        $status = $queries->status($this->owner, $event->id);
        self::assertSame(['id', 'state', 'moderationState', 'version', 'discoveryEligible'],
            array_keys(get_object_vars($status)));
        self::assertSame('held', $status->moderationState);
        $statusEvents = $this->logs->matching('moderation.status', 'success');
        self::assertCount(1, $statusEvents, 'The ordinary read emits its actual audit before returning.');
        self::assertSame((string) $this->owner->id, $statusEvents[0]['actor']);
        self::assertSame((string) $event->id, $statusEvents[0]['resource']);
        self::assertSame('2', $statusEvents[0]['resourceVersion']);
        self::assertSame('2', $statusEvents[0]['accessVersion']);
        self::assertFalse($this->connection->isTransactionActive());
        $this->denied(fn() => $moderation->release($this->owner, $event->id, '2', 'Owner cannot clear'),
            'access.denied',
        );
        $this->denied(fn() => $queries->inspectHeld($this->admin, $event->id, 'Admin has no inspection'),
            'access.denied');
        $inspector = $this->accounts->active('Inspector', 'inspector@example.invalid');
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $inspector->id,
            $this->role('calendify.moderator_inspector'),
            TestAccounts::roleVersionFor($this->connection, $this->role('calendify.moderator_inspector')),
            RoleScope::global(),
        );
        self::assertSame(
            'Invented private body',
            $queries->inspectHeld($this->login('Inspector'), $event->id, 'Explicit inspection purpose')->body,
        );
        $moderation->release($this->admin, $event->id, '2', 'Reviewed release');
        self::assertNotNull($this->publications->get($this->owner, $event->id));
        $inspections = $this->logs->matching('moderation.inspect');
        self::assertCount(1, $inspections);
        self::assertSame('Explicit inspection purpose', $inspections[0]['moderationReason']);
    }

    public function testOwnerRepublishCannotReleaseHoldAndScalarEditPreservesUnknownPayload(): void
    {
        $event = $this->publications->create($this->owner, $this->event('opaque-one'));
        $this->connection->executeStatement(
            'UPDATE content SET attributes=?',
            ['{"schema":"urn:calendify:payload:content-event:99","data":{"future":[]}}'],
        );
        $before = $this->connection->fetchOne('SELECT attributes FROM content');
        $digest = $this->connection->fetchOne('SELECT temporal_digest FROM time_rule');
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $edits->update($this->owner, $event->id, '1', EntryPatch::in('en')->withTitle('Renamed safely'));
        self::assertSame($before, $this->connection->fetchOne('SELECT attributes FROM content'));
        self::assertSame($digest, $this->connection->fetchOne('SELECT temporal_digest FROM time_rule'));
        InjectedServices::make(Moderation::class, [$this->connection, $this->accounts->clock])->hold(
            $this->admin,
            $event->id,
            '2',
            'Keep hold',
        );
        $edits->update(
            $this->owner,
            $event->id,
            '3',
            EntryPatch::in('en')->withVisibility('public')->withState('published'),
        );
        self::assertNull($this->publications->get(null, $event->id));
        self::assertSame('held', $this->connection->fetchOne('SELECT moderation_state FROM publication'));
    }

    public function testLocalizedFieldsFallbackIndependentlyAndEmptyBodySuppressesFallback(): void
    {
        $event = $this->publications->create($this->owner, $this->event('localized-one'));
        $internal = $this->connection->fetchOne('SELECT id FROM publication');
        $this->connection->insert(
            'publication_text',
            ['publication_id' => $internal, 'locale' => 'de', 'title' => 'Erfundener Titel', 'body' => null],
        );
        $view = $this->publications->get(null, $event->id, 'de-DE');
        self::assertSame('Erfundener Titel', $view?->title);
        self::assertSame('Invented private body', $view->body);
        $this->connection->update('publication_text', ['body' => ''], ['publication_id' => $internal, 'locale' => 'de'],
        );
        self::assertSame('', $this->publications->get(null, $event->id, 'de-DE')?->body);
    }

    public function testDisabledTypeKeepsBaselineDataButRejectsUnsupportedEditing(): void
    {
        $event = $this->publications->create($this->owner, $this->event('disabled-one'));
        $disabled = new TypeRegistry([new CalendarType()]);
        $view = InjectedServices::make(Publications::class, [$this->connection, $this->accounts->clock, $disabled])
            ->get(null, $event->id);
        self::assertFalse($view?->typeAvailable);
        self::assertSame('Invented event', $view->title);
        $this->denied(
            fn() => InjectedServices::make(
                PublicationEdits::class,
                [$this->connection, $this->accounts->clock, $disabled],
            )->update($this->owner, $event->id, '1', EntryPatch::in('en')->withTitle('Not rewritten')),
            'type.unavailable',
        );
    }

    public function testCalendarDefinitionUsesSameRegistryAndAuthoritativeQuota(): void
    {
        $limited = InjectedServices::make(
            Publications::class,
            [$this->connection, $this->accounts->clock, $this->types, 1],
        );
        $draft = fn(string $slug): PublicationDraft => new PublicationDraft(
            $this->publisher, 'calendify.calendar', 'en', 'Invented calendar', $slug,
            '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
        );
        $first = $limited->create($this->owner, $draft('calendar-one'));
        self::assertSame(PublicationKind::Collection, $limited->get(null, $first->id)?->kind);
        $this->denied(fn() => $limited->create($this->owner, $draft('calendar-two')), 'limits.collections_exhausted');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection'));
    }

    public function testItemLocalHoldAppliesWithoutAnAncestorVeto(): void
    {
        $parent = $this->publications->create($this->owner, $this->event('canonical-parent'));
        $schedule = $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.calendar', 'en', 'Invented schedule', 'canonical-schedule',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        $child = $this->publications->create($this->owner, $this->event('canonical-leaf'));
        $id = fn(Identity $uuid): string => (string) $this->connection->fetchOne(
            'SELECT id FROM publication WHERE public_uuid=?',
            [$uuid->bytes()],
            [ParameterType::BINARY],
        );
        // Set canonical references directly to isolate the item-local read policy.
        // This proves current read policy, not a schedule-authoring operation.
        $this->connection->update('collection', ['context_content_id' => $id($parent->id)], ['id' => $id($schedule->id)],
        );
        $this->connection->update('content', ['canonical_schedule_id' => $id($schedule->id)], ['id' => $id($child->id)],
        );
        self::assertNotNull($this->publications->get(null, $child->id));
        InjectedServices::make(Moderation::class, [$this->connection, $this->accounts->clock])->hold(
            $this->admin,
            $parent->id,
            '1',
            'Canonical ancestor hold',
        );
        self::assertNotNull($this->publications->get(null, $child->id));
        self::assertNotNull($this->publications->get($this->owner, $child->id));
        self::assertNull($this->publications->get(null, $parent->id));
        InjectedServices::make(Moderation::class, [$this->connection, $this->accounts->clock])->hold(
            $this->admin,
            $child->id,
            '1',
            'The child has its own hold',
        );
        self::assertNull($this->publications->get(null, $child->id));
        self::assertNull($this->publications->get($this->owner, $child->id));
    }

    public function testInspectionLogFailureDoesNotReturnAHeldBody(): void
    {
        $event = $this->publications->create($this->owner, $this->event('audit-held', 'private'));
        InjectedServices::make(Moderation::class, [$this->connection, $this->accounts->clock])->hold(
            $this->admin,
            $event->id,
            '1',
            'Audit required',
        );
        $inspector = $this->accounts->active('Inspector', 'inspector@example.invalid');
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $inspector->id,
            $this->role('calendify.moderator_inspector'),
            TestAccounts::roleVersionFor($this->connection, $this->role('calendify.moderator_inspector')),
            RoleScope::global(),
        );
        $inspector = $this->login('Inspector');
        $directory = sys_get_temp_dir() . '/calendify-held-inspection-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        file_put_contents($directory . '/retained', 'unchanged');
        symlink(
            $directory . '/retained',
            $directory . '/activity-' . $this->accounts->clock
                ->now()->format('Y-m-d') . '.jsonl',
        );
        $other = SyntheticDatabase::connect(operationLogger: new JsonFileLogger($directory));
        $previous = ini_set('error_log', $directory . '/errors');
        try {
            InjectedServices::make(ModerationQueries::class, [$other, $this->accounts->clock, $this->types])
                ->inspectHeld($inspector, $event->id, 'Inspection cannot bypass its required log');
            self::fail('A held body escaped without its required inspection log.');
        } catch (RuntimeException $failure) {
            self::assertSame('moderation.inspection_log_unavailable', $failure->getMessage());
            self::assertSame([], $this->logs->matching('moderation.inspect'));
            self::assertFalse($other->isTransactionActive());
            self::assertSame('held', $this->connection->fetchOne('SELECT moderation_state FROM publication'));
            self::assertSame('2', (string) $this->connection->fetchOne('SELECT version FROM publication'));
            self::assertSame('unchanged', file_get_contents($directory . '/retained'));
            $errors = file_get_contents($directory . '/errors');
            self::assertIsString($errors);
            self::assertStringContainsString('calendify.operation_log_write_failed', $errors);
            self::assertStringNotContainsString('held body', $errors);
        } finally {
            ini_set('error_log', $previous);
            $other->close();
            foreach (glob($directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testTimeVersionMismatchRollsBackWholeEvent(): void
    {
        $this->connection->update('core_installation', ['time_data_version' => 'different-public-version'], ['id' => 1],
        );
        $this->denied(fn() => $this->publications->create($this->owner, $this->event('not-created')),
            'time.data_upgrade_required');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM content'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
        $initial = $this->accounts->active('Admin', 'admin@example.invalid');
        $this->admin = InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])
            ->claimFirstAdministrator($initial->id);
        $owner = $this->accounts->active('Owner', 'owner@example.invalid');
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $owner->id,
            $this->role('calendify.provider'),
            TestAccounts::roleVersionFor($this->connection, $this->role('calendify.provider')),
            RoleScope::global(),
        );
        $this->owner = $this->login('Owner');
        $this->publisher = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])
            ->createManaged($this->owner, 'Invented event publisher')->id;
        $this->types = new TypeRegistry([new EventType(), new CalendarType()]);
        $this->publications = InjectedServices::make(
            Publications::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
    }

    private function role(string $key): Identity
    {
        return Identity::fromBytes(
            (string) $this->connection->fetchOne('SELECT public_uuid FROM role WHERE role_key=?', [$key]),
        );
    }

    private function login(string $username): AuthenticatedAccount
    {
        return $this->accounts->login->password($username, TestAccounts::PASSWORD, $this->accounts->address);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
