<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use Calendify\Core\Module\Accounts\Registration\Registration;
use Calendify\Core\Module\Accounts\Registration\RegistrationConfirmation;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use Calendify\Core\Module\Accounts\Registration\RegistrationWorkflow;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Accounts\RecordingConfirmations;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final class RegistrationTest extends TestCase
{
    private Connection $connection;
    private string $securityDirectory;
    private MockClock $clock;
    private RecordingConfirmations $mail;
    private Registration $registration;
    private PasswordHasherInterface $hasher;

    public function testCreateCommitMailHashAndSingleUseConfirmation(): void
    {
        $this->request('Alice', 'Original@Example.invalid');
        $account = $this->account('Alice');
        self::assertSame('pending', $account['state']);
        self::assertTrue($this->hasher->verify((string) $account['password_hash'], 'invented uncommon password 29'));
        $message = $this->mail->messages[0];
        self::assertSame('2026-10-26T12:00:00+00:00', $message->expiresAt->format('c'));
        self::assertSame(
            $message->token->digest(),
            $this->connection->fetchOne('SELECT token_hash FROM account_action'),
        );
        $confirmed = $this->registration->confirm($message->token->reveal(), new ClientAddress('192.0.2.1'));
        self::assertSame((string) Identity::fromBytes((string) $account['public_uuid']), (string) $confirmed);
        self::assertSame('active', $this->account('Alice')['state']);
        self::assertFalse((bool) $this->account('Alice')['reservation_eligible']);
        $this->assertInvalid($message->token->reveal());
    }

    private function request(string $username, string $email, string $password = 'invented uncommon password 29'): void
    {
        $this->registration->request(
            new RegistrationInput($username, $email, $password),
            new ClientAddress('192.0.2.1'),
        );
    }

    /** @return array<string, mixed> */
    private function account(string $username): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM account WHERE username_key=?',
            [(new AccountKeys())->username($username)],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function assertInvalid(string $token): void
    {
        try {
            $this->registration->confirm($token, new ClientAddress('192.0.2.1'));
            self::fail('A stale/consumed confirmation was accepted.');
        } catch (DomainException $failure) {
            self::assertSame('confirmation.invalid_or_expired', $failure->getMessage());
        }
    }

    public function testLivePendingResendPreservesCredentialsAddressAndDeadline(): void
    {
        $this->request('Alice', 'Original@Example.invalid');
        $before = $this->account('Alice');
        $old = $this->mail->messages[0]->token->reveal();
        $this->connection->executeStatement('UPDATE account SET security_version=2');
        $this->clock->sleep(60);
        $this->request('Renamed', 'ORIGINAL@example.invalid', 'a different invented password 86');
        $after = $this->account('Alice');
        self::assertSame($before['password_hash'], $after['password_hash']);
        self::assertSame($before['pending_until'], $after['pending_until']);
        self::assertSame('Original@Example.invalid', $this->mail->messages[1]->email);
        self::assertSame('Alice', $after['username']);
        $this->assertInvalid($old);
        $this->registration->confirm($this->mail->messages[1]->token->reveal(), new ClientAddress('192.0.2.1'));
        self::assertSame('active', $this->account('Alice')['state']);
    }

    public function testLiveUsernameConflictCannotSubstituteAnAddress(): void
    {
        $this->request('Alice', 'original@example.invalid');
        $before = $this->account('Alice');
        $this->request('ALICE', 'different@example.invalid');
        self::assertCount(1, $this->mail->messages);
        self::assertSame($before, $this->account('Alice'));
    }

    public function testEmailOnlyResendKeepsCredentialsIdentityAndOriginalDeadline(): void
    {
        $this->request('Alice', 'Original@Example.invalid');
        $before = $this->account('Alice');
        $old = $this->mail->messages[0]->token->reveal();
        $this->clock->sleep(60);
        $this->registration->resend('ORIGINAL@example.invalid', new ClientAddress('192.0.2.1'));
        $after = $this->account('Alice');
        self::assertCount(2, $this->mail->messages);
        foreach (['public_uuid', 'password_hash', 'username', 'email', 'pending_until'] as $field) {
            self::assertTrue($before[$field] === $after[$field], 'Resend changed ' . $field);
        }
        self::assertSame(
            $this->mail->messages[0]->expiresAt->format('c'),
            $this->mail->messages[1]->expiresAt->format('c'),
        );
        $this->assertInvalid($old);
        $token = $this->mail->messages[1]->token->reveal();
        $this->registration->confirm($token, new ClientAddress('192.0.2.1'));
        self::assertSame('active', $this->account('Alice')['state']);
        self::assertTrue($this->hasher->verify((string) $after['password_hash'], 'invented uncommon password 29'));
        $this->assertInvalid($token);
    }

    public function testEmailOnlyResendNeverCreatesUnknownExpiredOrActiveAccounts(): void
    {
        $address = new ClientAddress('192.0.2.1');
        $this->registration->resend('unknown@example.invalid', $address);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        $this->request('Alice', 'alice@example.invalid');
        $before = $this->account('Alice');
        $this->clock->sleep(86400);
        $this->registration->resend('alice@example.invalid', $address);
        self::assertCount(1, $this->mail->messages);
        self::assertTrue($before['public_uuid'] === $this->account('Alice')['public_uuid']);
        self::assertSame($before['pending_until'], $this->account('Alice')['pending_until']);
        $this->request('Bob', 'bob@example.invalid');
        $this->registration->confirm($this->mail->messages[1]->token->reveal(), $address);
        $this->registration->resend('bob@example.invalid', $address);
        self::assertCount(2, $this->mail->messages);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame('active', $this->account('Bob')['state']);
    }

    public function testEmailOnlyResendLeavesProtectedReservationsUntouched(): void
    {
        $this->request('Alice', 'alice@example.invalid');
        $this->connection->executeStatement('UPDATE account SET reservation_eligible=0');
        $this->registration->resend('alice@example.invalid', new ClientAddress('192.0.2.1'));
        self::assertCount(1, $this->mail->messages);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action'));
        self::assertSame('pending', $this->account('Alice')['state']);
    }

    public function testEmailOnlyResendRespectsDisabledRegistration(): void
    {
        $operation = $this->operation(
            $this->connection,
            $this->mail,
            new RegistrationPolicy(['password123'], enabled: false),
        );
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('registration.disabled');
        $operation->resend('alice@example.invalid', new ClientAddress('192.0.2.1'));
    }

    public function testEmailOnlyResendRequiresConfiguredCaptchaBeforeAccountWork(): void
    {
        $address = new ClientAddress('192.0.2.1');
        $answer = new CaptchaAnswer('invented challenge', 'invented answer');
        $captcha = $this->createMock(CaptchaInterface::class);
        $captcha
            ->expects(self::once())->method('verify')->with(CaptchaPurpose::Registration, $answer, $address)
            ->willThrowException(new DomainException('captcha.invalid_or_expired'));
        $operation = $this->operation($this->connection, $this->mail, captcha: $captcha);
        try {
            $operation->resend('alice@example.invalid', $address, $answer);
            self::fail('Invalid CAPTCHA was accepted.');
        } catch (DomainException $failure) {
            self::assertSame('captcha.invalid_or_expired', $failure->getMessage());
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame([], $this->mail->messages);
    }

    public function testEmailOnlyResendSharesTheConfiguredRegistrationTargetLimit(): void
    {
        $operation = $this->operation($this->connection, $this->mail, limits: ['registration-target' => 1]);
        $operation->resend('alice@example.invalid', new ClientAddress('192.0.2.1'));
        $this->expectException(LimitExceeded::class);
        $operation->resend('ALICE@example.invalid', new ClientAddress('192.0.2.2'));
    }

    public function testExpiredUsernameReservationIsReplacedAtExactDeadline(): void
    {
        $this->request('Alice', 'original@example.invalid');
        $old = $this->account('Alice');
        $token = $this->mail->messages[0]->token->reveal();
        $this->clock->sleep(86400);
        $this->assertInvalid($token);
        $this->request('ALICE', 'new@example.invalid', 'a new invented password 53');
        $new = $this->account('Alice');
        self::assertNotSame($old['public_uuid'], $new['public_uuid']);
        self::assertSame('new@example.invalid', $new['email']);
        self::assertTrue($this->hasher->verify((string) $new['password_hash'], 'a new invented password 53'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action'));
        $this->assertInvalid($token);
        $this->registration->confirm($this->mail->messages[1]->token->reveal(), new ClientAddress('192.0.2.1'));
    }

    public function testTwoExpiredKeyOwnersAreReclaimedAtomically(): void
    {
        $this->request('Alpha', 'alpha@example.invalid');
        $this->request('Bravo', 'bravo@example.invalid');
        $this->clock->sleep(86401);
        $this->request('Alpha', 'bravo@example.invalid');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame('bravo@example.invalid', $this->account('Alpha')['email']);
        foreach (\array_slice($this->mail->messages, 0, 2) as $message) {
            $this->assertInvalid($message->token->reveal());
        }
    }

    public function testProtectedSecondKeyPreventsPartialReclaim(): void
    {
        $this->request('Alpha', 'alpha@example.invalid');
        $this->request('Bravo', 'bravo@example.invalid');
        $this->registration->confirm($this->mail->messages[1]->token->reveal(), new ClientAddress('192.0.2.1'));
        $before = $this->account('Alpha');
        $this->clock->sleep(86401);
        $this->request('Alpha', 'bravo@example.invalid');
        self::assertSame($before, $this->account('Alpha'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertCount(2, $this->mail->messages);
    }

    public function testImportedPendingAndProviderLinkedReservationsAreNotReclaimed(): void
    {
        $this->request('Imported', 'imported@example.invalid');
        $this->request('Provider', 'provider@example.invalid');
        $this->connection->executeStatement(
            'UPDATE account SET reservation_eligible=FALSE WHERE username=?',
            ['Imported'],
        );
        $this->connection->insert('social_identity', [
            'public_uuid' => Identity::create()->bytes(),
            'account_id' => $this->account('Provider')['id'],
            'provider_key' => 'example.synthetic',
            'subject' => 'invented-subject',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->clock->sleep(86401);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM account ORDER BY id');
        $this->request('Imported', 'replacement1@example.invalid');
        $this->request('Provider', 'replacement2@example.invalid');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM account ORDER BY id'));
        self::assertCount(2, $this->mail->messages);
    }

    public function testAuthoredPublisherPreventsReclaimEvenWithEligibilityMarker(): void
    {
        $this->request('Author', 'author@example.invalid');
        $before = $this->account('Author');
        $this->connection->insert('account', [
            'public_uuid' => Identity::create()->bytes(),
            'kind' => 'managed',
            'state' => 'active',
            'display_name' => 'Invented publication owner',
            'created_at' => '2026-10-25 12:00:00',
            'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
            'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
            'created_by' => $before['id'],
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->clock->sleep(86401);
        $this->request('Author', 'other@example.invalid');
        self::assertSame($before, $this->account('Author'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
    }

    public function testNormalizationPolicyChangeStopsRegistrationBeforeAnyWriteOrMail(): void
    {
        $this->connection->update(
            'core_installation',
            ['normalization_policy' => 'different-public-policy'],
            ['id' => 1],
        );
        try {
            $this->request('Reader', 'reader@example.invalid');
            self::fail('An incompatible installation accepted registration.');
        } catch (DomainException $failure) {
            self::assertSame('installation.incompatible_or_maintenance', $failure->getMessage());
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertCount(0, $this->mail->messages);
    }

    public function testMailFailureLeavesCommittedReservationAndRetryRecovers(): void
    {
        $this->mail->failNext = true;
        try {
            $this->request('Reader', 'reader@example.invalid');
            self::fail('The synthetic delivery failure did not reach the caller.');
        } catch (RuntimeException $failure) {
            self::assertSame('test.synthetic_sink_unavailable', $failure->getMessage());
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        $this->request('Reader', 'reader@example.invalid');
        self::assertCount(1, $this->mail->messages);
        $this->registration->confirm($this->mail->messages[0]->token->reveal(), new ClientAddress('192.0.2.1'));
        self::assertSame('active', $this->account('Reader')['state']);
    }

    public function testExpiredEmailReservationAllowsNewHandle(): void
    {
        $this->request('OldHandle', 'reader@example.invalid');
        $old = $this->account('OldHandle');
        $this->clock->sleep(86401);
        $this->request('NewHandle', 'READER@example.invalid');
        self::assertNotSame($old['public_uuid'], $this->account('NewHandle')['public_uuid']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
    }

    public function testReclaimRollsBackDeletedReservationsAndTokensOnActionFailure(): void
    {
        $this->request('Reader', 'reader@example.invalid');
        $before = $this->account('Reader');
        $oldActions = $this->connection->fetchAllAssociative('SELECT * FROM account_action');
        $this->clock->sleep(86401);
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_fail_confirmation BEFORE INSERT ON account_action FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.injected_action_failure'",
        );
        try {
            $this->request('Reader', 'new@example.invalid');
            self::fail('The synthetic write failure was ignored.');
        } catch (DriverException) {
            self::assertSame($before, $this->account('Reader'));
            self::assertSame($oldActions, $this->connection->fetchAllAssociative('SELECT * FROM account_action'));
            self::assertCount(1, $this->mail->messages);
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_fail_confirmation');
        }
        $this->request('Reader', 'new@example.invalid');
        self::assertSame('new@example.invalid', $this->account('Reader')['email']);
    }

    public function testRoleStatePreventsReclaim(): void
    {
        $this->request('Reader', 'reader@example.invalid');
        $before = $this->account('Reader');
        $this->connection->insert(
            'role',
            [
                'public_uuid' => Identity::create()->bytes(),
                'role_key' => 'example.reader',
                'label' => 'Invented retained role',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $role = $this->connection->lastInsertId();
        $this->connection->insert(
            'role_assignment',
            [
                'public_uuid' => Identity::create()->bytes(),
                'account_id' => $before['id'],
                'role_id' => $role,
                'scope_key' => 'global',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $this->clock->sleep(86401);
        $this->request('Reader', 'replacement@example.invalid');
        self::assertSame($before, $this->account('Reader'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM role_assignment'));
    }

    public function testParallelNewRequestsConvergeWithoutCredentialOverwriteOrDuplicateDelivery(): void
    {
        $workers = [];
        for ($index = 0; $index < 6; ++$index) {
            $workers[] = function () use ($index): string {
                $connection = SyntheticDatabase::connect();
                $mail = new RecordingConfirmations($connection);
                $this
                    ->operation($connection, $mail)->request(
                        new RegistrationInput(
                            'Parallel',
                            'parallel@example.invalid',
                            'invented concurrent password ' . $index,
                        ),
                        new ClientAddress('192.0.2.1'),
                    );
                $connection->close();

                return (string) \count($mail->messages);
            };
        }
        $this->connection->close();
        $results = ParallelWorkers::run($workers);
        $this->connection = SyntheticDatabase::connect();
        self::assertSame(['1', '1', '1', '1', '1', '1'], $results);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame(6, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action'));
        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action WHERE revoked_at IS NULL'),
        );
        $hash = (string) $this->account('Parallel')['password_hash'];
        $matches = 0;
        for ($index = 0; $index < 6; ++$index) {
            $matches += (int) $this->hasher->verify($hash, 'invented concurrent password ' . $index);
        }
        self::assertSame(1, $matches);
    }

    public function testParallelTwoKeyReclaimsPreserveBothUniqueIndexes(): void
    {
        $this->request('Alpha', 'alpha@example.invalid');
        $this->request('Bravo', 'bravo@example.invalid');
        $old = $this->connection->fetchFirstColumn('SELECT public_uuid FROM account');
        $this->clock->sleep(86401);
        $workers = [];
        foreach ([['Alpha', 'bravo@example.invalid'], ['Bravo', 'alpha@example.invalid']] as [$username, $email]) {
            $workers[] = function () use ($username, $email): string {
                $connection = SyntheticDatabase::connect();
                $mail = new RecordingConfirmations($connection);
                $this
                    ->operation($connection, $mail)->request(
                        new RegistrationInput($username, $email, 'invented cross-key password'),
                        new ClientAddress('192.0.2.1'),
                    );
                $connection->close();

                return (string) \count($mail->messages);
            };
        }
        $this->connection->close();
        self::assertSame(['1', '1'], ParallelWorkers::run($workers));
        $this->connection = SyntheticDatabase::connect();
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame('bravo@example.invalid', $this->account('Alpha')['email']);
        self::assertSame('alpha@example.invalid', $this->account('Bravo')['email']);
        self::assertSame([],
            array_values(array_intersect($old, $this->connection->fetchFirstColumn('SELECT public_uuid FROM account'))),
        );
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action'));
    }

    public function testParallelExpiredUsernameClaimsCannotOverwriteTheWinner(): void
    {
        $this->request('Reader', 'expired@example.invalid');
        $old = $this->account('Reader');
        $this->clock->sleep(86401);
        $workers = [];
        foreach (['first', 'second'] as $name) {
            $workers[] = function () use ($name): string {
                $connection = SyntheticDatabase::connect();
                $mail = new RecordingConfirmations($connection);
                $this
                    ->operation($connection, $mail)->request(
                        new RegistrationInput('Reader', $name . '@example.invalid', 'invented password for ' . $name),
                        new ClientAddress('192.0.2.1'),
                    );
                $connection->close();

                return (string) \count($mail->messages);
            };
        }
        $this->connection->close();
        $results = ParallelWorkers::run($workers);
        $this->connection = SyntheticDatabase::connect();
        sort($results);
        self::assertSame(['0', '1'], $results);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        $new = $this->account('Reader');
        self::assertNotSame($old['public_uuid'], $new['public_uuid']);
        $winner = explode('@', (string) $new['email'])[0];
        self::assertTrue($this->hasher->verify((string) $new['password_hash'], 'invented password for ' . $winner));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action'));
    }

    public function testPersonalStatePreventsReclaim(): void
    {
        $this->request('Reader', 'reader@example.invalid');
        $before = $this->account('Reader');
        $this->connection->insert('account', [
            'public_uuid' => Identity::create()->bytes(),
            'kind' => 'managed',
            'state' => 'active',
            'display_name' => 'Invented external publisher',
            'created_at' => '2026-10-25 12:00:00',
            'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
            'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $publisher = $this->connection->lastInsertId();
        $target = Identity::create();
        $this->connection->insert('publication', [
            'public_uuid' => $target->bytes(),
            'publisher_id' => $publisher,
            'kind' => 'content',
            'type_key' => 'calendify.event',
            'visibility' => 'public',
            'state' => 'published',
            'default_locale' => 'en',
            'slug' => 'invented-personal-target',
            'created_at' => '2026-10-25 12:00:00',
            'updated_at' => '2026-10-25 12:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $publication = $this->connection->lastInsertId();
        $this->connection->insert('personal_selection', [
            'account_id' => $before['id'],
            'kind' => 'like',
            'publication_id' => $publication,
            'target_key' => hash('sha256', json_encode([(string) $target], \JSON_THROW_ON_ERROR), true),
            'created_at' => '2026-10-25 12:00:00',
        ], ['target_key' => ParameterType::BINARY]);
        $this->clock->sleep(86401);
        $this->request('Reader', 'replacement@example.invalid');
        self::assertSame($before, $this->account('Reader'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
    }

    public function testParallelConfirmationConsumesTheTokenExactlyOnce(): void
    {
        $this->request('Reader', 'reader@example.invalid');
        $token = $this->mail->messages[0]->token->reveal();
        $work = function () use ($token): string {
            $connection = SyntheticDatabase::connect();
            try {
                $this
                    ->operation($connection, new RecordingConfirmations($connection))->confirm(
                        $token,
                        new ClientAddress('192.0.2.1'),
                    );

                return 'confirmed';
            } catch (DomainException $failure) {
                if ('confirmation.invalid_or_expired' !== $failure->getMessage()) {
                    throw $failure;
                }

                return 'denied';
            } finally {
                $connection->close();
            }
        };
        $this->connection->close();
        $results = ParallelWorkers::run([$work, $work]);
        $this->connection = SyntheticDatabase::connect();
        sort($results);
        self::assertSame(['confirmed', 'denied'], $results);
        self::assertSame('active', $this->account('Reader')['state']);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->securityDirectory = sys_get_temp_dir() . '/calendify-registration-security-' . bin2hex(random_bytes(8));
        $this->connection = SyntheticDatabase::recreate();
        $this->clock = new MockClock('2026-10-25T12:00:00+00:00');
        $this->mail = new RecordingConfirmations($this->connection);
        // The real Symfony auto hasher at reduced fixture cost; production cost is checked over HTTPS.
        $this->hasher = (new PasswordHasherFactory(['local' => ['algorithm' => 'auto', 'cost' => 4]],
        ))->getPasswordHasher('local');
        $this->registration = $this->operation($this->connection, $this->mail);
    }

    /** @param array<string,int> $limits */
    private function operation(
        Connection $connection,
        RecordingConfirmations $mail,
        ?RegistrationPolicy $policy = null,
        ?CaptchaInterface $captcha = null,
        array $limits = [],
    ): Registration {
        return new Registration(InjectedServices::make(RegistrationWorkflow::class, [$connection]),
            InjectedServices::make(RegistrationConfirmation::class, [$connection]),
            $this->hasher,
            $this->clock,
            $policy ?? new RegistrationPolicy(['password123', '12345678']),
            $mail,
            new SecurityLimits($this->securityDirectory, str_repeat('invented-only-key', 4), $limits),
            $captcha);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
