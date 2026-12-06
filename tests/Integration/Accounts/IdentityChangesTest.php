<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Module\Accounts\Authentication\PasswordPolicy;
use Calendify\Core\Module\Accounts\Authentication\PasswordRecovery;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Identity\IdentityChanges;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class IdentityChangesTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private IdentityChanges $identity;

    public function testUsernameChangePreservesIdentityAndRequiresFreshLoginEvenWhenRegistrationIsClosed(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $session = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($owner);
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $version = $api->settings($session->actor)->version;
        $this
            ->operation(false)->username(
                $session->actor,
                $version,
                'AliceTwo',
                TestAccounts::PASSWORD,
                $this->accounts->address,
            );
        $fresh = $this->accounts->login->password('AliceTwo', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame((string) $owner->id, (string) $fresh->id);
        self::assertSame('AliceTwo', $api->current($fresh)->username);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND revoked_at IS NULL",
            ),
        );
        $this->expectException(AuthenticationDenied::class);
        $api->current($session->actor);
    }

    public function testStaleAndCollidingUsernameChangesCannotOverwriteAnotherDeviceOrAccount(): void
    {
        $alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->accounts->active('Bob', 'bob@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $before = $api->settings($alice);
        $after = $api->update(
            $alice,
            $alice->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Preserved')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        try {
            $this->identity->username(
                $alice,
                $before->version,
                'AliceTwo',
                TestAccounts::PASSWORD,
                $this->accounts->address,
            );
            self::fail('Stale identity form accepted.');
        } catch (DomainException $failure) {
            self::assertSame('write.precondition_failed', $failure->getMessage());
        }
        try {
            $this->identity->username($alice, $after->version, 'BOB', TestAccounts::PASSWORD, $this->accounts->address);
            self::fail('Normalized handle collision accepted.');
        } catch (DomainException $failure) {
            self::assertSame('account.username_unavailable', $failure->getMessage());
        }
        self::assertSame('Alice', $api->current($alice)->username);
    }

    public function testEmailRemainsVerifiedUntilNewAddressProofAndThenAllOldSessionsAreInvalid(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $session = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($owner);
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $this->identity->requestEmail(
            $session->actor,
            $api->settings($session->actor)->version,
            'new@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        $message = $this->accounts->mail->messages[1];
        self::assertSame('email-change', $message->purpose);
        self::assertSame('new@example.invalid', $message->email);
        self::assertSame('alice@example.invalid', $this->connection->fetchOne('SELECT email FROM account'));
        self::assertSame($owner->securityVersion, $api->current($session->actor)->securityVersion);
        $this->identity->confirmEmail($message->token->reveal(), $this->accounts->address);
        self::assertSame('new@example.invalid', $this->connection->fetchOne('SELECT email FROM account'));
        self::assertSame(
            (string) $owner->id,
            (string) $this->accounts->login->password(
                'new@example.invalid',
                TestAccounts::PASSWORD,
                $this->accounts->address,
            )->id,
        );
        $this->assertInvalidEmail($message->token->reveal());
        $this->expectException(AuthenticationDenied::class);
        $api->current($session->actor);
    }

    private function assertInvalidEmail(string $token): void
    {
        try {
            $this->identity->confirmEmail($token, $this->accounts->address);
            self::fail('Invalid email action succeeded.');
        } catch (DomainException $failure) {
            self::assertSame('email_change.invalid_or_expired', $failure->getMessage());
        }
    }

    public function testConfirmRechecksEmailUniquenessRatherThanReservingAnAddressOnRequest(): void
    {
        $alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $this->identity->requestEmail(
            $alice,
            $api->settings($alice)->version,
            'claimed@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        $this->identity->requestEmail(
            $bob,
            $api->settings($bob)->version,
            'claimed@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        $this->identity->confirmEmail($this->accounts->mail->messages[2]->token->reveal(), $this->accounts->address);
        try {
            $this->identity->confirmEmail(
                $this->accounts->mail->messages[3]->token->reveal(),
                $this->accounts->address,
            );
            self::fail('A pending proof overwrote the now-verified owner.');
        } catch (DomainException $failure) {
            self::assertSame('account.email_unavailable', $failure->getMessage());
        }
        self::assertSame(
            'bob@example.invalid',
            $this->connection->fetchOne("SELECT email FROM account WHERE username='Bob'"),
        );
        self::assertSame('Bob', $api->current($bob)->username);
    }

    public function testSupersededExactDeadlineAndCrossPurposeProofsAreRefused(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $version = $api->settings($owner)->version;
        $this->identity->requestEmail(
            $owner,
            $version,
            'first@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        $first = $this->accounts->mail->messages[1]->token->reveal();
        $this->identity->requestEmail(
            $owner,
            $version,
            'second@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        $second = $this->accounts->mail->messages[2]->token->reveal();
        $this->assertInvalidEmail($first);
        $this->assertInvalidEmail($this->accounts->mail->messages[0]->token->reveal());
        $this->accounts->clock->sleep(86400);
        $this->assertInvalidEmail($second);
        self::assertSame('alice@example.invalid', $this->connection->fetchOne('SELECT email FROM account'));
    }

    public function testPasswordChangeInvalidatesOutstandingEmailProofWithoutChangingVerifiedAddress(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $this->identity->requestEmail(
            $owner,
            $api->settings($owner)->version,
            'new@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        $proof = $this->accounts->mail->messages[1]->token->reveal();
        InjectedServices::make(
            PasswordRecovery::class,
            [
                $this->connection,
                $this->accounts->hasher,
                $this->accounts->clock,
                new PasswordPolicy(['password123']),
                $this->accounts->limits,
                $this->accounts->mail,
            ],
        )
            ->change($owner, TestAccounts::PASSWORD, 'a changed uncommon passphrase 67', $this->accounts->address);
        $this->assertInvalidEmail($proof);
        self::assertSame('alice@example.invalid', $this->connection->fetchOne('SELECT email FROM account'));
    }

    public function testIdentityChangeRequiresCurrentPasswordAndUsesConfiguredHandleAndEmailPolicy(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $version = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->settings(
            $owner,
        )->version;
        try {
            $this->identity->requestEmail(
                $owner,
                $version,
                'new@example.invalid',
                'incorrect',
                $this->accounts->address,
            );
            self::fail('Unproven email change was accepted.');
        } catch (AuthorizationDenied) {
            self::assertCount(1, $this->accounts->mail->messages);
        }
        try {
            $this->identity->username($owner, $version, 'SuperAdmin', TestAccounts::PASSWORD, $this->accounts->address);
            self::fail('Blocked handle was accepted.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('registration.blocked_username', $failure->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('registration.blocked_email_host');
        $this->identity->requestEmail(
            $owner,
            $version,
            'new@blocked.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
        $this->identity = $this->operation();
    }

    private function operation(bool $registrationEnabled = true): IdentityChanges
    {
        return InjectedServices::make(
            IdentityChanges::class,
            [
                $this->connection,
                $this->accounts->hasher,
                $this->accounts->clock,
                new RegistrationPolicy(['password123'],
                    $registrationEnabled,
                    blockedEmailHosts: ['blocked.invalid'],
                    blockedUsernameFragments: ['admin']),
                $this->accounts->limits,
                $this->accounts->mail,
            ],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
