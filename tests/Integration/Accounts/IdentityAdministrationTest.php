<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\AccountAdministrationInterface;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\RoleDefinitionsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Access\KnownActions;
use Calendify\Core\Module\Accounts\Console\AccountAdministrationCommand;
use Calendify\Core\Module\Accounts\Console\RoleAdministrationCommand;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Doctrine\DBAL\DriverManager;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class IdentityAdministrationTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;
    private AccountAdministrationInterface $accounts;
    private RoleDefinitionsInterface $roles;
    private RecordingOperationLogger $logs;

    public function testRestrictedMetadataAndPagesRequireCurrentAdministratorPermission(): void
    {
        $alice = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $this->denied(fn() => $this->accounts->accounts($alice), 'access.denied');
        $this->denied(fn() => $this->accounts->account($alice, $this->scenario->admin->id), 'access.denied');
        $this->denied(fn() => $this->roles->page($alice), 'access.denied');
        $first = $this->accounts->accounts($this->scenario->admin, limit: 2);
        self::assertCount(2, $first->items);
        self::assertNotNull($first->next);
        $second = $this->accounts->accounts($this->scenario->admin, $first->next, 2);
        self::assertCount(2, $second->items);
        self::assertNull($second->next);
        $ids = array_map(static fn($item): string => (string) $item->id, [...$first->items, ...$second->items]);
        $expected = array_map(
            strval(...),
            [$this->scenario->admin->id, $this->scenario->owner->id, $alice->id, $this->scenario->publisher],
        );
        sort($ids);
        sort($expected);
        self::assertSame($expected, $ids);
        $managed = $this->accounts->account($this->scenario->admin, $this->scenario->publisher);
        self::assertSame('managed', $managed->kind);
        self::assertSame('', $managed->username);
        $view = $this->accounts->account($this->scenario->admin, $alice->id);
        self::assertSame(['id', 'username', 'kind', 'state', 'version'], array_keys(get_object_vars($view)));
        self::assertSame('Alice', $view->username);
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testBlockAndEnableInvalidateOldAssertionsAndUseCurrentVersion(): void
    {
        $fixture = $this->scenario->accounts;
        $alice = $fixture->active('Alice', 'alice@example.invalid');
        $before = $this->accounts->account($this->scenario->admin, $alice->id);
        $blocked = $this->accounts->state(
            $this->scenario->admin,
            $alice->id,
            $before->version,
            false,
            'Synthetic moderation decision',
        );
        self::assertSame('blocked', $blocked->state);
        $this->denied(fn() => $this->factory->resources()->accounts->current($alice), 'authentication.no_longer_valid');
        $this->denied(
            fn() => $this->accounts->state($this->scenario->admin, $alice->id, $before->version, true, 'Stale'),
            'write.precondition_failed',
        );
        $enabled = $this->accounts->state(
            $this->scenario->admin,
            $alice->id,
            $blocked->version,
            true,
            'Synthetic review complete',
        );
        self::assertSame('active', $enabled->state);
        $this->denied(fn() => $this->factory->resources()->accounts->current($alice), 'authentication.no_longer_valid');
        $fresh = $fixture->login->password('Alice', TestAccounts::PASSWORD, $fixture->address);
        self::assertSame($enabled->version, $this->factory->resources()->accounts->settings($fresh)->version);
        self::assertCount(
            2,
            array_filter($this->logs->events(), static fn(array $event): bool => 'account.status' === $event['event']),
        );
    }

    public function testStatusCannotActivatePendingReservationOrBlockTheLastAdministrator(): void
    {
        $fixture = $this->scenario->accounts;
        $fixture->registration->request(
            new RegistrationInput('Pending', 'pending@example.invalid', TestAccounts::PASSWORD),
            $fixture->address,
        );
        $pending = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne("SELECT public_uuid FROM account WHERE username='Pending'"),
        );
        $view = $this->accounts->account($this->scenario->admin, $pending);
        $this->denied(
            fn() => $this->accounts->state(
                $this->scenario->admin,
                $pending,
                $view->version,
                true,
                'Cannot replace confirmation',
            ),
            'account.activation_required',
        );
        $admin = $this->accounts->account($this->scenario->admin, $this->scenario->admin->id);
        $this->denied(
            fn() => $this->accounts->state(
                $this->scenario->admin,
                $admin->id,
                $admin->version,
                false,
                'Would remove final administrator',
            ),
            'roles.last_administrator',
        );
        self::assertEquals($admin, $this->accounts->account($this->scenario->admin, $admin->id));
        self::assertCount(
            0,
            array_filter($this->logs->events(), static fn(array $event): bool => 'account.status' === $event['event']),
        );
    }

    public function testConfiguredPermissionRemovalAppliesToAnOtherwiseValidCurrentAssertion(): void
    {
        $fixture = $this->scenario->accounts;
        $alice = $fixture->active('Alice', 'alice@example.invalid');
        $internal = $fixture->role(['publisher.create'], 'example.creators');
        $uuid = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$internal]),
        );
        $role = $this->roles->get($this->scenario->admin, $uuid);
        $this->factory
            ->roleAssignments()->assign(
                $this->scenario->admin,
                $alice->id,
                $role->id,
                $role->version,
                RoleScope::global(),
            );
        $fresh = $fixture->login->password('Alice', TestAccounts::PASSWORD, $fixture->address);
        $publisher = $this->factory->resources()->accounts->createManaged($fresh, 'Before permission removal');
        self::assertSame('1', $publisher->version);
        $this->rules()->define('example.creators', []);
        $updated = $this->roles->get($this->scenario->admin, $role->id);
        self::assertNotSame($role->version, $updated->version);
        self::assertSame([], $updated->permissions);
        self::assertEquals($alice->id, $this->factory->resources()->accounts->current($fresh)->id);
        $this->denied(fn() => $this->factory->resources()->accounts->createManaged($fresh, 'Denied'), 'access.denied');
        self::assertSame(
            1,
            (int) $this->scenario->connection->fetchOne(
                "SELECT COUNT(*) FROM account WHERE kind='managed' AND created_by=?",
                [$fixture->internal($alice)],
            ),
        );
    }

    /** Returns mutable configuration belonging only to this synthetic fixture. */
    private function rules(): SyntheticRoleRules
    {
        $rules = FixturePolicies::roles($this->scenario->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);

        return $rules;
    }

    public function testRoleConsentConflictIdempotentAssignmentAndInvalidAdministratorConfigurationHaveNoEffects(): void
    {
        $fixture = $this->scenario->accounts;
        $target = $fixture->active('Assigned', 'assigned@example.invalid');
        $internal = $fixture->role(['event.manage', 'event.manage'], 'example.editors');
        $uuid = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$internal]),
        );
        $role = $this->roles->get($this->scenario->admin, $uuid);
        self::assertSame(['event.manage'], $role->permissions);
        $assignments = $this->factory->roleAssignments();
        $assigned = $assignments->assign(
            $this->scenario->admin,
            $target->id,
            $uuid,
            $role->version,
            RoleScope::global(),
        );
        self::assertEquals(
            $assigned,
            $assignments->assign($this->scenario->admin, $target->id, $uuid, $role->version, RoleScope::global()),
        );
        $this->rules()->define('example.editors', []);
        $before = $this->scenario->connection->fetchAllAssociative('SELECT * FROM role_assignment ORDER BY id');
        $this->denied(
            fn() => $assignments->assign(
                $this->scenario->admin,
                $target->id,
                $uuid,
                $role->version,
                RoleScope::global(),
            ),
            'roles.definition_conflict',
        );
        $invalid = RoleRules::builtins();
        $invalid['calendify.administrator'] = [];
        try {
            new RoleRules($invalid);
            self::fail('Configuration cannot remove the required administrator capability.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('roles.administrator_required', $failure->getMessage());
        }
        self::assertSame(
            $before,
            $this->scenario->connection->fetchAllAssociative('SELECT * FROM role_assignment ORDER BY id'),
        );
    }

    public function testRoleKeysAndPermissionsAreClosedAndCaseSensitive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('roles.unknown_permission');
        new RoleRules(['example.invalid' => ['publication.*']]);
    }

    public function testActualCLIUsesCurrentCoreStatusAndDefinitionsWithoutPrivatePayloads(): void
    {
        $alice = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $account = new CommandTester(
            new AccountAdministrationCommand($this->factory->installation(), $this->accounts, new NullLogger()),
        );
        $admin = ['--administrator' => (string) $this->scenario->admin->id];
        self::assertSame(0, $account->execute($admin + ['operation' => 'show', 'id' => (string) $alice->id]));
        $view = json_decode($account->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['id', 'username', 'kind', 'state', 'version'], array_keys($view));
        self::assertSame(
            0,
            $account->execute(
                $admin + [
                    'operation' => 'block',
                    'id' => (string) $alice->id,
                    '--expected-version' => $view['version'],
                    '--reason' => 'Invented CLI review',
                ],
            ),
        );
        self::assertSame('blocked', json_decode($account->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['state']);
        $roles = new CommandTester(
            new RoleAdministrationCommand(
                $this->factory->installation(),
                $this->roles,
                $this->factory->roleAssignments(),
                new NullLogger(),
                new KnownActions(new TypeRegistry([
                    new EventType(),
                    new CalendarType(),
                ])),
            ),
        );
        self::assertSame(0, $roles->execute(['operation' => 'actions']));
        $known = array_column(json_decode($roles->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['actions'], null, 'action');
        self::assertNotNull($known['roles.manage']['description']);
        self::assertSame([['type' => 'calendify.event', 'purpose' => 'create']], $known['event.create']['types']);
        $provider = $this->scenario->role('calendify.provider');
        self::assertSame(0, $roles->execute($admin + ['operation' => 'show', 'id' => (string) $provider]));
        $role = json_decode($roles->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['publisher.create'], $role['permissions']);
        self::assertSame(0, $roles->execute($admin + ['operation' => 'show', 'id' => $role['id']]));
        self::assertSame($role, json_decode($roles->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame(
            1,
            $account->execute(
                ['operation' => 'show', 'id' => (string) $alice->id, '--administrator' => (string) $alice->id],
            ),
        );
        self::assertStringNotContainsString('alice@example.invalid', $account->getDisplay());
        self::assertSame(
            0,
            $roles->execute(
                $admin + [
                    'operation' => 'assign',
                    'id' => (string) $this->scenario->owner->id,
                    '--role' => (string) $provider,
                    '--expected-version' => $role['version'],
                ],
            ),
        );
        self::assertIsString(json_decode($roles->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['assignment']);
        self::assertSame(2, $roles->execute($admin + ['operation' => 'create', 'id' => 'example.invalidcli']));
    }

    public function testRoleReadsUseCurrentConsumerConfigurationWithStableCatalogueIdentity(): void
    {
        $internal = $this->scenario->accounts->role(['event.manage'], 'example.current');
        $uuid = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$internal]),
        );
        $before = $this->roles->get($this->scenario->admin, $uuid);
        $parameters = $this->scenario->connection->getParams();
        $parameters['calendify_role_rules'] = new RoleRules(
            RoleRules::builtins() + ['example.current' => []],
        );
        $connection = DriverManager::getConnection($parameters);
        try {
            $current = (new CoreFactory($connection, $this->scenario->accounts->clock))
                ->roleDefinitions()->get($this->scenario->admin, $uuid);
            self::assertEquals($before->id, $current->id);
            self::assertSame($before->label, $current->label);
            self::assertNotSame($before->version, $current->version);
            self::assertSame([], $current->permissions);
            self::assertSame(['event.manage'], $this->roles->get($this->scenario->admin, $uuid)->permissions);
        } finally {
            $connection->close();
        }
    }

    public function testConfiguredDefaultProviderRoleEnablesFutureRegistrations(): void
    {
        $this->rules()->selectDefaults(['calendify.provider']);
        $automatic = $this->scenario->accounts->active('Automatic', 'automatic@example.invalid');
        $publisher = $this->factory->resources()->accounts->createManaged($automatic, 'Automatically enabled Provider');
        $view = $this->factory->resources()->accounts->profile($automatic, $publisher->id);
        self::assertNotNull($view);
        self::assertSame('Automatically enabled Provider', $view->displayName);
        $this->rules()->selectDefaults([]);
        $ordinary = $this->scenario->accounts->active('Ordinary', 'ordinary@example.invalid');
        $this->denied(
            fn() => $this->factory->resources()->accounts->createManaged($ordinary, 'No configured provider role'),
            'access.denied',
        );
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
        $this->accounts = $this->factory->accountAdministration();
        $this->roles = $this->factory->roleDefinitions();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
