<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Authentication\PasswordPolicy;
use Calendify\Core\Module\Accounts\Authentication\PasswordRecovery;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PasswordRecoveryTest extends TestCase
{
    private RecordingOperationLogger $logs;
    private Connection $connection;
    private TestAccounts $accounts;
    private PasswordRecovery $recovery;

    public function testRequestCommitsHashedSingleUseProofWithoutChangingPasswordOrSessions(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $before = $this->connection->fetchAssociative('SELECT * FROM account');
        $this->recovery->request('ALICE@example.invalid', $this->accounts->address);
        $message = $this->accounts->mail->messages[1];
        self::assertSame('reset', $message->purpose);
        self::assertSame('alice@example.invalid', $message->email);
        self::assertSame('2026-10-26T12:00:00+00:00', $message->expiresAt->format('c'));
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM account'));
        self::assertSame(
            $message->token->digest(),
            $this->connection->fetchOne("SELECT token_hash FROM account_action WHERE kind='reset'"),
        );
        $this->recovery->reset(
            $message->token->reveal(),
            'a replacement uncommon passphrase 56',
            $this->accounts->address,
        );
        self::assertNotSame(
            $owner->securityVersion,
            $this->accounts->login->password(
                'Alice',
                'a replacement uncommon passphrase 56',
                $this->accounts->address,
            )->securityVersion,
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='reset' AND consumed_at IS NOT NULL",
            ),
        );
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('reset.invalid_or_expired');
        $this->recovery->reset(
            $message->token->reveal(),
            'another replacement passphrase 68',
            $this->accounts->address,
        );
    }

    public function testRequestsForUnknownBlockedPendingAndSocialOnlyAccountsAreGenericAndSendNothing(): void
    {
        $this->accounts->active('Blocked', 'blocked@example.invalid');
        $this->accounts->active('Social', 'social@example.invalid');
        $this->accounts->registration->request(
            new RegistrationInput('Pending', 'pending@example.invalid', TestAccounts::PASSWORD),
            $this->accounts->address,
        );
        $this->connection->executeStatement("UPDATE account SET state='blocked' WHERE username='Blocked'");
        $this->connection->executeStatement("UPDATE account SET password_hash=NULL WHERE username='Social'");
        $before = $this->connection->fetchAllAssociative('SELECT * FROM account ORDER BY id');
        $messages = \count($this->accounts->mail->messages);
        foreach (['missing', 'blocked', 'pending', 'social'] as $email) {
            $this->recovery->request($email . '@example.invalid', $this->accounts->address);
        }
        self::assertCount($messages, $this->accounts->mail->messages);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='reset'"),
        );
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM account ORDER BY id'));
        $events = $this->logs->matching('account.reset_request');
        self::assertCount(4, $events);
        foreach ($events as $event) {
            self::assertNull($event['actor']);
        }
    }

    public function testTargetThrottleAcrossAddressesCannotDisableLoginOrInvalidateEarlierProofs(): void
    {
        $this->accounts->active('Alice', 'alice@example.invalid');
        for ($index = 1; $index <= 3; ++$index) {
            $this->recovery->request('alice@example.invalid', new ClientAddress('192.0.2.' . $index));
        }
        try {
            $this->recovery->request('alice@example.invalid', new ClientAddress('192.0.2.99'));
            self::fail('The target limit was bypassed by a different requester.');
        } catch (LimitExceeded) {
            self::assertSame(
                3,
                (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM account_action WHERE kind='reset' AND revoked_at IS NULL",
                ),
            );
            $events = $this->logs->matching('account.reset_request', 'limited');
            self::assertCount(1, $events);
            self::assertNull($events[0]['actor']);
            self::assertNull($events[0]['resource']);
        }
        self::assertSame(
            'Alice',
            (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->current(
                $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address),
            )->username,
        );
        $this->recovery->reset(
            $this->accounts->mail->messages[1]->token->reveal(),
            'replacement uncommon passphrase 95',
            $this->accounts->address,
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='reset' AND consumed_at IS NULL AND revoked_at IS NULL",
            ),
        );
    }

    public function testExactDeadlineAndCrossPurposeTokenCannotResetPassword(): void
    {
        $this->accounts->active('Alice', 'alice@example.invalid');
        $confirmation = $this->accounts->mail->messages[0]->token->reveal();
        $this->assertInvalid($confirmation);
        $this->recovery->request('alice@example.invalid', $this->accounts->address);
        $reset = $this->accounts->mail->messages[1]->token->reveal();
        $this->accounts->clock->sleep(86400);
        $this->assertInvalid($reset);
        self::assertTrue(
            $this->accounts->hasher->verify(
                (string) $this->connection->fetchOne('SELECT password_hash FROM account'),
                TestAccounts::PASSWORD,
            ),
        );
    }

    private function assertInvalid(string $token): void
    {
        try {
            $this->recovery->reset($token, 'replacement uncommon passphrase 99', $this->accounts->address);
            self::fail('Invalid reset proof succeeded.');
        } catch (DomainException $failure) {
            self::assertSame('reset.invalid_or_expired', $failure->getMessage());
        }
    }

    public function testChangeRequiresReauthenticationAndInvalidatesEverySessionAndOutstandingReset(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $native = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($owner);
        InjectedServices::make(SessionWorkflow::class, [$this->connection, 2592000, 'api'])->begin($owner);
        $this->recovery->request('alice@example.invalid', $this->accounts->address);
        $reset = $this->accounts->mail->messages[1]->token->reveal();
        try {
            $this->recovery->change(
                $native->actor,
                'incorrect',
                'replacement uncommon passphrase 97',
                $this->accounts->address,
            );
            self::fail('Incorrect current password was accepted.');
        } catch (AuthorizationDenied) {
            self::assertSame(
                2,
                (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND revoked_at IS NULL",
                ),
            );
        }
        $this->recovery->change(
            $native->actor,
            TestAccounts::PASSWORD,
            'replacement uncommon passphrase 97',
            $this->accounts->address,
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM account_action WHERE consumed_at IS NULL AND revoked_at IS NULL',
            ),
        );
        $this->assertInvalid($reset);
        $this->expectException(AuthenticationDenied::class);
        (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->current($native->actor);
    }

    public function testWeakReplacementDoesNotConsumeProofAndSecurityChangeInvalidatesOldProof(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->recovery->request('alice@example.invalid', $this->accounts->address);
        $reset = $this->accounts->mail->messages[1]->token->reveal();
        try {
            $this->recovery->reset($reset, 'password123', $this->accounts->address);
            self::fail('Common replacement password was accepted.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('registration.common_password', $failure->getMessage());
        }
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='reset' AND consumed_at IS NULL AND revoked_at IS NULL",
            ),
        );
        (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->logoutEverywhere($owner);
        $this->assertInvalid($reset);
    }

    public function testMalformedResetRequestHasAnAnonymousAuditWithoutTargetOrRawInput(): void
    {
        try {
            $this->recovery->request('invalid-email-input', $this->accounts->address);
            self::fail('Malformed email was accepted.');
        } catch (InvalidArgumentException) {
            $events = $this->logs->matching('account.reset_request', 'invalid');
            self::assertCount(1, $events);
            self::assertNull($events[0]['actor']);
            self::assertNull($events[0]['resource']);
            self::assertArrayNotHasKey('reasonCode', $events[0]);
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
        $this->recovery = InjectedServices::make(
            PasswordRecovery::class,
            [
                $this->connection,
                $this->accounts->hasher,
                $this->accounts->clock,
                new PasswordPolicy(['password123', '12345678']),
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
