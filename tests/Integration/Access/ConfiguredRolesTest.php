<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Access;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Administration\RoleDefinitions;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ConfiguredRolesTest extends TestCase
{
    private PublicationScenario $s;

    public function testPermissionsAreConfiguredAssignmentsStayScopedAndCatalogueIdentitySurvivesInstall(): void
    {
        $actor = $this->s->accounts->active('Scoped', 'scoped@example.invalid');
        $key = 'example.scoped';
        $role = $this->s->accounts->role(['event.manage'], $key);
        $this->s->accounts->grant($actor, $role, $this->s->publisher);
        $grants = InjectedServices::make(RoleGrants::class, [$this->s->connection]);
        $publisher = (string) $this->s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $this->s->connection->beginTransaction();
        try {
            self::assertTrue($grants->allows($this->s->accounts->internal($actor), 'event.manage', $publisher));
            self::assertFalse($grants->allows($this->s->accounts->internal($actor), 'event.read_private', $publisher));
            self::assertFalse($grants->allows($this->s->accounts->internal($actor), 'event.manage'));
            self::assertFalse($grants->allows($this->s->accounts->internal($actor), 'Event.manage', $publisher));
        } finally {
            $this->s->connection->rollBack();
        }
        $before = $this->s->connection->fetchAllAssociative('SELECT id,public_uuid,role_key FROM role ORDER BY id');
        InjectedServices::make(Installer::class, [$this->s->connection, $this->s->accounts->clock])->install();
        self::assertSame(
            $before,
            $this->s->connection->fetchAllAssociative('SELECT id,public_uuid,role_key FROM role ORDER BY id'),
        );
        foreach (['role_permission', 'registration_default_role', 'registration_policy'] as $table) {
            self::assertFalse(
                $this->s->connection->fetchOne(
                    'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
                    [$table],
                ),
            );
        }
        self::assertSame(
            1,
            (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM role_assignment WHERE role_id=?', [$role]),
        );
    }

    public function testChangedConfiguredPermissionsTakeEffectAndInvalidateOldConsentRevision(): void
    {
        $target = $this->s->accounts->active('Target', 'target@example.invalid');
        $internal = $this->s->accounts->role(['event.manage'], 'example.revision');
        $uuid = Identity::fromBytes(
            (string) $this->s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$internal]),
        );
        $roles = InjectedServices::make(RoleDefinitions::class, [$this->s->connection]);
        $old = $roles->get($this->s->admin, $uuid);
        $this->rules()->define('example.revision', ['event.link.edit']);
        $new = $roles->get($this->s->admin, $uuid);
        self::assertSame((string) $old->id, (string) $new->id);
        self::assertNotSame($old->version, $new->version);
        self::assertSame(['event.link.edit'], $new->permissions);
        $assignments = InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock],
        );
        try {
            $assignments->assign($this->s->admin, $target->id, $uuid, $old->version, RoleScope::global());
            self::fail('Stale configured permissions must not be granted');
        } catch (DomainException $e) {
            self::assertSame('roles.definition_conflict', $e->getMessage());
        }
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->s->accounts->internal($target)],
            ),
        );
        $assignments->assign($this->s->admin, $target->id, $uuid, $new->version, RoleScope::global());
        $this->s->connection->beginTransaction();
        try {
            $grants = InjectedServices::make(RoleGrants::class, [$this->s->connection]);
            self::assertTrue($grants->allows($this->s->accounts->internal($target), 'event.link.edit'));
            self::assertFalse($grants->allows($this->s->accounts->internal($target), 'event.manage'));
            $this->rules()->remove('example.revision');
            self::assertFalse($grants->allows($this->s->accounts->internal($target), 'event.link.edit'));
        } finally {
            $this->s->connection->rollBack();
        }
    }

    private function rules(): SyntheticRoleRules
    {
        $rules = FixturePolicies::roles($this->s->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);

        return $rules;
    }

    public function testRegistrationUsesCurrentConfiguredDefaultsAtConfirmationWithoutBackfillingEarlierAccounts(): void
    {
        $earlier = $this->s->accounts->active('Earlier', 'earlier@example.invalid');
        $this->s->accounts->registration->request(
            new RegistrationInput('Pending', 'pending@example.invalid', TestAccounts::PASSWORD),
            $this->s->accounts->address,
        );
        self::assertNotEmpty($this->s->accounts->mail->messages);
        $message = end($this->s->accounts->mail->messages);
        self::assertNotFalse($message);
        $token = $message->token->reveal();
        $this->rules()->selectDefaults(['calendify.provider']);
        $this->s->accounts->registration->confirm($token, $this->s->accounts->address);
        $pending = $this->s->accounts->login->password('Pending', TestAccounts::PASSWORD, $this->s->accounts->address);
        $this->s->connection->beginTransaction();
        try {
            $grants = InjectedServices::make(RoleGrants::class, [$this->s->connection]);
            self::assertTrue($grants->allows($this->s->accounts->internal($pending), 'publisher.create'));
            self::assertFalse($grants->allows($this->s->accounts->internal($earlier), 'publisher.create'));
        } finally {
            $this->s->connection->rollBack();
        }
        self::assertSame(
            1,
            (int) $this->s->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment WHERE account_id=? AND scope_key='global'",
                [$this->s->accounts->internal($pending)],
            ),
        );
        $this->rules()->selectDefaults([]);
        $next = $this->s->accounts->active('Next', 'next@example.invalid');
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->s->accounts->internal($next)],
            ),
        );
    }

    public function testMissingConfiguredCatalogueRoleRollsBackConfirmation(): void
    {
        $this->rules()->define('example.uninstalled', ['event.create']);
        $this->rules()->selectDefaults(['example.uninstalled']);
        try {
            $this->s->accounts->active('Missing', 'missing@example.invalid');
            self::fail('A configured role needs explicit installation before account activation');
        } catch (DomainException $e) {
            self::assertSame('registration.configured_role_not_installed', $e->getMessage());
        }
        self::assertSame(
            'pending',
            $this->s->connection->fetchOne("SELECT state FROM account WHERE username='Missing'"),
        );
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment a JOIN account u ON u.id=a.account_id WHERE u.username='Missing'",
            ),
        );
    }

    public function testTrustedOperatorAdmissionUsesCurrentConfiguredGlobalAdministrationPermission(): void
    {
        $operator = $this->s->accounts->active('ConfiguredOperator', 'configured-operator@example.invalid');
        $role = $this->s->accounts->role(['roles.manage'], 'example.operator');
        $this->s->accounts->grant($operator, $role);
        $installer = InjectedServices::make(Installer::class, [$this->s->connection, $this->s->accounts->clock]);
        self::assertEquals($operator->id, $installer->existingAdministrator($operator->id)->id);
        $this->rules()->define('example.operator', []);
        try {
            $installer->existingAdministrator($operator->id);
            self::fail('Removed configured permission must revoke operator admission');
        } catch (AuthorizationDenied $e) {
            self::assertSame('setup.current_administrator_required', $e->getMessage());
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
