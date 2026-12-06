<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SessionRows;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Clients\ClientAccess;
use Calendify\Core\Module\Personal\Source\PersonalSources;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Accounts\ClientLifecycleScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/** Real current-assertion failures and committed anonymous receipts; invented data only. */
final class AuthenticationDenialTest extends TestCase
{
    private PublicationScenario $s;
    private RecordingOperationLogger $logs;

    /** @return iterable<string,array{string}> */
    public static function accountFailures(): iterable
    {
        foreach (['missing', 'revision', 'blocked', 'pending', 'kind'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** @return iterable<string,array{string}> */
    public static function sessionFailures(): iterable
    {
        foreach (['revoked', 'expired', 'foreign', 'duplicate'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** @return iterable<string,array{string}> */
    public static function clientFailures(): iterable
    {
        foreach (['revoked', 'expired', 'revision', 'empty', 'foreign', 'unbound'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** @return iterable<string,array{string}> */
    public static function bearerFailures(): iterable
    {
        foreach (['malformed', 'tampered', 'revoked'] as $mode) {
            yield $mode => [$mode];
        }
    }

    #[DataProvider('accountFailures')]
    public function testInvalidAccountAssertionsProduceOnlyAnAnonymousReceipt(string $mode): void
    {
        $actor = $this->s->owner;
        if ('missing' === $mode) {
            $actor = new AuthenticatedAccount(Identity::create(), '1');
        } elseif ('revision' === $mode) {
            $actor = new AuthenticatedAccount($actor->id, '999');
        } else {
            $column = 'kind' === $mode ? 'kind' : 'state';
            $value = match ($mode) {
                'kind' => 'integration',
                'blocked' => 'blocked',
                default => 'pending',
            };
            $this->s->connection->executeStatement(
                'UPDATE account SET ' . $column . '=? WHERE public_uuid=?',
                [$value, $actor->id->bytes()],
                [ParameterType::STRING, ParameterType::BINARY],
            );
        }
        $before = $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'");
        $this->refused(
            fn() => InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])->current(
                $actor,
            ),
        );
        self::assertSame($before, $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        $this->oneReceipt();
    }

    private function refused(Closure $operation, string $code = 'authentication.no_longer_valid'): void
    {
        try {
            $operation();
            self::fail('Invalid authentication unexpectedly continued.');
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    private function oneReceipt(): void
    {
        $rows = $this->receipts();
        self::assertCount(1, $rows);
        self::assertSame('invalid', $rows[0]['result']);
        foreach (['actor', 'credential', 'resource', 'reasonCode'] as $field) {
            self::assertNull($rows[0][$field] ?? null);
        }
        self::assertFalse($this->s->connection->isTransactionActive());
    }

    /** @return list<array<string,mixed>> */
    private function receipts(): array
    {
        return $this->logs->matching('authentication.rejected');
    }

    #[DataProvider('sessionFailures')]
    public function testInvalidSessionFamilyRechecksAreAuditedWithoutAttributingTheAssertion(string $mode): void
    {
        $session = InjectedServices::make(SessionWorkflow::class, [$this->s->connection])->begin($this->s->owner);
        $actor = $session->actor;
        self::assertNotNull($actor->sessionFamily);
        if ('foreign' === $mode) {
            $actor = new AuthenticatedAccount(
                $this->s->admin->id,
                $this->s->admin->securityVersion,
                sessionFamily: $actor->sessionFamily,
            );
        } elseif ('duplicate' === $mode) {
            (new SessionRows($this->s->connection))->insert(
                $this->s->accounts->internal($actor),
                $actor,
                $actor->sessionFamily,
                $session->expiresAt,
            );
        } else {
            $this->s->connection->executeStatement(
                'UPDATE account_action SET ' . ('expired' === $mode ? 'expires_at' : 'revoked_at')
                . "='2000-01-01 00:00:00.000000' WHERE kind='refresh'",
            );
        }
        $this->refused(
            fn() => InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])->current(
                $actor,
            ),
        );
        $this->oneReceipt();
    }

    #[DataProvider('clientFailures')]
    public function testInvalidClientBindingRechecksHaveNoGuessedPrincipalOrCredential(string $mode): void
    {
        $client = new ClientAuthorityScenario($this->s, ['publication.read']);
        $actor = $client->credential(['publication.read']);
        match ($mode) {
            'revoked' => $this->s->connection->executeStatement(
                "UPDATE api_client_credential SET revoked_at='2000-01-01'",
            ),
            'expired' => $this->s->connection->executeStatement(
                "UPDATE api_client_credential SET created_at='1999-12-31',expires_at='2000-01-01'",
            ),
            'revision' => $this->s->connection->executeStatement(
                'UPDATE api_client_credential SET security_version=security_version+1',
            ),
            'empty' => $this->s->connection->executeStatement('DELETE FROM api_client_scope'),
            default => null,
        };
        if ('foreign' === $mode) {
            $actor = new AuthenticatedAccount(
                $this->s->owner->id,
                $this->s->owner->securityVersion,
                $actor->clientCredential,
            );
        } elseif ('unbound' === $mode) {
            $actor = new AuthenticatedAccount($actor->id, $actor->securityVersion);
        }
        $this->refused(fn() => $this->s->publications->get($actor, Identity::create()));
        $this->oneReceipt();
        self::assertSame([], $this->logs->matching('authorization.denied'));
    }

    #[DataProvider('bearerFailures')]
    public function testMalformedTamperedAndRevokedBearerTokensHaveOneReceiptAndTheExistingError(string $mode): void
    {
        $client = new ClientLifecycleScenario($this->s, ['publication.read']);
        $issued = $client->issue();
        $token = $client->access->exchange($issued->secret->reveal(), $this->s->accounts->address)->reveal();
        if ('malformed' === $mode) {
            $token = 'Invented.invalid.token.sentinel';
        } elseif ('tampered' === $mode) {
            $at = strrpos($token, '.') + 2;
            $token[$at] = 'A' === $token[$at] ? 'B' : 'A';
        } else {
            $client->credentials->revoke($this->s->admin, $issued->secret->selector);
        }
        $this->refused(fn() => $client->access->authenticate($token), 'authentication.invalid');
        $this->oneReceipt();
    }

    public function testSuccessfulRechecksAndExistingClientExchangeFailureDoNotGainDuplicateAudit(): void
    {
        $client = new ClientLifecycleScenario($this->s, ['publication.read']);
        $issued = $client->issue();
        $wire = $client->access->exchange($issued->secret->reveal(), $this->s->accounts->address)->reveal();
        self::assertSame((string) $client->account, (string) $client->access->authenticate($wire)->id);
        self::assertSame(
            (string) $this->s->owner->id,
            (string) InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])
                ->current($this->s->owner)->id,
        );
        $client->credentials->revoke($this->s->admin, $issued->secret->selector);
        $this->refused(fn() => $client->access->exchange($issued->secret->reveal(), $this->s->accounts->address),
            'authentication.invalid');
        self::assertCount(0, $this->receipts());
        self::assertCount(1, $this->logs->matching('authentication.client', 'invalid'));
    }

    public function testLateCurrentFailureRollsBackDomainEffectsAndCommitsOnlyTheAnonymousFailure(): void
    {
        $name = $this->s->connection->fetchOne("SELECT display_name FROM account WHERE kind='managed'");
        $actor = new AuthenticatedAccount($this->s->owner->id, '999');
        $this->refused(
            fn() => InjectedServices::make(Transactions::class, [$this->s->connection])->run(
                function () use ($actor): void {
                    $this->s->connection->executeStatement(
                        "UPDATE account SET display_name='Rolled back invented sentinel',version=version+1 WHERE kind='managed'",
                    );
                    InjectedServices::make(CurrentAccount::class, [$this->s->connection])->lock($actor);
                },
            ),
        );
        self::assertSame(
            $name,
            $this->s->connection->fetchOne("SELECT display_name FROM account WHERE kind='managed'"),
        );
        self::assertSame(
            '1',
            (string) $this->s->connection->fetchOne("SELECT version FROM account WHERE kind='managed'"),
        );
        $this->oneReceipt();
    }

    public function testMalformedBearerDoesNotLookUpAnyPrincipalOrPrivateResource(): void
    {
        $client = new ClientLifecycleScenario($this->s, ['publication.read']);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log, operationLogger: $this->logs);
        try {
            $access = InjectedServices::make(ClientAccess::class, [$connection, $client->login, $client->jwt]);
            $this->refused(fn() => $access->authenticate('Invented.invalid.token.sentinel'), 'authentication.invalid');
            foreach (
                [
                    'FROM account ',
                    'FROM api_client_credential ',
                    'FROM role',
                    'FROM publication ',
                    'personal_selection',
                    'collection_run',
                    'collection_subscription',
                ] as $needle
            ) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $needle)),
                    ));
            }
            $this->oneReceipt();
        } finally {
            $connection->close();
        }
    }

