<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Authentication\AccessJwt;
use Calendify\Core\Module\Accounts\Authentication\ApiAccess;
use Calendify\Core\Module\Accounts\Authentication\HumanAccess;
use Calendify\Core\Module\Accounts\Authentication\Sessions;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiAccessTest extends TestCase
{
    private RecordingOperationLogger $logs;
    private Connection $connection;
    private TestAccounts $accounts;
    private ApiAccess $bearer;
    private HumanAccess $human;
    private AuthenticatedAccount $alice;

    /** @return iterable<string, array{string}> */
    public static function invalidated(): iterable
    {
        yield 'blocked' => ["UPDATE account SET state='blocked'"];
        yield 'revision' => ['UPDATE account SET security_version=security_version+1'];
        yield 'expired family' => ["UPDATE account_action SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE kind='refresh'"];
        yield 'revoked family' => ["UPDATE account_action SET revoked_at=UTC_TIMESTAMP(6) WHERE kind='refresh'"];
    }

    public function testHumanPasswordAndRotationUseApiDigestAndThirtyDayAbsoluteFamily(): void
    {
        $first = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $actor = $this->bearer->authenticate($first->access->reveal());
        self::assertSame((string) $this->alice->id, (string) $actor->id);
        self::assertNull($actor->clientCredential);
        self::assertSame((string) $first->actor->sessionFamily, (string) $actor->sessionFamily);
        $row = $this->connection->fetchAssociative(
            "SELECT token_hash,expires_at,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) AS remaining FROM account_action WHERE kind='refresh'",
        );
        self::assertIsArray($row);
        self::assertTrue(hash_equals($first->refresh->digest('api'), (string) $row['token_hash']));
        self::assertFalse(hash_equals($first->refresh->digest(), (string) $row['token_hash']));
        self::assertGreaterThanOrEqual(2591990, (int) $row['remaining']);
        self::assertLessThanOrEqual(2592000, (int) $row['remaining']);
        $second = $this->human->refresh($first->refresh->reveal(), $this->accounts->address);
        self::assertSame($first->refreshExpiresAt->format('c.u'), $second->refreshExpiresAt->format('c.u'));
        self::assertSame((string) $first->actor->sessionFamily, (string) $second->actor->sessionFamily);
        self::assertNotSame($first->refresh->reveal(), $second->refresh->reveal());
        self::assertSame((string) $actor->id, (string) $this->bearer->authenticate($first->access->reveal())->id);
        self::assertSame((string) $actor->id, (string) $this->bearer->authenticate($second->access->reveal())->id);
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND consumed_at IS NOT NULL",
            ),
        );
    }

    public function testNativeAndApiRefreshCannotCrossExchangeOrRevokeEachOther(): void
    {
        $native = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $api = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $this->denied(fn() => $this->human->refresh($native->refresh->reveal(), $this->accounts->address));
        $this->denied(fn() => InjectedServices::make(SessionWorkflow::class, [$this->connection])->rotate($api->refresh),
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND (consumed_at IS NOT NULL OR revoked_at IS NOT NULL)",
            ),
        );
        self::assertSame(
            (string) $native->actor->sessionFamily,
            (string) InjectedServices::make(SessionWorkflow::class, [$this->connection])->rotate(
                $native->refresh,
            )->actor->sessionFamily,
        );
        self::assertSame(
            (string) $this->alice->id,
            (string) $this->human->refresh($api->refresh->reveal(), $this->accounts->address)->actor->id,
        );
    }

    private function denied(callable $work): void
    {
        try {
            $work();
            self::fail('Current authority or credential purpose must reject.');
        } catch (DomainException $failure) {
            self::assertStringStartsWith('authentication.', $failure->getMessage());
        }
    }

    public function testReplayImmediatelyRejectsIssuedAccessAndLatestRefreshButKeepsOtherFamilies(): void
    {
        $first = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $other = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $second = $this->human->refresh($first->refresh->reveal(), $this->accounts->address);
        $this->denied(fn() => $this->human->refresh($first->refresh->reveal(), $this->accounts->address));
        $this->denied(fn() => $this->bearer->authenticate($first->access->reveal()));
        $this->denied(fn() => $this->bearer->authenticate($second->access->reveal()));
        $this->denied(fn() => $this->human->refresh($second->refresh->reveal(), $this->accounts->address));
        self::assertSame((string) $this->alice->id, (string) $this->bearer->authenticate($other->access->reveal())->id);
        self::assertCount(1, $this->logs->matching('authentication.refresh', 'replay'));
    }

    #[DataProvider('invalidated')]
    public function testCurrentStateRejectsBothUnexpiredAccessAndRefresh(string $sql): void
    {
        $login = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $this->connection->executeStatement($sql);
        $this->denied(fn() => $this->bearer->authenticate($login->access->reveal()));
        $this->denied(fn() => $this->human->refresh($login->refresh->reveal(), $this->accounts->address));
    }

    public function testLogoutCurrentKeepsOtherFamilyAndLogoutAllRevokesNativeAndApi(): void
    {
        $first = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $other = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $native = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $this->human->logout($first->actor);
        $this->human->logout($first->actor);
        $this->denied(fn() => $this->bearer->authenticate($first->access->reveal()));
        $this->denied(fn() => $this->human->refresh($first->refresh->reveal(), $this->accounts->address));
        self::assertSame((string) $this->alice->id, (string) $this->bearer->authenticate($other->access->reveal())->id);
        $this->human->logoutEverywhere($other->actor);
        $this->denied(fn() => $this->bearer->authenticate($other->access->reveal()));
        $this->denied(
            fn() => InjectedServices::make(SessionWorkflow::class, [$this->connection])->rotate($native->refresh),
        );
        self::assertSame(
            '3',
            (string) $this->connection->fetchOne(
                'SELECT security_version FROM account WHERE public_uuid=?',
                [$this->alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testMalformedBearerIsAuditedOnceWithoutAttributingUnverifiedClaims(): void
    {
        $before = \count($this->logs->events());
        $this->denied(fn() => $this->bearer->authenticate('not.a.credential'));
        self::assertSame($before + 1, \count($this->logs->events()));
        $row = $this->logs->events()[$before];
        self::assertSame([null, null, null, 'authentication.rejected', 'invalid'],
            [$row['actor'], $row['credential'], $row['resource'], $row['event'], $row['result']]);
    }

    public function testMachineAndUnboundAssertionsCannotRevokeHumanFamilies(): void
    {
        $login = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $before = \count($this->logs->events());
        $this->denied(fn() => $this->human->logout($this->alice));
        $this->denied(fn() => $this->human->logoutEverywhere($this->alice));
        $machine = new AuthenticatedAccount($this->alice->id, $this->alice->securityVersion, Identity::create());
        $this->denied(fn() => $this->human->logout($machine));
        $this->denied(fn() => $this->human->logoutEverywhere($machine));
        self::assertSame($before + 4, \count($this->logs->events()));
        self::assertSame((string) $this->alice->id, (string) $this->bearer->authenticate($login->access->reveal())->id);
    }

    public function testExpiredAccessDoesNotExtendOrInvalidateTheRotatingRefreshFamily(): void
    {
        $first = $this->human->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $this->accounts->clock->sleep(600);
        $this->denied(fn() => $this->bearer->authenticate($first->access->reveal()));
        $next = $this->human->refresh($first->refresh->reveal(), $this->accounts->address);
        self::assertSame($first->refreshExpiresAt->format('c.u'), $next->refreshExpiresAt->format('c.u'));
        self::assertSame((string) $this->alice->id, (string) $this->bearer->authenticate($next->access->reveal())->id);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
        $this->alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $pair = sodium_crypto_sign_keypair();
        $jwt = new AccessJwt(
            $this->accounts->clock,
            'https://issuer.example.invalid',
            'api',
            'one',
            sodium_crypto_sign_secretkey($pair),
            ['one' => sodium_crypto_sign_publickey($pair)],
        );
        $this->bearer = InjectedServices::make(ApiAccess::class, [$this->connection, $jwt]);
        $sessions = new Sessions(
            $this->accounts->login,
            InjectedServices::make(SessionWorkflow::class, [$this->connection, 2592000, 'api']),
            $this->accounts->limits,
        );
        $this->human = InjectedServices::make(
            HumanAccess::class,
            [
                $this->connection,
                $sessions,
                $jwt,
                InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]),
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
