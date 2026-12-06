<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Operations\Console\ModerationCommand;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class ModerationCommandTest extends TestCase
{
    private PublicationScenario $scenario;
    private RecordingOperationLogger $logs;
    private CoreFactory $factory;
    private CommandTester $command;

    public function testActualCommandsControlBothConstructionsWithoutReadingBodiesOrClearingAuthoredAudience(): void
    {
        foreach (
            [
                'entry' => $this->scenario->event(),
                'collection' => $this->scenario->calendar(),
            ] as $kind => $publication
        ) {
            $before = $this->moderate('status', $publication->id);
            self::assertSame(
                isset($before['discovery_eligible']) ? [
                    'id',
                    'state',
                    'moderation_state',
                    'version',
                    'discovery_eligible',
                ] : ['id', 'state', 'moderation_state', 'version'],
                array_keys($before),
            );
            self::assertSame('clear', $before['moderation_state']);
            self::assertNotNull($this->factory->resources()->find(null, $publication->id));
            $held = $this->moderate(
                'hold',
                $publication->id,
                ['--expected-version' => $before['version'], '--reason' => 'Invented critical review'],
            );
            self::assertSame(['id', 'version', 'warnings'], array_keys($held));
            self::assertNull($this->factory->resources()->find(null, $publication->id));
            self::assertSame(
                'write.conflict',
                $this->moderate(
                    'release',
                    $publication->id,
                    ['--expected-version' => $before['version'], '--reason' => 'Stale decision'],
                    1,
                )['code'],
            );
            $resources = $this->factory->resources();
            $ownerEdit = 'entry' === $kind
                ? $resources->entries->update(
                    $this->scenario->owner,
                    $publication->id,
                    $held['version'],
                    EntryPatch::in('en')->withVisibility('public')->withState('published'),
                )
                : $resources->collections->update(
                    $this->scenario->owner,
                    $publication->id,
                    $held['version'],
                    CollectionPatch::in('en')->withVisibility('public')->withState('published'),
                );
            self::assertNull($this->factory->resources()->find(null, $publication->id));
            self::assertSame('held', $this->moderate('status', $publication->id)['moderation_state']);
            $released = $this->moderate(
                'release',
                $publication->id,
                ['--expected-version' => $ownerEdit->version, '--reason' => 'Invented review completed'],
            );
            self::assertSame($released['version'], $this->moderate('status', $publication->id)['version']);
            self::assertNotNull($this->factory->resources()->find(null, $publication->id));
            self::assertSame(
                'public',
                $this->scenario->connection->fetchOne(
                    'SELECT visibility FROM publication WHERE id=?',
                    [$this->scenario->internal($publication->id)],
                ),
            );
        }
        $reasons = array_values(
            array_filter(
                $this->logs->events(),
                static fn(array $row): bool => \in_array($row['event'], ['moderation.hold', 'moderation.release'], true),
            ),
        );
        self::assertCount(4, $reasons);
        self::assertSame(
            [
                'Invented critical review',
                'Invented review completed',
                'Invented critical review',
                'Invented review completed',
            ],
            array_column($reasons, 'moderationReason'),
        );
        foreach ($reasons as $reason) {
            self::assertNotNull($reason['resourceVersion']);
            self::assertNotNull($reason['accessVersion']);
        }
    }

    /** @param array<string,string> $options
     * @return array<string,mixed>
     */
    private function moderate(string $operation, Identity $id, array $options = [], int $expected = 0): array
    {
        self::assertSame(
            $expected,
            $this->command->execute(
                [
                    'operation' => $operation,
                    'id' => (string) $id,
                    '--administrator' => (string) $this->scenario->admin->id,
                ] + $options,
            ),
        );
        $value = json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($value);

        return $value;
    }

    public function testReasonAndConditionAreRequiredAndInvalidInputHasNoMutation(): void
    {
        $publication = $this->scenario->event();
        self::assertSame(
            'moderation.invalid_input',
            $this->moderate('hold', $publication->id, ['--expected-version' => '1'], 2)['code'],
        );
        self::assertSame(
            'moderation.invalid_input',
            $this->moderate('hold', $publication->id, ['--reason' => 'No condition'], 2)['code'],
        );
        self::assertSame(
            'moderation.invalid_input',
            $this->moderate('hold', $publication->id, ['--expected-version' => '1', '--reason' => ' '], 2)['code'],
        );
        self::assertSame('moderation.invalid_input', $this->moderate('publish', $publication->id, [], 2)['code']);
        self::assertSame('1', $this->scenario->version($publication->id));
        self::assertSame([], $this->logs->matching('moderation.hold'));
    }

    public function testEditorialChoiceIsConditionalAuditedAndIndependentOfAudienceAndHold(): void
    {
        $publication = $this->scenario->calendar('cli-featured');
        self::assertFalse($this->moderate('status', $publication->id)['discovery_eligible']);
        $write = $this->moderate(
            'feature',
            $publication->id,
            ['--expected-version' => '1', '--reason' => 'Synthetic editorial choice'],
        );
        self::assertSame('2', $write['version']);
        self::assertTrue($this->moderate('status', $publication->id)['discovery_eligible']);
        self::assertSame(
            'write.conflict',
            $this->moderate(
                'unfeature',
                $publication->id,
                ['--expected-version' => '1', '--reason' => 'Stale choice'],
                1,
            )['code'],
        );
        self::assertSame(
            '3',
            $this->moderate('unfeature', $publication->id, ['--expected-version' => '2', '--reason' => 'Remove choice'],
            )['version'],
        );
        self::assertFalse($this->moderate('status', $publication->id)['discovery_eligible']);
        self::assertCount(1, $this->logs->matching('discovery.enable', 'success'));
        self::assertCount(1, $this->logs->matching('discovery.disable', 'success'));
        self::assertSame(
            'public',
            $this->scenario->connection->fetchOne(
                'SELECT visibility FROM publication WHERE public_uuid=?',
                [$publication->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testCurrentAdministratorIdentityDoesNotReplaceIndependentModerationPermissions(): void
    {
        $publication = $this->scenario->event();
        $rules = FixturePolicies::roles($this->scenario->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define('calendify.administrator', ['roles.manage']);
        self::assertSame(
            'access.denied',
            $this->moderate(
                'hold',
                $publication->id,
                ['--expected-version' => '1', '--reason' => 'No current action grant'],
                1,
            )['code'],
        );
        self::assertSame('access.denied', $this->moderate('status', $publication->id, [], 1)['code']);
        self::assertSame('1', $this->scenario->version($publication->id));
        self::assertNotNull($this->factory->resources()->find(null, $publication->id));
        self::assertSame([], $this->logs->matching('moderation.hold', 'success'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->scenario = new PublicationScenario($this->logs);
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $application = new Application();
        $application->addCommand(
            new ModerationCommand(
                $this->factory->installation(),
                $this->factory->moderation(),
                $this->factory->moderationInspection(),
                new NullLogger(),
            ),
        );
        $this->command = new CommandTester($application->find('calendify:moderation'));
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