    public function testLogFailureSurfacesSafelyWhilePreservingTheOriginalAuthenticationDenial(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log')->willThrowException(new RuntimeException('private synthetic sink sentinel'));
        $connection = SyntheticDatabase::connect(operationLogger: $logger);
        $errors = tempnam(sys_get_temp_dir(), 'calendify-denial-');
        self::assertIsString($errors);
        $previous = ini_set('error_log', $errors);
        try {
            $operation = InjectedServices::make(Accounts::class, [$connection, $this->s->accounts->clock]);
            $this->refused(fn() => $operation->current(new AuthenticatedAccount(Identity::create(), '1')));
            self::assertFalse($connection->isTransactionActive());
            self::assertSame([], $this->receipts());
            $failure = file_get_contents($errors);
            self::assertIsString($failure);
            self::assertStringContainsString('calendify.operation_log_write_failed', $failure);
            self::assertStringNotContainsString('sentinel', $failure);
        } finally {
            ini_set('error_log', $previous);
            unlink($errors);
            $connection->close();
        }
    }

    public function testReaderAuthenticationDenialLogsWithoutReadingPrivateSelectionsOrWritingSqlAudit(): void
    {
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries, operationLogger: $this->logs);
        try {
            $this->refused(
                fn() => InjectedServices::make(PersonalSources::class, [$connection])->consume(
                    new AuthenticatedAccount($this->s->owner->id, '999'),
                    static fn() => null,
                ),
            );
            $this->oneReceipt();
            foreach ($queries->statements as $sql) {
                self::assertStringNotContainsString('audit_event', $sql);
                self::assertStringNotContainsString('personal_selection', $sql);
            }
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    public function testIncompatibleInstallationRefusesBeforeBearerFailureAudit(): void
    {
        $client = new ClientLifecycleScenario($this->s, ['publication.read']);
        $this->s->connection->update(
            'core_installation',
            ['maintenance' => true],
            ['id' => 1],
            ['maintenance' => ParameterType::BOOLEAN],
        );
        $this->refused(fn() => $client->access->authenticate('Invented.invalid.token.sentinel'),
            'installation.incompatible_or_maintenance');
        self::assertCount(0, $this->receipts());
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->s = new PublicationScenario($this->logs);
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
