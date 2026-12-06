<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Current configured defaults; the SQL role catalogue and assignments keep their identities. */
final class RegistrationDefaultsTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;

    /** @return iterable<string,array{string,string}> */
    public static function confirmationFailures(): iterable
    {
        yield 'default assignment' => ['role_assignment', 'INSERT'];
        yield 'activation' => ['account', 'UPDATE'];
        yield 'action consumption' => ['account_action', 'UPDATE'];
    }

    public function testFreshPolicyGrantsNothingAndEnablingProviderDoesNotChangeExistingAccounts(): void
    {
        self::assertSame([], $this->rules()->defaultRoles());
        $old = $this->accounts->active('OldReader', 'old-reader@example.invalid');
        $publishers = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
        $this->denied(fn() => $publishers->createManaged($old, 'Denied old publisher'), 'access.denied');
        $this->rules()->selectDefaults(['calendify.provider']);
        $new = $this->accounts->active('NewProvider', 'new-provider@example.invalid');
        self::assertSame('2', $new->securityVersion);
        self::assertSame('1', $publishers->createManaged($new, 'Explicit new publisher')->version);
        $this->denied(fn() => $publishers->createManaged($old, 'Still denied old publisher'), 'access.denied');
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment WHERE account_id=? AND scope_key='global'",
                [$this->accounts->internal($old)],
            ),
        );
    }

    private function rules(): SyntheticRoleRules
    {
        $rules = FixturePolicies::roles($this->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);

        return $rules;
    }

    private function denied(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected current configured-policy refusal.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testPendingConfirmationUsesCurrentPolicyAndNoRightsExistBeforeConfirmation(): void
    {
        $token = $this->request('PendingProvider');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM role_assignment'));
        $this->rules()->selectDefaults(['calendify.provider']);
        self::assertInstanceOf(
            Identity::class,
            $this->accounts->registration->confirm($token, $this->accounts->address),
        );
        $actor = $this->accounts->login->password('PendingProvider', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame(
            '1',
            InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->createManaged(
                $actor,
                'Confirmed publisher',
            )->version,
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment WHERE account_id=? AND scope_key='global'",
                [$this->accounts->internal($actor)],
            ),
        );
    }

    private function request(string $name): string
    {
        $this->accounts->registration->request(
            new RegistrationInput($name, strtolower($name) . '@example.invalid', TestAccounts::PASSWORD),
            $this->accounts->address,
        );
        $message = end($this->accounts->mail->messages);
        self::assertNotFalse($message);

        return $message->token->reveal();
    }

    public function testDisablingDefaultsPreservesEarlierGrantsButStopsNewAssignments(): void
    {
        $this->rules()->selectDefaults(['calendify.provider']);
        $earlier = $this->accounts->active('EarlierProvider', 'earlier-provider@example.invalid');
        $this->rules()->selectDefaults([]);
        $later = $this->accounts->active('LaterReader', 'later-reader@example.invalid');
        $publishers = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
        self::assertSame('1', $publishers->createManaged($earlier, 'Retained provider')->version);
        $this->denied(fn() => $publishers->createManaged($later, 'Denied later publisher'), 'access.denied');
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment WHERE account_id=? AND scope_key='global'",
                [$this->accounts->internal($earlier)],
            ),
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment WHERE account_id=? AND scope_key='global'",
                [$this->accounts->internal($later)],
            ),
        );
    }

    public function testRepeatInstallationPreservesConfiguredRoleIdentitiesAndAssignments(): void
    {
        $this->rules()->selectDefaults(['calendify.provider']);
        $this->accounts->active('ExistingProvider', 'existing-provider@example.invalid');
        $roles = $this->connection->fetchAllAssociative('SELECT id,public_uuid,role_key,label FROM role ORDER BY id');
        $assignments = $this->connection->fetchAllAssociative('SELECT * FROM role_assignment ORDER BY id');
        InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])->install();
        self::assertSame(
            $roles,
            $this->connection->fetchAllAssociative('SELECT id,public_uuid,role_key,label FROM role ORDER BY id'),
        );
        self::assertSame(
            $assignments,
            $this->connection->fetchAllAssociative('SELECT * FROM role_assignment ORDER BY id'),
        );
        self::assertSame(['calendify.provider'], $this->rules()->defaultRoles());
    }

    public function testMissingConfiguredCatalogueRoleRefusesWithoutConsumingConfirmation(): void
    {
        $token = $this->request('MissingRole');
        $this->rules()->define('example.not_installed', ['event.create']);
        $this->rules()->selectDefaults(['example.not_installed']);
        $before = $this->snapshot();
        $this->denied(fn() => $this->accounts->registration->confirm($token, $this->accounts->address),
            'registration.configured_role_not_installed');
        self::assertSame($before, $this->snapshot());
        $this->rules()->selectDefaults([]);
        self::assertInstanceOf(
            Identity::class,
            $this->accounts->registration->confirm($token, $this->accounts->address),
        );
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function snapshot(): array
    {
        $result = [
            'account' => $this->connection->fetchAllAssociative(
                'SELECT id,public_uuid,state,activated_at,pending_until,reservation_eligible,security_version,version FROM account ORDER BY id',
            ),
            'actions' => $this->connection->fetchAllAssociative(
                'SELECT id,public_uuid,consumed_at,revoked_at FROM account_action ORDER BY id',
            ),
        ];
        $result['assignments'] = $this->connection->fetchAllAssociative('SELECT * FROM role_assignment ORDER BY id');

        return $result;
    }

    #[DataProvider('confirmationFailures')]
    public function testActivationDefaultAssignmentsAndActionConsumptionRollBackTogether(
        string $table,
        string $event,
    ): void {
        $this->rules()->selectDefaults(['calendify.provider']);
        $token = $this->request('AtomicDefault');
        $before = $this->snapshot();
        $this->connection->executeStatement(
            'CREATE TRIGGER invented_default_failure BEFORE ' . $event . ' ON ' . $table
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented activation failure'",
        );
        try {
            $this->accounts->registration->confirm($token, $this->accounts->address);
            self::fail('The injected SQL failure must roll back the entire activation.');
        } catch (DatabaseException $failure) {
            self::assertStringContainsString('invented activation failure', $failure->getMessage());
            self::assertSame($before, $this->snapshot());
        } finally {
            $this->connection->executeStatement('DROP TRIGGER invented_default_failure');
        }
        self::assertInstanceOf(
            Identity::class,
            $this->accounts->registration->confirm($token, $this->accounts->address),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
