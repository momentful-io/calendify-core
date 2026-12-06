<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Clients\ClientAccess;
use Calendify\Core\Module\Accounts\Clients\ClientCredentials;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Accounts\Clients\ServiceAccounts;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\ClientLifecycleScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use DateTimeImmutable;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientLifecycleTest extends TestCase
{
    private PublicationScenario $base;
    private RecordingOperationLogger $logs;
    private ClientLifecycleScenario $client;

    /** @return iterable<string, array{array<array-key, mixed>, bool}> */
    public static function invalidActions(): iterable
    {
        yield 'empty' => [[], false];
        yield 'duplicate' => [['publication.read', 'publication.read'], false];
        yield 'not a list' => [['action' => 'publication.read'], false];
        yield 'nested input' => [[['publication.read']], false];
        yield 'integer' => [[3], false];
        yield 'wildcard' => [['*'], false];
        yield 'wrong case' => [['Publication.read'], false];
        yield 'global' => [['publication.read'], true];
        yield 'too many' => [array_map(static fn(int $n): string => 'example.action' . $n, range(1, 65)), false];
    }

    /** @return iterable<string, array{int}> */
    public static function expiryOffsets(): iterable
    {
        yield 'past' => [-1];
        yield 'now' => [0];
        yield 'beyond maximum' => [86401];
    }

    public function testServiceIdentityHasNoPasswordContactAutomaticGrantsPublisherOrPersonalState(): void
    {
        $created = InjectedServices::make(
            ServiceAccounts::class,
            [$this->base->connection, $this->base->accounts->clock],
        )->create($this->base->admin, 'SecondIntegration');
        $row = $this->base->connection->fetchAssociative(
            'SELECT kind,state,activated_at,email,email_key,password_hash,id FROM account WHERE public_uuid=?',
            [$created->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame(['integration', 'active'], [$row['kind'], $row['state']]);
        self::assertNotNull($row['activated_at']);
        foreach (['email', 'email_key', 'password_hash'] as $column) {
            self::assertNull($row[$column]);
        }
        foreach (['role_assignment', 'personal_selection'] as $table) {
            self::assertSame(
                0,
                (int) $this->base->connection->fetchOne(
                    'SELECT COUNT(*) FROM ' . $table . ' WHERE account_id=?',
                    [$row['id']],
                ),
            );
        }
        self::assertSame(
            1,
            (int) $this->base->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"),
        );
        $this->denied(
            fn() => $this->base->accounts->login->password(
                'SecondIntegration',
                'not a service password',
                $this->base->accounts->address,
            ),
            'authentication.invalid',
        );
        $this->denied(
            fn() => InjectedServices::make(
                ServiceAccounts::class,
                [$this->base->connection, $this->base->accounts->clock],
            )->create($this->base->admin, 'secondintegration'),
            'account.identifier_conflict',
        );
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('The actual credential lifecycle operation must refuse.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function testIssuanceRequiresCurrentGlobalOperatorAuthorityAnIntegrationTargetAndCurrentTargetGrants(): void
    {
        $this->denied(
            fn() => $this->client->credentials->issue(
                $this->base->owner,
                $this->client->account,
                RoleScope::publisher($this->base->publisher),
                ['publication.read'],
                $this->expiry(),
            ),
            'access.denied',
        );
        $this->denied(
            fn() => $this->client->credentials->issue(
                $this->base->admin,
                $this->base->owner->id,
                RoleScope::publisher($this->base->publisher),
                ['publication.read'],
                $this->expiry(),
            ),
            'credential.integration_account_required',
        );
        $this->denied(fn() => $this->client->issue(['publication.delete']), 'credential.action_not_granted');
        $this->denied(fn() => $this->client->issue(['event.manage'], RoleScope::publisher(Identity::create())),
            'resource.not_found');
        $this->removeConfiguredAction('event.manage');
        $this->denied(fn() => $this->client->issue(['event.manage']), 'credential.action_not_granted');
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
    }

    private function expiry(): DateTimeImmutable
    {
        return $this->base->accounts->clock->now()->modify('+1 hour');
    }

    /** Remove only the selected grant from this synthetic deployment configuration. */
    private function removeConfiguredAction(string $action): void
    {
        $rules = FixturePolicies::roles($this->base->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        foreach ($rules->keys() as $key) {
            $rules->define($key, array_values(array_diff($rules->permissions($key), [$action])));
        }
    }

    /** @param array<array-key, mixed> $actions */
    #[DataProvider('invalidActions')]
    public function testMalformedDuplicateOverlargeAndGlobalScopesAreRefusedBeforeIssuance(
        array $actions,
        bool $global,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->client->issue($actions, $global ? RoleScope::global() : null);
    }

    #[DataProvider('expiryOffsets')]
    public function testExpiryMustBeExplicitFutureAndWithinConfiguredMaximum(int $offset): void
    {
        $this->denied(fn() => $this->client->issue(
            expiresAt: $this->base->accounts->clock
            ->now()->modify(($offset < 0 ? '' : '+') . $offset . ' seconds'),
        ), 'credential.expiry_outside_policy');
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
    }

    public function testActualSecretExchangeAndDerivedJwtRetainScopeAndStoreOnlyTheSeparatedDigest(): void
    {
        $event = $this->base->event();
        $key = $this->client->issue(['publication.read'], RoleScope::publication($event->id));
        $wire = $key->secret->reveal();
        $row = $this->base->connection->fetchAssociative(
            'SELECT token_hash,publication_id,publisher_id FROM api_client_credential',
        );
        self::assertIsArray($row);
        self::assertSame($key->secret->digest(), $row['token_hash']);
        self::assertNotSame($wire, $row['token_hash']);
        self::assertSame($this->base->internal($event->id), (string) $row['publication_id']);
        self::assertNull($row['publisher_id']);
        $token = $this->client->access->exchange($wire, $this->base->accounts->address);
        self::assertEquals($this->base->accounts->clock->now()->modify('+10 minutes'), $token->expiresAt);
        $actor = $this->client->access->authenticate($token->reveal());
        self::assertSame((string) $this->client->account, (string) $actor->id);
        self::assertSame((string) $key->secret->selector, (string) $actor->clientCredential);
        self::assertNotNull($this->base->publications->get($actor, $event->id));
        $other = $this->base->event('outside-token-scope');
        self::assertNull($this->base->publications->get($actor, $other->id));
        $this->denied(
            fn() => InjectedServices::make(
                PublicationEdits::class,
                [$this->base->connection, $this->base->accounts->clock, $this->base->types],
            )->update($actor, $event->id, '1', EntryPatch::in('en')->withTitle('Read key cannot write')),
            'access.denied',
        );
        $audit = (string) json_encode($this->logs->events(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($wire, $audit);
        self::assertStringNotContainsString(substr($wire, 37), $audit);
        self::assertStringNotContainsString($token->reveal(), $audit);
    }

    public function testWrongConfirmationUnknownAndMalformedCredentialsShareGenericFailureAndSanitizedAudit(): void
    {
        $key = $this->client->issue();
        $wire = $key->secret->reveal();
        $this->base->connection->executeStatement(
            'UPDATE api_client_credential SET token_hash=?',
            [ConfirmationToken::parse($wire)->digest()],
            [ParameterType::BINARY],
        );
        foreach ([$wire, ClientSecret::issue()->reveal(), 'malformed-private-looking-input'] as $input) {
            $this->denied(fn() => $this->client->login->authenticate($input, $this->base->accounts->address),
                'authentication.invalid');
        }
        self::assertSame(['invalid', 'invalid', 'invalid'],
            array_column($this->logs->matching('authentication.client'), 'result'));
        self::assertSame([null, null, null], array_column($this->logs->matching('authentication.client'), 'actor'));
    }

    public function testRotationOverlapThenTargetedRevokeStopsOldDerivedTokensButLeavesTheOtherCredentialUsable(): void
    {
        $first = $this->client->issue();
        $second = $this->client->issue();
        $one = $this->client->access->exchange($first->secret->reveal(), $this->base->accounts->address);
        $two = $this->client->access->exchange($second->secret->reveal(), $this->base->accounts->address);
        self::assertInstanceOf(AuthenticatedAccount::class, $this->client->access->authenticate($one->reveal()));
        self::assertInstanceOf(AuthenticatedAccount::class, $this->client->access->authenticate($two->reveal()));
        $this->client->credentials->revoke($this->base->admin, $first->secret->selector);
        $this->client->credentials->revoke($this->base->admin, $first->secret->selector);
        $this->denied(fn() => $this->client->access->authenticate($one->reveal()), 'authentication.invalid');
        $this->denied(fn() => $this->client->access->exchange($first->secret->reveal(), $this->base->accounts->address),
            'authentication.invalid');
        self::assertSame(
            (string) $second->secret->selector,
            (string) $this->client->access->authenticate($two->reveal())->clientCredential,
        );
        self::assertCount(1, $this->logs->matching('credential.revoke'));
    }

    public function testBlockedAccountsStillAllowOperatorRevocationAndEpochChangesInvalidateOldCredentials(): void
    {
        $key = $this->client->issue();
        $token = $this->client->access->exchange($key->secret->reveal(), $this->base->accounts->address);
        $this->base->connection->executeStatement(
            "UPDATE account SET state='blocked' WHERE public_uuid=?",
            [$this->client->account->bytes()],
            [ParameterType::BINARY],
        );
        $this->denied(fn() => $this->client->access->authenticate($token->reveal()), 'authentication.invalid');
        $this->client->credentials->revoke($this->base->admin, $key->secret->selector);
        self::assertNotNull($this->base->connection->fetchOne('SELECT revoked_at FROM api_client_credential'));
        $this->base->connection->executeStatement(
            "UPDATE account SET state='active',security_version=security_version+1 WHERE public_uuid=?",
            [$this->client->account->bytes()],
            [ParameterType::BINARY],
        );
        $this->denied(fn() => $this->client->access->exchange($key->secret->reveal(), $this->base->accounts->address),
            'authentication.invalid');
    }

    public function testCredentialExpiryBoundsTheJwtAndDatabaseExpiryStopsEvenAnAlreadyAuthenticatedActor(): void
    {
        $key = $this->client->issue(expiresAt: $this->base->accounts->clock->now()->modify('+30 seconds'));
        $token = $this->client->access->exchange($key->secret->reveal(), $this->base->accounts->address);
        self::assertEquals($key->expiresAt, $token->expiresAt);
        $actor = $this->client->access->authenticate($token->reveal());
        $event = $this->base->event();
        $this->base->connection->executeStatement('SET timestamp=1792929630.000000');
        $this->denied(fn() => $this->base->publications->get($actor, $event->id), 'authentication.no_longer_valid');
        $this->denied(fn() => $this->client->access->authenticate($token->reveal()), 'authentication.invalid');
        $this->base->accounts->clock->sleep(30);
        $this->denied(fn() => $this->client->access->authenticate($token->reveal()), 'authentication.invalid');
    }

    public function testClientLimitsAreDurableAcrossIndependentStorageInstancesAndAuditContainsOnlyCodes(): void
    {
        $key = $this->client->issue();
        $settings = ['client-address' => 100, 'client-credential' => 1];
        $dir = $this->base->accounts->securityDirectory;
        $limiter = new SecurityLimits($dir, str_repeat('synthetic-only-key', 3), $settings);
        $login = new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->base->connection]), $limiter,
        );
        $wrong = (string) $key->secret->selector . '.' . str_repeat('A', 43);
        $this->denied(fn() => $login->authenticate($wrong, $this->base->accounts->address), 'authentication.invalid');
        $second = new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->base->connection]),
            new SecurityLimits($dir, str_repeat('synthetic-only-key', 3), $settings));
        try {
            $second->authenticate($wrong, $this->base->accounts->address);
            self::fail('A new application service must retain the failed credential counter.');
        } catch (LimitExceeded) {
            self::assertSame(['invalid', 'limited'],
                array_column($this->logs->matching('authentication.client'), 'result'));
        }
    }

    public function testScopeInsertAndRevocationUpdateFailuresRollBackAllCredentialState(): void
    {
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_credential_scope_failure AFTER INSERT ON api_client_scope FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented credential scope failure'",
        );
        try {
            $this->client->issue();
            self::fail('Failed scope insertion must roll back credential and scopes.');
        } catch (DatabaseException) {
            self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
            self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM api_client_scope'));
        }
        $this->base->connection->executeStatement('DROP TRIGGER invented_credential_scope_failure');
        $key = $this->client->issue();
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_revoke_write_failure AFTER UPDATE ON api_client_credential FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented revoke write failure'",
        );
        try {
            $this->client->credentials->revoke($this->base->admin, $key->secret->selector);
            self::fail('Failed revocation write must restore the active credential.');
        } catch (DatabaseException) {
            self::assertNull($this->base->connection->fetchOne('SELECT revoked_at FROM api_client_credential'));
            self::assertInstanceOf(
                AuthenticatedAccount::class,
                $this->client->access->authenticate(
                    $this->client->access
                        ->exchange($key->secret->reveal(), $this->base->accounts->address)->reveal(),
                ),
            );
        }
    }

    public function testRevocationCommittedAfterAnEarlierAuthenticationSnapshotStillPreventsDerivedAccess(): void
    {
        $key = $this->client->issue();
        $token = $this->client->access->exchange($key->secret->reveal(), $this->base->accounts->address);
        $operator = $this->base->admin;
        $login = $this->client->login;
        $jwt = $this->client->jwt;
        $this->base->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($operator, $key): string {
                $connection = SyntheticDatabase::connect();
                try {
                    $connection->executeStatement('SET timestamp=1792929600.000000');
                    InjectedServices::make(ClientCredentials::class, [$connection, 86400])->revoke(
                        $operator,
                        $key->secret->selector,
                    );

                    return 'revoked';
                } finally {
                    $connection->close();
                }
            },
            static function (InstallationQueryGate $gate) use ($login, $jwt, $token): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    $connection->executeStatement('SET timestamp=1792929600.000000');
                    InjectedServices::make(ClientAccess::class, [$connection, $login, $jwt])->authenticate(
                        $token->reveal(),
                    );

                    return 'authenticated';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['revoked', 'authentication.invalid'], $results);
    }

    public function testRealIssuedWriteAndPrivateReadStillApplyCurrentRoleAndModerationPolicy(): void
    {
        $event = $this->base->event(visibility: 'private');
        $key = $this->client->issue(['event.manage', 'publication.read_private']);
        $actor = $this->client->access->authenticate(
            $this->client->access
                ->exchange($key->secret->reveal(), $this->base->accounts->address)->reveal(),
        );
        self::assertNotNull($this->base->publications->get($actor, $event->id));
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        self::assertSame(
            '2',
            $edits->update(
                $actor,
                $event->id,
                '1',
                EntryPatch::in('en')->withTitle('Authorized client update'),
            )->version,
        );
        $this->removeConfiguredAction('event.manage');
        $this->denied(fn() => $edits->update($actor, $event->id, '2', EntryPatch::in('en')->withTitle('Role removed')),
            'access.denied');
        $moderator = $this->base->editor('ClientModerator', ['moderation.hold']);
        InjectedServices::make(Moderation::class, [$this->base->connection, $this->base->accounts->clock])->hold(
            $moderator,
            $event->id,
            '2',
            'Invented hold',
        );
        self::assertNull($this->base->publications->get($actor, $event->id));
        $this->denied(fn() => $this->client->credentials->revoke($this->base->owner, $key->secret->selector),
            'access.denied');
    }

    public function testFailedServiceIdentityInsertCreatesNoAccountOrAutomaticState(): void
    {
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_service_insert_failure AFTER INSERT ON account FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented service insert failure'",
        );
        try {
            InjectedServices::make(ServiceAccounts::class, [$this->base->connection, $this->base->accounts->clock])
                ->create($this->base->admin, 'FailedIntegration');
            self::fail('The failed service insertion must leave no account or automatic state.');
        } catch (DatabaseException) {
            self::assertSame(
                0,
                (int) $this->base->connection->fetchOne(
                    "SELECT COUNT(*) FROM account WHERE username='FailedIntegration'",
                ),
            );
            self::assertSame(
                1,
                (int) $this->base->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"),
            );
        }
    }

    public function testIncompleteInstallationRefusesEvenMalformedExchangeBeforeConsumingSecurityState(): void
    {
        $key = $this->client->issue();
        $limits = new SecurityLimits(
            $this->base->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
            ['client-address' => 1, 'client-credential' => 1],
        );
        $login = new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->base->connection]), $limits,
        );
        $row = $this->base->connection->fetchAssociative(
            'SELECT * FROM calendify_migration_versions ORDER BY version DESC LIMIT 1',
        );
        self::assertIsArray($row);
        $this->base->connection->delete('calendify_migration_versions', ['version' => $row['version']]);
        $this->denied(fn() => $login->authenticate('malformed', $this->base->accounts->address),
            'installation.unsupported_or_incomplete_schema');
        self::assertCount(0, $this->logs->matching('authentication.client'));
        $this->base->connection->insert('calendify_migration_versions', $row);
        self::assertSame(
            (string) $this->client->account,
            (string) $login->authenticate($key->secret->reveal(), $this->base->accounts->address)->actor->id,
        );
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
        $this->client = new ClientLifecycleScenario($this->base, ['event.manage', 'publication.read_private']);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
