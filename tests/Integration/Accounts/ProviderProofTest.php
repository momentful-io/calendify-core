<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Authentication\AccountReauthentication;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seeds only already-proved synthetic slots; the actual OAuth issuer remains separate work. */
final class ProviderProofTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private AuthenticatedAccount $actor;
    private string $owner;
    private Identity $link;

    /** @return iterable<array{string}> */
    public static function invalidSlots(): iterable
    {
        foreach (['pending', 'expired', 'revoked', 'security', 'malformed'] as $mutation) {
            yield [$mutation];
        }
    }

    public function testProofIsPurposeBoundAndExactlyOneSuccessfulUse(): void
    {
        $proof = $this->proof(SensitiveAccountAction::Email);
        $this->denied(fn() => $this->guard($proof, SensitiveAccountAction::Password));
        self::assertNull($this->consumed($proof));
        self::assertSame($this->owner, (string) $this->guard($proof)['id']);
        self::assertNotNull($this->consumed($proof));
        $this->denied(fn() => $this->guard($proof));
    }

    private function proof(
        SensitiveAccountAction $purpose,
        ?AuthenticatedAccount $actor = null,
        bool $ready = true,
    ): ProviderReauthenticationToken {
        $actor ??= $this->actor;
        $owner = $this->accounts->internal($actor);
        $version = (string) $this->connection->fetchOne('SELECT version FROM account WHERE id=?', [$owner]);
        $binding = new ProviderProofBinding(
            $purpose, 'stable-github', $this->link,
            hash('sha256', "stable-github\0private-bound-subject"), $actor->sessionFamily, $version, $ready,
        );
        $token = ProviderReauthenticationToken::issue();
        (new ProviderProofQueries($this->connection))->insert(
            $owner,
            $actor->securityVersion,
            $token,
            $this->accounts->clock
                ->now()->modify('+5 minutes')->format('Y-m-d H:i:s.u'),
            ProviderProofPayload::encode($binding),
        );

        return $token;
    }

    private function denied(callable $operation, string $expected = 'account.reauthentication_failed'): void
    {
        try {
            $operation();
            self::fail('Expected proof refusal.');
        } catch (DomainException $failure) {
            self::assertSame($expected, $failure->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function guard(
        ?ProviderReauthenticationToken $proof,
        SensitiveAccountAction $purpose = SensitiveAccountAction::Email,
        ?AuthenticatedAccount $actor = null,
        string $password = '',
    ): array {
        return InjectedServices::make(TransactionManager::class, [$this->connection])->run(fn()
            => InjectedServices::make(
                AccountReauthentication::class,
                [$this->connection, $this->accounts->hasher, $this->accounts->clock],
            )
            ->lock($actor ?? $this->actor, $password, $purpose, $proof));
    }

    private function consumed(ProviderReauthenticationToken $token): mixed
    {
        return $this->connection->fetchOne(
            'SELECT consumed_at FROM account_action WHERE public_uuid=?',
            [$token->selector->bytes()],
            [ParameterType::BINARY],
        );
    }

    #[DataProvider('invalidSlots')]
    public function testPendingExpiredRevokedOrMalformedSlotsCannotReauthenticate(string $mutation): void
    {
        $proof = $this->proof(SensitiveAccountAction::Email, ready: 'pending' !== $mutation);
        $changes = match ($mutation) {
            'expired' => ['expires_at' => $this->accounts->clock->now()->format('Y-m-d H:i:s.u')],
            'revoked' => ['revoked_at' => $this->accounts->clock->now()->format('Y-m-d H:i:s.u')],
            'security' => ['security_version' => '2'],
            'malformed' => ['payload' => '{"schema":"urn:foreign:1","data":{}}'],
            default => [],
        };
        if ([] !== $changes) {
            $this->connection->update(
                'account_action',
                $changes,
                ['public_uuid' => $proof->selector->bytes()],
                ['public_uuid' => ParameterType::BINARY],
            );
        }
        $this->denied(fn() => $this->guard($proof));
        self::assertNull($this->consumed($proof));
    }

    public function testAnotherCurrentFamilyCannotUseTheOwnersProof(): void
    {
        $sessions = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $sessions->begin($this->actor)->actor;
        $second = $sessions->begin($this->actor)->actor;
        $proof = $this->proof(SensitiveAccountAction::Email, $first);
        $this->denied(fn() => $this->guard($proof, actor: $second));
        self::assertNull($this->consumed($proof));
        self::assertSame($this->owner, (string) $this->guard($proof, actor: $first)['id']);
    }

    public function testCurrentVersionLinkSubjectAndOwnerAreRechecked(): void
    {
        $proof = $this->proof(SensitiveAccountAction::Email);
        $this->connection->executeStatement('UPDATE account SET version=version+1 WHERE id=?', [$this->owner]);
        $this->denied(fn() => $this->guard($proof));
        $this->connection->executeStatement('UPDATE account SET version=version-1 WHERE id=?', [$this->owner]);
        $this->connection->update(
            'social_identity',
            ['subject' => 'replacement-subject'],
            ['account_id' => $this->owner],
        );
        $this->denied(fn() => $this->guard($proof));
        $this->connection->update(
            'social_identity',
            ['subject' => 'private-bound-subject'],
            ['account_id' => $this->owner],
        );
        $foreign = InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        )
            ->create(new ProviderIdentity('stable-github', 'foreign-social-subject'), $this->accounts->clock->now());
        $this->denied(fn() => $this->guard($proof, actor: $foreign));
        self::assertNull($this->consumed($proof));
        self::assertSame($this->owner, (string) $this->guard($proof)['id']);
    }

    public function testExistingPasswordRequirementAndAmbiguousCredentialsCannotBeBypassed(): void
    {
        $local = $this->accounts->active('LocalProofOwner', 'local-proof@example.invalid');
        $proof = $this->proof(SensitiveAccountAction::Email, $local);
        $this->denied(fn() => $this->guard($proof, actor: $local));
        self::assertSame(
            $this->accounts->internal($local),
            (string) $this->guard(null, actor: $local, password: TestAccounts::PASSWORD)['id'],
        );
        $social = $this->proof(SensitiveAccountAction::Email);
        $this->denied(fn() => $this->guard($social, password: 'unrelated-secret'));
        self::assertNull($this->consumed($social));
    }

    public function testProofFeedsTheOriginalEmailRequestAndConfirmationWithoutInventingContact(): void
    {
        $proof = $this->proof(SensitiveAccountAction::Email);
        $changes = $this->factory()->identityChanges($this->accounts->hasher, $this->accounts->mail);
        $changes->requestEmail($this->actor, '1', 'new-contact@example.invalid', '', $this->accounts->address, $proof);
        self::assertNull($this->connection->fetchOne('SELECT email FROM account WHERE id=?', [$this->owner]));
        self::assertCount(1, $this->accounts->mail->messages);
        self::assertNotNull($this->consumed($proof));
        $changes->confirmEmail($this->accounts->mail->messages[0]->token->reveal(), $this->accounts->address);
        self::assertSame(
            'new-contact@example.invalid',
            $this->connection->fetchOne('SELECT email FROM account WHERE id=?', [$this->owner]),
        );
        self::assertSame(
            '2',
            (string) $this->connection->fetchOne('SELECT security_version FROM account WHERE id=?', [$this->owner]),
        );
    }

    private function factory(): SecurityFactory
    {
        return new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-provider-proof-', 3),
        );
    }

    public function testOriginalUsernameConflictRollsBackProofAndAllDomainEffects(): void
    {
        $this->accounts->active('AlreadyTaken', 'already-taken@example.invalid');
        $proof = $this->proof(SensitiveAccountAction::Username);
        $changes = $this->factory()->identityChanges($this->accounts->hasher, $this->accounts->mail);
        $this->denied(
            fn() => $changes->username($this->actor, '1', 'AlreadyTaken', '', $this->accounts->address, $proof),
            'account.username_unavailable',
        );
        self::assertNull($this->consumed($proof));
        $changes->username($this->actor, '1', 'ChangedHandle', '', $this->accounts->address, $proof);
        self::assertSame(
            'ChangedHandle',
            $this->connection->fetchOne('SELECT username FROM account WHERE id=?', [$this->owner]),
        );
        self::assertNotNull($this->consumed($proof));
    }

    public function testSocialOnlyUserCanEstablishLocalPasswordWithoutInventingEmailRecovery(): void
    {
        $proof = $this->proof(SensitiveAccountAction::Password);
        $recovery = $this->factory()->passwordRecovery($this->accounts->hasher, $this->accounts->mail);
        $password = 'new uncommon local phrase 872';
        $recovery->change($this->actor, '', $password, $this->accounts->address, $proof);
        $name = (string) $this->connection->fetchOne('SELECT username FROM account WHERE id=?', [$this->owner]);
        self::assertSame(
            (string) $this->actor->id,
            (string) $this->accounts->login->password($name, $password, $this->accounts->address)->id,
        );
        self::assertNull($this->connection->fetchOne('SELECT email FROM account WHERE id=?', [$this->owner]));
        $recovery->request('no-contact@example.invalid', $this->accounts->address);
        self::assertSame([], $this->accounts->mail->messages);
    }

    public function testConcurrentProofConsumersHaveExactlyOneWinner(): void
    {
        $proof = $this->proof(SensitiveAccountAction::Email);
        $actor = $this->actor;
        $clock = $this->accounts->clock;
        $hasher = $this->accounts->hasher;
        $this->connection->close();
        $work = static function () use ($proof, $actor, $clock, $hasher): string {
            $connection = SyntheticDatabase::connect();
            try {
                InjectedServices::make(TransactionManager::class, [$connection])->run(
                    fn() => InjectedServices::make(AccountReauthentication::class, [$connection, $hasher, $clock])
                        ->lock($actor, '', SensitiveAccountAction::Email, $proof),
                );

                return 'accepted';
            } catch (DomainException $failure) {
                return $failure->getMessage();
            } finally {
                $connection->close();
            }
        };
        $results = ParallelWorkers::run([$work, $work]);
        sort($results);
        self::assertSame(['accepted', 'account.reauthentication_failed'], $results);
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
        $this->actor = InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        )
            ->create(new ProviderIdentity('stable-github', 'private-bound-subject'), $this->accounts->clock->now());
        $this->owner = $this->accounts->internal($this->actor);
        $this->link = Identity::fromBytes(
            (string) $this->connection->fetchOne(
                'SELECT public_uuid FROM social_identity WHERE account_id=?',
                [$this->owner],
            ),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
