<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Console\PublicationAudienceCommand;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class PublicationAudienceCommandTest extends TestCase
{
    private PublicationScenario $base;
    private RecordingOperationLogger $logs;
    private CoreFactory $factory;
    private CommandTester $command;

    public function testDefaultAdministratorCannotPublishAndExplicitTargetGrantsUseNormalCasAndAudit(): void
    {
        $event = $this->base->event();
        $other = $this->base->event('other-event');
        self::assertSame('access.denied', $this->change($event->id, 'private', '1', 1)['code']);
        self::assertSame('1', $this->base->version($event->id));
        $grant = $this->grant($event->id, ['event.manage', 'event.publish']);
        $grantedVersion = $this->base->version($event->id);
        $private = $this->change($event->id, 'private', $grantedVersion);
        self::assertSame(['id', 'version', 'warnings'], array_keys($private));
        self::assertSame((int) $grantedVersion + 1, (int) $private['version']);
        self::assertNull($this->factory->resources()->find(null, $event->id));
        self::assertSame('access.denied', $this->change($other->id, 'private', '1', 1)['code']);
        self::assertSame('write.conflict', $this->change($event->id, 'public', '1', 1)['code']);
        $public = $this->change($event->id, 'public', $private['version']);
        self::assertNotNull($this->factory->resources()->find(null, $event->id));
        $audit = $this->logs->matching('publication.update', 'success');
        self::assertSame([$private['version'], $public['version']],
            array_map(strval(...), array_column($audit, 'resourceVersion')));
        $this->factory
            ->roleAssignments()->revoke(
                $this->factory
                    ->installation()->existingAdministrator($this->base->admin->id),
                $grant,
            );
        $revokedVersion = $this->base->version($event->id);
        self::assertSame('access.denied', $this->change($event->id, 'private', $revokedVersion, 1)['code']);
        self::assertSame($revokedVersion, $this->base->version($event->id));
    }

    /** @return array<string,mixed> */
    private function change(Identity $id, string $visibility, string $version, int $exit = 0): array
    {
        self::assertSame(
            $exit,
            $this->command->execute(
                [
                    'id' => (string) $id,
                    'visibility' => $visibility,
                    '--administrator' => (string) $this->base->admin->id,
                    '--expected-version' => $version,
                ],
            ),
        );

        return json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $permissions */
    private function grant(Identity $target, array $permissions): Identity
    {
        $internal = $this->base->accounts->role($permissions);
        $uuid = Identity::fromBytes(
            (string) $this->base->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$internal]),
        );

        return $this->factory
            ->roleAssignments()->assign(
                $this->factory
                    ->installation()->existingAdministrator($this->base->admin->id),
                $this->base->admin->id,
                $uuid,
                TestAccounts::roleVersionFor($this->base->connection, $uuid),
                RoleScope::publication($target),
            );
    }

    public function testDraftLifecycleAndModerationHoldRemainIndependentOfAuthoredVisibility(): void
    {
        $calendar = $this->base->calendar();
        $this->factory->resources()->collections->update(
            $this->base->owner,
            $calendar->id,
            '1',
            CollectionPatch::in('en')->withVisibility('private')->withState('draft'),
        );
        $this->grant($calendar->id, ['calendar.manage']);
        $held = $this->factory
            ->moderation()->hold(
                $this->factory
                    ->installation()->existingAdministrator($this->base->admin->id),
                $calendar->id,
                $this->base->version($calendar->id),
                'Invented moderation reason',
            );
        $write = $this->change($calendar->id, 'public', $held->version);
        $row = $this->base->connection->fetchAssociative(
            'SELECT state,visibility,moderation_state FROM publication WHERE id=?',
            [$this->base->internal($calendar->id)],
        );
        self::assertSame(['state' => 'draft', 'visibility' => 'public', 'moderation_state' => 'held'], $row);
        self::assertSame($write['version'], $this->base->version($calendar->id));
        self::assertNull($this->factory->resources()->find(null, $calendar->id));
        self::assertStringNotContainsString('Invented moderation reason', $this->command->getDisplay());
    }

    public function testMissingAdministratorVersionAndInvalidVisibilityDoNotMutate(): void
    {
        $event = $this->base->event();
        foreach (
            [
                ['id' => (string) $event->id, 'visibility' => 'private', '--expected-version' => '1'],
                [
                    'id' => (string) $event->id,
                    'visibility' => 'private',
                    '--administrator' => (string) $this->base->admin->id,
                ],
                [
                    'id' => (string) $event->id,
                    'visibility' => 'all',
                    '--administrator' => (string) $this->base->admin->id,
                    '--expected-version' => '1',
                ],
            ] as $input
        ) {
            self::assertSame(2, $this->command->execute($input));
            self::assertSame(
                'publication.invalid_input',
                json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['code'],
            );
        }
        self::assertSame('1', $this->base->version($event->id));
    }

    public function testLateRevisionFailureRollsBackAudienceVersionAndAcknowledgement(): void
    {
        $event = $this->base->event();
        $this->grant($event->id, ['event.manage', 'event.publish']);
        $version = $this->base->version($event->id);
        $before = $this->base->connection->fetchAssociative(
            'SELECT visibility,state,version,access_version FROM publication WHERE id=?',
            [$this->base->internal($event->id)],
        );
        $events = $this->logs->matching('publication.update', 'success');
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_audience_revision_failure BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented audience revision failure'; END IF; END",
        );
        try {
            self::assertSame(
                'publication.operation_refused',
                $this->change($event->id, 'private', $version, 1)['code'],
            );
            self::assertSame(
                $before,
                $this->base->connection->fetchAssociative(
                    'SELECT visibility,state,version,access_version FROM publication WHERE id=?',
                    [$this->base->internal($event->id)],
                ),
            );
            self::assertSame($events, $this->logs->matching('publication.update', 'success'));
        } finally {
            $this->base->connection->executeStatement('DROP TRIGGER invented_audience_revision_failure');
        }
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
        $this->factory = new CoreFactory($this->base->connection, $this->base->accounts->clock);
        $application = new Application();
        $application->addCommand(
            new PublicationAudienceCommand(
                $this->factory->installation(), $this->factory->resources(), new NullLogger(),
            ),
        );
        $this->command = new CommandTester($application->find('calendify:publication:audience'));
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
