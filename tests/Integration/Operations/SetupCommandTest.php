<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Operations\Console\SetupCommand;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

final class SetupCommandTest extends TestCase
{
    private Connection $connection;
    private Installer $installer;
    private RoleAssignments $roles;
    private CommandTester $command;
    private MockClock $clock;

    /** @return iterable<string, array{string}> */
    public static function invalidAdministrators(): iterable
    {
        foreach (['blocked', 'permission-revoked', 'assignment-revoked', 'integration'] as $state) {
            yield $state => [$state];
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidArguments(): iterable
    {
        yield 'unknown operation' => [['operation' => 'invented']];
        yield 'claim missing account' => [['operation' => 'claim-administrator']];
        yield 'invalid identity' => [['operation' => 'claim-administrator', 'account' => 'invented']];
        yield 'extra install argument' => [
            [
                'operation' => 'install',
                'account' => '019a1000-0000-7000-8000-000000000001',
            ],
        ];
        yield 'grant missing target' => [
            [
                'operation' => 'grant-provider',
                'account' => '019a1000-0000-7000-8000-000000000001',
            ],
        ];
    }

    public function testInstallAndRepeatPreserveOperatorConfiguration(): void
    {
        self::assertSame(0, $this->command->execute(['operation' => 'install']));
        $first = json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('installed', $first['status']);
        $this->connection->executeStatement(
            "UPDATE role SET label='Invented operator label' WHERE role_key='calendify.provider'",
        );
        self::assertSame(0, $this->command->execute(['operation' => 'install']));
        self::assertSame($first, json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
        SyntheticDatabase::assertMigrations($this->connection);
        self::assertSame(
            'Invented operator label',
            $this->connection->fetchOne("SELECT label FROM role WHERE role_key='calendify.provider'"),
        );
    }

    public function testProviderGrantNeverSilentlyClaimsAdministrator(): void
    {
        $this->installer->install();
        $user = (new TestAccounts($this->connection))->active('Operator', 'operator@example.invalid');
        self::assertSame(
            1,
            $this->command->execute(
                ['operation' => 'grant-provider', 'account' => (string) $user->id, 'target' => (string) $user->id],
            ),
        );
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT bootstrap_complete FROM core_installation'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM role_assignment'));
    }

    public function testExplicitClaimAndProviderGrantAllowAuthoringAndSafeReplay(): void
    {
        $this->installer->install();
        $accounts = new TestAccounts($this->connection);
        $user = $accounts->active('Operator', 'operator@example.invalid');
        self::assertSame(
            0,
            $this->command->execute(['operation' => 'claim-administrator', 'account' => (string) $user->id]),
        );
        $actor = $this->installer->existingAdministrator($user->id);
        $publishingAccounts = InjectedServices::make(Accounts::class, [$this->connection, $this->clock]);
        $this->denied(fn() => $publishingAccounts->createManaged($actor, 'Not granted'), 'access.denied');
        $arguments = ['operation' => 'grant-provider', 'account' => (string) $user->id, 'target' => (string) $user->id];
        self::assertSame(0, $this->command->execute($arguments));
        $result = json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('provider_granted', $result['status']);
        $this->denied(fn() => $publishingAccounts->createManaged($actor, 'Old security assertion'),
            'authentication.no_longer_valid');
        $current = $this->installer->existingAdministrator($user->id);
        self::assertSame('1', $publishingAccounts->createManaged($current, 'Invented publisher')->version);
        self::assertSame(0, $this->command->execute($arguments));
        self::assertSame($result, json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame(
            $current->securityVersion,
            $this->installer->existingAdministrator($user->id)->securityVersion,
        );
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core denial.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testPendingAccountCannotClaimAndAnotherAccountCannotReplaceFirstAdministrator(): void
    {
        $this->installer->install();
        $accounts = new TestAccounts($this->connection);
        $accounts->registration->request(
            new RegistrationInput('Pending', 'pending@example.invalid', TestAccounts::PASSWORD),
            $accounts->address,
        );
        $pending = Identity::fromBytes(
            (string) $this->connection->fetchOne("SELECT public_uuid FROM account WHERE username='Pending'"),
        );
        self::assertSame(
            1,
            $this->command->execute(['operation' => 'claim-administrator', 'account' => (string) $pending]),
        );
        $first = $accounts->active('First', 'first@example.invalid');
        $other = $accounts->active('Other', 'other@example.invalid');
        self::assertSame(
            0,
            $this->command->execute(['operation' => 'claim-administrator', 'account' => (string) $first->id]),
        );
        self::assertSame(
            1,
            $this->command->execute(['operation' => 'claim-administrator', 'account' => (string) $other->id]),
        );
        self::assertSame(
            1,
            $this->command->execute(
                ['operation' => 'grant-provider', 'account' => (string) $other->id, 'target' => (string) $other->id],
            ),
        );
    }

    #[DataProvider('invalidAdministrators')]
    public function testCurrentAdministratorChangesDenyGrant(string $state): void
    {
        $this->installer->install();
        $accounts = new TestAccounts($this->connection);
        $admin = $accounts->active('Admin', 'admin@example.invalid');
        $this->installer->claimFirstAdministrator($admin->id);
        $target = $accounts->active('Target', 'target@example.invalid');
        $arguments = [
            'operation' => 'grant-provider',
            'account' => (string) $admin->id,
            'target' => (string) $target->id,
        ];
        $role = $this->connection->fetchOne("SELECT id FROM role WHERE role_key='calendify.administrator'");
        $rules = FixturePolicies::roles($this->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        match ($state) {
            'blocked' => $this->connection->executeStatement(
                "UPDATE account SET state='blocked' WHERE username='Admin'",
            ),
            'permission-revoked' => $rules->define('calendify.administrator', []),
            'assignment-revoked' => $this->connection->delete('role_assignment', ['role_id' => $role]),
            'integration' => $this->connection->executeStatement(
                "UPDATE account SET kind='integration' WHERE username='Admin'",
            ),
            default => throw new LogicException('test.invalid_administrator_state'),
        };
        self::assertSame(1, $this->command->execute($arguments));
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment a JOIN role r ON r.id=a.role_id WHERE r.role_key='calendify.provider'",
            ),
        );
    }

    public function testNamedRoleLookupRequiresAuthorityAndRetainsVersionPrecondition(): void
    {
        $this->installer->install();
        $accounts = new TestAccounts($this->connection);
        $admin = $this->installer->claimFirstAdministrator($accounts->active('Admin', 'admin@example.invalid')->id);
        $other = $accounts->active('Other', 'other@example.invalid');
        $this->denied(fn() => $this->roles->named($other, 'calendify.provider'), 'access.denied');
        $this->denied(fn() => $this->roles->named($admin, 'invented.absent'), 'roles.not_found');
        $reference = $this->roles->named($admin, 'calendify.provider');
        $rules = FixturePolicies::roles($this->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define(
            'calendify.provider',
            array_values(array_diff($rules->permissions('calendify.provider'), ['publisher.create'])),
        );
        $this->denied(
            fn() => $this->roles->assign(
                $admin,
                $other->id,
                $reference['id'],
                $reference['version'],
                RoleScope::global(),
            ),
            'roles.definition_conflict',
        );
        self::assertNotSame($reference['version'], $this->roles->named($admin, 'calendify.provider')['version']);
    }

    /** @param array<string, string> $arguments */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsDoNotInstallAnything(array $arguments): void
    {
        self::assertSame(2, $this->command->execute($arguments));
        self::assertSame('{"code":"setup.invalid_input"}', trim($this->command->getDisplay()));
        self::assertSame([], $this->connection->fetchFirstColumn('SHOW TABLES'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->connection = SyntheticDatabase::recreate(false);
        $this->clock = new MockClock('2026-10-25T12:00:00Z');
        $this->installer = InjectedServices::make(Installer::class, [$this->connection, $this->clock]);
        $this->roles = InjectedServices::make(RoleAssignments::class, [$this->connection, $this->clock]);
        $this->command = new CommandTester(new SetupCommand($this->installer, $this->roles, new NullLogger()));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
