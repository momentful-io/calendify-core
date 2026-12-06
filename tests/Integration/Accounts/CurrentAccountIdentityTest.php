<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurrentAccountIdentityTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;

    /** @return iterable<string, array{string, string, ?string}> */
    public static function unusableStates(): iterable
    {
        yield 'blocked' => ['blocked', 'user', '2026-10-25 12:00:00'];
        yield 'no activation' => ['active', 'user', null];
        yield 'integration' => ['active', 'integration', '2026-10-25 12:00:00'];
    }

    public function testOnlyTheCurrentInteractiveIdentityIsReturnedWithoutCredentialOrProfileHydration(): void
    {
        $alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $current = InjectedServices::make(Accounts::class, [$connection, $this->accounts->clock])->current($alice);
            self::assertSame(['id', 'username', 'securityVersion', 'canCreatePublisher'],
                array_keys(get_object_vars($current)));
            self::assertFalse($current->canCreatePublisher);
            self::assertSame([(string) $alice->id, 'Alice', '2'],
                [(string) $current->id, $current->username, $current->securityVersion]);
            self::assertNotSame((string) $bob->id, (string) $current->id);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression('/\b(password_hash|email|profile|preferences)\b/i', $sql);
            }
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('unusableStates')]
    public function testBlockedInactiveOrMachineAssertionsCannotHydrateAnInteractiveIdentity(
        string $state,
        string $kind,
        ?string $activated,
    ): void {
        $actor = $this->accounts->active('StateReader', 'state-reader@example.invalid');
        $this->connection->executeStatement(
            'UPDATE account SET state=?,kind=?,activated_at=? WHERE public_uuid=?',
            [$state, $kind, $activated, $actor->id->bytes()],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                null === $activated ? ParameterType::NULL : ParameterType::STRING,
                ParameterType::BINARY,
            ],
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $this->denied(
                fn() => InjectedServices::make(Accounts::class, [$connection, $this->accounts->clock])->current($actor),
            );
            foreach ($recording->statements as $sql) {
                self::assertStringNotContainsString('SELECT username FROM account', $sql);
            }
        } finally {
            $connection->close();
        }
    }

    private function denied(callable $work): void
    {
        try {
            $work();
            self::fail('An unusable current principal must not produce identity fields.');
        } catch (DomainException $failure) {
            self::assertSame('authentication.no_longer_valid', $failure->getMessage());
        }
    }

    public function testPendingMissingStaleAndLogoutEverywhereAssertionsAreRefused(): void
    {
        $this->accounts->registration->request(
            new RegistrationInput('Pending', 'pending@example.invalid', TestAccounts::PASSWORD),
            $this->accounts->address,
        );
        $pending = Identity::fromBytes(
            (string) $this->connection->fetchOne("SELECT public_uuid FROM account WHERE username='Pending'"),
        );
        $operation = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
        $this->denied(fn() => $operation->current(new AuthenticatedAccount($pending, '1')));
        $this->denied(fn() => $operation->current(new AuthenticatedAccount(Identity::create(), '1')));
        $actor = $this->accounts->active('Current', 'current@example.invalid');
        $this->denied(fn() => $operation->current(new AuthenticatedAccount($actor->id, '1')));
        $operation->logoutEverywhere($actor);
        $this->denied(fn() => $operation->current($actor));
        $fresh = $this->accounts->login->password('Current', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame('3', $operation->current($fresh)->securityVersion);
    }

    public function testFullUnsignedSecurityRevisionsAreNeverConvertedToFloatingPoint(): void
    {
        $actor = $this->accounts->active('LargeRevision', 'large-revision@example.invalid');
        $this->connection->executeStatement(
            'UPDATE account SET security_version=? WHERE public_uuid=?',
            ['18446744073709551614', $actor->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $operation = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
        $this->denied(fn() => $operation->current(new AuthenticatedAccount($actor->id, '18446744073709551613')));
        self::assertSame(
            '18446744073709551614',
            $operation->current(new AuthenticatedAccount($actor->id, '18446744073709551614'))->securityVersion,
        );
    }

    public function testARevocationCommittedAfterTheEarlierSnapshotStillPreventsIdentityDelivery(): void
    {
        $actor = $this->accounts->active('IdentityRacer', 'identity-racer@example.invalid');
        $clock = $this->accounts->clock;
        $this->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($actor, $clock): string {
                $connection = SyntheticDatabase::connect();
                try {
                    InjectedServices::make(Accounts::class, [$connection, $clock])->logoutEverywhere($actor);

                    return 'revoked';
                } finally {
                    $connection->close();
                }
            },
            static function (InstallationQueryGate $gate) use ($actor, $clock): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    InjectedServices::make(Accounts::class, [$connection, $clock])->current($actor);

                    return 'delivered';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['revoked', 'authentication.no_longer_valid'], $results);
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
