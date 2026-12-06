<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Access\Persistence\SessionRows;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Authentication\Sessions;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionsTest extends TestCase
{
    private RecordingOperationLogger $logs;
    private Connection $connection;
    private TestAccounts $accounts;
    private Sessions $sessions;
    private AuthenticatedAccount $alice;

    /** @return iterable<string, array{string}> */
    public static function invalidated(): iterable
    {
        yield 'blocked' => ["UPDATE account SET state='blocked'"];
        yield 'pending' => ["UPDATE account SET state='pending'"];
        yield 'not activated' => ['UPDATE account SET activated_at=NULL'];
        yield 'integration' => ["UPDATE account SET kind='integration'"];
        yield 'revision' => ['UPDATE account SET security_version=security_version+1'];
        yield 'expired' => ["UPDATE account_action SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE kind='refresh'"];
        yield 'revoked' => ["UPDATE account_action SET revoked_at=UTC_TIMESTAMP(6) WHERE kind='refresh'"];
    }

    /** @return iterable<string, array{int}> */
    public static function invalidLifetimes(): iterable
    {
        yield 'zero' => [0];
        yield 'below minimum' => [59];
        yield 'above maximum' => [2592001];
    }

    public function testPasswordLoginIssuesOnlyAnOwnedFamilyAndDigestWithAnAbsoluteDeadline(): void
    {
        $login = $this->sessions->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame((string) $this->alice->id, (string) $login->actor->id);
        self::assertNotNull($login->actor->sessionFamily);
        self::assertNull($login->actor->clientCredential);
        self::assertSame('Alice', $this->current($login->actor));
        $row = $this->connection->fetchAssociative(
            "SELECT account_id,family_id,token_hash,expires_at,security_version,payload FROM account_action WHERE kind='refresh'",
        );
        self::assertIsArray($row);
        self::assertSame($this->accounts->internal($this->alice), (string) $row['account_id']);
        self::assertTrue(hash_equals($login->refresh->digest(), (string) $row['token_hash']));
        self::assertSame($login->actor->sessionFamily->bytes(), $row['family_id']);
        self::assertSame($login->expiresAt->format('Y-m-d H:i:s.u'), $row['expires_at']);
        self::assertSame('2', (string) $row['security_version']);
        $payload = json_decode((string) $row['payload'], true);
        self::assertSame('urn:calendify:payload:action-refresh:1', $payload['schema']);
        self::assertSame([], $payload['data']);
        $remaining = (int) $this->connection->fetchOne(
            "SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) FROM account_action WHERE kind='refresh'",
        );
        self::assertGreaterThanOrEqual(43190, $remaining);
        self::assertLessThanOrEqual(43200, $remaining);
    }

    private function current(AuthenticatedAccount $actor): string
    {
        return InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->current(
            $actor,
        )->username;
    }

    public function testRotationPreservesFamilyAndDeadlineWithoutInvalidatingAnExistingFamilyAssertion(): void
    {
        $first = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $second = $this->sessions->refresh($first->refresh->reveal(), $this->accounts->address);
        $third = $this->sessions->refresh($second->refresh->reveal(), $this->accounts->address);
        self::assertSame((string) $first->actor->sessionFamily, (string) $third->actor->sessionFamily);
        self::assertSame($first->expiresAt->format('c.u'), $third->expiresAt->format('c.u'));
        self::assertNotSame((string) $first->refresh->selector, (string) $third->refresh->selector);
        self::assertSame('Alice', $this->current($first->actor));
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND consumed_at IS NOT NULL",
            ),
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND consumed_at IS NULL AND revoked_at IS NULL",
            ),
        );
    }

    public function testConsumedTokenReplayCommitsFamilyRevocationAndPreservesOtherFamilies(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        $other = $store->begin($this->alice);
        $latest = $store->rotate($first->refresh);
        $this->denied(fn() => $this->sessions->refresh($first->refresh->reveal(), $this->accounts->address));
        $this->denied(fn() => $this->current($latest->actor), 'authentication.no_longer_valid');
        $this->denied(fn() => $this->sessions->refresh($latest->refresh->reveal(), $this->accounts->address));
        self::assertSame('Alice', $this->current($other->actor));
        self::assertCount(1, $this->logs->matching('authentication.refresh', 'replay'));
        self::assertSame(
            '2',
            $this->connection->fetchOne(
                'SELECT CAST(security_version AS CHAR) FROM account WHERE public_uuid=?',
                [$this->alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    private function denied(callable $work, string $code = 'authentication.invalid'): void
    {
        try {
            $work();
            self::fail('An invalid or revoked authentication must not continue.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testGuessedSecretOrConfirmationPurposeCannotRevokeTheSelectedFamily(): void
    {
        $login = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $wire = $login->refresh->reveal();
        $wire[37] = 'A' === $wire[37] ? 'B' : 'A';
        $this->denied(fn() => $this->sessions->refresh($wire, $this->accounts->address));
        $this->denied(
            fn() => $this->sessions->refresh(
                $this->accounts->mail->messages[0]->token->reveal(),
                $this->accounts->address,
            ),
        );
        self::assertSame('Alice', $this->current($login->actor));
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND revoked_at IS NOT NULL",
            ),
        );
    }

    #[DataProvider('invalidated')]
    public function testUnusableCurrentAccountOrFamilyCannotRefreshOrReadTheCurrentIdentity(string $sql): void
    {
        $login = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $this->connection->executeStatement($sql);
        $this->denied(fn() => $this->sessions->refresh($login->refresh->reveal(), $this->accounts->address));
        $this->denied(fn() => $this->current($login->actor), 'authentication.no_longer_valid');
        self::assertSame(
            1,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='refresh'"),
        );
    }

    public function testLogoutIsIdempotentAndDeniesBothSessionAndRefreshWhileAnotherLoginSurvives(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        $other = $store->begin($this->alice);
        $this->sessions->logout($first->actor);
        $this->sessions->logout($first->actor);
        $this->denied(fn() => $this->current($first->actor), 'authentication.no_longer_valid');
        $this->denied(fn() => $this->sessions->refresh($first->refresh->reveal(), $this->accounts->address));
        self::assertSame('Alice', $this->current($other->actor));
        self::assertCount(1, $this->logs->matching('authentication.logout'));
    }

    public function testLogoutEverywhereInvalidatesAllFamiliesAndAFreshPasswordLoginCanContinue(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        $other = $store->begin($this->alice);
        InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->logoutEverywhere(
            $first->actor,
        );
        foreach ([$first, $other] as $old) {
            $this->denied(fn() => $this->current($old->actor), 'authentication.no_longer_valid');
            $this->denied(fn() => $this->sessions->refresh($old->refresh->reveal(), $this->accounts->address));
        }
        $fresh = $this->sessions->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame('3', $fresh->actor->securityVersion);
        self::assertSame('Alice', $this->current($fresh->actor));
    }

    public function testFailureAfterRotationWritesRollsBackConsumptionAndReplacement(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        $this->connection->executeStatement(
            "CREATE TRIGGER invented_refresh_failure BEFORE INSERT ON account_action FOR EACH ROW BEGIN IF NEW.kind='refresh' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic replacement write failure'; END IF; END",
        );
        try {
            $store->rotate($first->refresh);
            self::fail('A failed replacement insert must roll back consumption and the complete rotation.');
        } catch (DatabaseException) {
            self::assertSame(
                1,
                (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND consumed_at IS NULL",
                ),
            );
            self::assertSame(
                1,
                (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='refresh'"),
            );
            self::assertSame('Alice', $this->current($first->actor));
        } finally {
            $this->connection->executeStatement('DROP TRIGGER invented_refresh_failure');
        }
        self::assertSame('Alice', $this->current($store->rotate($first->refresh)->actor));
    }

    public function testConcurrentReuseProducesOneRotationThenCommittedReplayRevocation(): void
    {
        $first = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $this->connection->close();
        $work = static function () use ($first): string {
            $connection = SyntheticDatabase::connect();
            try {
                InjectedServices::make(SessionWorkflow::class, [$connection])->rotate($first->refresh);

                return 'rotated';
            } catch (DomainException $failure) {
                return $failure->getMessage();
            } finally {
                $connection->close();
            }
        };
        $results = ParallelWorkers::run([$work, $work]);
        sort($results);
        self::assertSame(['authentication.invalid', 'rotated'], $results);
        $this->connection = SyntheticDatabase::connect(operationLogger: $this->logs);
        $this->denied(fn() => $this->current($first->actor), 'authentication.no_longer_valid');
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND revoked_at IS NOT NULL",
            ),
        );
    }

    public function testARevocationAfterAnEarlierSnapshotPreventsRefresh(): void
    {
        $first = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $this->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($first): string {
                $connection = SyntheticDatabase::connect();
                try {
                    InjectedServices::make(SessionWorkflow::class, [$connection])->logout($first->actor);

                    return 'revoked';
                } finally {
                    $connection->close();
                }
            },
            static function (InstallationQueryGate $gate) use ($first): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    InjectedServices::make(SessionWorkflow::class, [$connection])->rotate($first->refresh);

                    return 'rotated';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['revoked', 'authentication.invalid'], $results);
    }

    public function testProtectedDomainWritesRecheckSessionRevocationBeforeTheirEffect(): void
    {
        $this->accounts->grant($this->alice, $this->accounts->role(['publisher.create']));
        $first = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($this->alice);
        $publishingAccounts = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
        $publishingAccounts->createManaged($first->actor, 'Invented allowed publisher');
        $this->sessions->logout($first->actor);
        $this->denied(fn() => $publishingAccounts->createManaged($first->actor, 'Invented denied publisher'),
            'authentication.no_longer_valid');
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
    }

    public function testMalformedRefreshAttemptsAreLimitedAcrossNewServiceInstances(): void
    {
        $limits = new SecurityLimits(
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
            ['refresh-address' => 2],
        );
        $operation = new Sessions(
            $this->accounts->login,
            InjectedServices::make(SessionWorkflow::class, [$this->connection]),
            $limits,
        );
        $this->denied(fn() => $operation->refresh('malformed', $this->accounts->address));
        $this->denied(fn() => $operation->refresh('also-malformed', $this->accounts->address));
        $next = new Sessions(
            $this->accounts->login,
            InjectedServices::make(SessionWorkflow::class, [$this->connection]),
            new SecurityLimits(
                $this->accounts->securityDirectory,
                str_repeat('synthetic-only-key', 3),
                ['refresh-address' => 2],
            ),
        );
        $this->expectException(LimitExceeded::class);
        $next->refresh('another-malformed', $this->accounts->address);
    }

    public function testOneAccountCannotUseAnotherAccountsFamilyOrBeginFromAnExistingSession(): void
    {
        $other = $this->accounts->active('Bob', 'bob@example.invalid');
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        $second = $store->begin($other);
        $forged = new AuthenticatedAccount(
            $this->alice->id,
            $this->alice->securityVersion,
            sessionFamily: $second->actor->sessionFamily,
        );
        $this->denied(fn() => $this->current($forged), 'authentication.no_longer_valid');
        $store->logout($forged);
        self::assertSame('Bob', $this->current($second->actor));
        $this->denied(fn() => $store->begin($first->actor), 'authentication.password_required');
    }

    public function testIncompleteInstallationRefusesMalformedRefreshBeforeLimitsOrAuditAreConsumed(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        $limits = new SecurityLimits(
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
            ['refresh-address' => 1],
        );
        $operation = new Sessions($this->accounts->login, $store, $limits);
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM calendify_migration_versions ORDER BY version DESC LIMIT 1',
        );
        self::assertIsArray($row);
        $this->connection->delete('calendify_migration_versions', ['version' => $row['version']]);
        $this->denied(fn() => $operation->refresh('malformed', $this->accounts->address),
            'installation.unsupported_or_incomplete_schema');
        self::assertSame([], $this->logs->matching('authentication.refresh'));
        $this->connection->insert('calendify_migration_versions', $row);
        self::assertSame(
            'Alice',
            $this->current($operation->refresh($first->refresh->reveal(), $this->accounts->address)->actor),
        );
    }

    public function testMultipleLiveRowsForOneFamilyFailClosedWithoutAReplacement(): void
    {
        $store = InjectedServices::make(SessionWorkflow::class, [$this->connection]);
        $first = $store->begin($this->alice);
        self::assertNotNull($first->actor->sessionFamily);
        (new SessionRows($this->connection))->insert(
            $this->accounts->internal($this->alice),
            $this->alice,
            $first->actor->sessionFamily,
            $first->expiresAt,
        );
        $this->denied(fn() => $this->current($first->actor), 'authentication.no_longer_valid');
        $this->denied(fn() => $this->sessions->refresh($first->refresh->reveal(), $this->accounts->address));
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='refresh' AND consumed_at IS NULL",
            ),
        );
    }

    #[DataProvider('invalidLifetimes')]
    public function testFamilyLifetimeConfigurationIsFiniteAndBounded(int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        InjectedServices::make(SessionWorkflow::class, [$this->connection, $seconds]);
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
        $this->sessions = new Sessions(
            $this->accounts->login,
            InjectedServices::make(SessionWorkflow::class, [$this->connection]),
            $this->accounts->limits,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
