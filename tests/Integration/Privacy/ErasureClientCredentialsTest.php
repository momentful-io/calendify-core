<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\ClientLifecycleScenario;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

/** Issued synthetic credentials and explicit operator restore actions, never private/real backups. */
final class ErasureClientCredentialsTest extends TestCase
{
    private PublicationScenario $base;
    private ClientLifecycleScenario $client;
    private CoreFactory $core;
    private ErasureLog $log;
    private string $directory;

    /** @return iterable<string,array{bool}> */
    public static function unknownReferences(): iterable
    {
        yield 'credential dependent' => [false];
        yield 'scope dependent' => [true];
    }

    public function testExactErasureRetiresScopedKeysAndTokensButPreservesIndependentServiceIdentityAndAccess(): void
    {
        $s = $this->base;
        $event = $s->event();
        $s->calendar();
        $publisherKey = $this->client->issue();
        $publicationKey = $this->client->issue(scope: RoleScope::publication($event->id));
        $revoked = $this->client->issue();
        $this->client->credentials->revoke($s->admin, $revoked->secret->selector);
        $expired = $this->client->issue();
        // Invented historical expired row, retaining the actual schema's created<expires invariant.
        $s->connection->executeStatement(
            'UPDATE api_client_credential SET created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 2 HOUR),expires_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 HOUR) WHERE public_uuid=?',
            [$expired->secret->selector->bytes()],
            [ParameterType::BINARY],
        );
        $other = $s->accounts->active('IndependentOwner', 'independent-client-owner@example.invalid');
        $this->core
            ->roleAssignments()->assign(
                $s->admin,
                $other->id,
                $s->role('calendify.provider'),
                $s->accounts->roleVersion($s->role('calendify.provider')),
                RoleScope::global(),
            );
        $other = $s->accounts->login->password('IndependentOwner', TestAccounts::PASSWORD, $s->accounts->address);
        $foreign = $this->core->resources()->accounts->createManaged($other, 'Independent client space');
        $foreignKey = $this->client->issue(scope: RoleScope::publisher($foreign->id));
        // A historical creator pointer is not ownership or consent to erase this other space.
        $s->connection->update(
            'account',
            ['created_by' => $s->accounts->internal($s->owner)],
            ['public_uuid' => $foreign->id->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $tokens = [];
        foreach ([$publisherKey, $publicationKey, $foreignKey] as $key) {
            $token = $this->client->access->exchange($key->secret->reveal(), $s->accounts->address);
            self::assertSame(
                (string) $this->client->account,
                (string) $this->client->access->authenticate($token->reveal())->id,
            );
            $tokens[] = $token;
        }
        $metadata = $this->serviceMetadata();
        $receipt = $this->erasure()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        self::assertSame($metadata, $this->serviceMetadata());
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_scope'));
        self::assertSame(
            $foreignKey->secret->selector->bytes(),
            $s->connection->fetchOne('SELECT public_uuid FROM api_client_credential'),
        );
        self::assertSame(1, (int) $s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        foreach ([$publisherKey, $publicationKey, $revoked, $expired] as $key) {
            $this->refused(fn() => $this->client->access->exchange($key->secret->reveal(), $s->accounts->address),
                'authentication.invalid');
        }
        foreach (\array_slice($tokens, 0, 2) as $token) {
            $this->refused(fn() => $this->client->access->authenticate($token->reveal()), 'authentication.invalid');
        }
        self::assertEquals(
            $foreignKey->secret->selector,
            $this->client->access->authenticate($tokens[2]->reveal())->clientCredential,
        );
        self::assertSame(
            '1',
            (string) $s->connection->fetchOne(
                "SELECT COUNT(*) FROM account WHERE kind='managed' AND public_uuid=? AND created_by IS NULL",
                [$foreign->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    /** @return array<string,mixed>|false */
    private function serviceMetadata(): array|false
    {
        return $this->base->connection->fetchAssociative(
            'SELECT public_uuid,kind,state,version,security_version FROM account WHERE public_uuid=?',
            [$this->client->account->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function erasure(): AccountErasure
    {
        $s = $this->base;

        return (new SecurityFactory(
            $s->connection,
            $s->accounts->clock,
            $s->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->accountErasure($s->accounts->hasher, $this->log);
    }

    private function refused(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected a current controlled refusal.');
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testConfirmationDoesNotReadScopedCredentialSecrets(): void
    {
        $this->client->issue();
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $api = (new SecurityFactory(
                $connection,
                $this->base->accounts->clock,
                $this->base->accounts->securityDirectory,
                str_repeat('synthetic-only-key', 3),
            ))
                ->accountErasure($this->base->accounts->hasher, $this->log);
            $receipt = $api->confirm($this->base->owner, TestAccounts::PASSWORD, $this->base->accounts->address);
            $credentialReads = 0;
            foreach ($recording->statements as $sql) {
                if (preg_match('/^\s*SELECT\s+([\s\S]*?)\s+FROM\s+api_client_credential\b/i', $sql, $projection)) {
                    ++$credentialReads;
                    self::assertDoesNotMatchRegularExpression(
                        '/\b(?:token_hash|public_uuid|account_id)\b/i',
                        $projection[1],
                    );
                }
            }
            self::assertGreaterThan(0, $credentialReads);
            self::assertFalse($receipt->cleanupPending);
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('unknownReferences')]
    public function testUnknownCascadingCredentialGraphRefusesBeforeIntentAndPreservesEveryRow(bool $scope): void
    {
        $s = $this->base;
        $this->client->issue();
        if ($scope) {
            $s->connection->executeStatement('CREATE TABLE synthetic_client_dependent LIKE api_client_scope');
            $s->connection->executeStatement(
                'ALTER TABLE synthetic_client_dependent ADD CONSTRAINT invented_scope_dependency FOREIGN KEY(credential_id,action_key) REFERENCES api_client_scope(credential_id,action_key) ON DELETE CASCADE',
            );
            $s->connection->executeStatement('INSERT INTO synthetic_client_dependent SELECT * FROM api_client_scope');
        } else {
            $s->connection->executeStatement(
                'CREATE TABLE synthetic_client_dependent (credential_id BIGINT UNSIGNED PRIMARY KEY,FOREIGN KEY(credential_id) REFERENCES api_client_credential(id) ON DELETE CASCADE) ENGINE=InnoDB',
            );
            $s->connection->executeStatement(
                'INSERT INTO synthetic_client_dependent SELECT id FROM api_client_credential',
            );
        }
        try {
            $this->refused(fn() => $this
                ->erasure()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
                'erasure.resource_reconciliation_required');
            self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM synthetic_client_dependent'));
            self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
            self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_scope'));
            self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));
            self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        } finally {
            $s->connection->executeStatement('DROP TABLE synthetic_client_dependent');
        }
    }

    public function testSharedPublisherErasurePreservesItsCredentialAndIntegrationAccount(): void
    {
        $s = $this->base;
        $key = $this->client->issue();
        $token = $this->client->access->exchange($key->secret->reveal(), $s->accounts->address);
        $other = $s->accounts->active('OtherOwner', 'other-client-owner@example.invalid');
        $target = new OwnershipTarget('publisher', $s->publisher);
        $ownership = $this->core->ownership();
        $state = $ownership->state($s->owner, $target);
        $offer = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $other->id,
            role: new OwnershipRole(
                $s->role('calendify.publisher_owner'),
                $s->accounts->roleVersion($s->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($other, $offer->id, $offer->version);
        $metadata = $this->serviceMetadata();
        $receipt = $this->erasure()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        self::assertSame($metadata, $this->serviceMetadata());
        self::assertEquals(
            $key->secret->selector,
            $this->client->access->authenticate($token->reveal())->clientCredential,
        );
        self::assertSame(1, (int) $s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
    }

    public function testCredentialDeleteFailureRollsBackSqlAndExplicitRetryRetiresTheSameKeys(): void
    {
        $s = $this->base;
        $key = $this->client->issue();
        $token = $this->client->access->exchange($key->secret->reveal(), $s->accounts->address);
        $s->connection->executeStatement(
            "CREATE TRIGGER synthetic_credential_failure BEFORE DELETE ON api_client_credential FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented credential delete failure'",
        );
        try {
            $this->erasure()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
            self::fail('Injected deletion failure must roll back SQL.');
        } catch (DatabaseException) {
            self::assertSame(1, (int) $s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
            self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
            self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_scope'));
            self::assertSame(
                'active',
                $s->connection->fetchOne(
                    'SELECT state FROM account WHERE public_uuid=?',
                    [$s->owner->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertSame([], $this->log->accounts($s->accounts->clock->now()));
        } finally {
            $s->connection->executeStatement('DROP TRIGGER synthetic_credential_failure');
        }
        self::assertSame($s->admin->id, $this->core->resources()->accounts->current($s->admin)->id);
        $result = $this->erasure()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
        $this->refused(fn() => $this->client->access->authenticate($token->reveal()), 'authentication.invalid');
    }

    public function testExplicitLoggedAccountErasureRetiresOlderRestoredCredentialsAndTokens(): void
    {
        $s = $this->base;
        $key = $this->client->issue();
        $token = $this->client->access->exchange($key->secret->reveal(), $s->accounts->address);
        $publisher = (string) $s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $owner = $s->accounts->internal($s->owner);
        $snapshot = [
            'account' => $s->connection->fetchAllAssociative(
                'SELECT * FROM account WHERE id IN (?,?) ORDER BY id',
                [$owner, $publisher],
            ),
            'role_assignment' => $s->connection->fetchAllAssociative(
                'SELECT * FROM role_assignment WHERE account_id=?',
                [$owner],
            ),
            'ownership_scope' => $s->connection->fetchAllAssociative(
                'SELECT * FROM ownership_scope WHERE publisher_id IN (?,?)',
                [$owner, $publisher],
            ),
            'ownership_member' => $s->connection->fetchAllAssociative(
                'SELECT * FROM ownership_member WHERE account_id=?',
                [$owner],
            ),
            'ownership_grant' => $s->connection->fetchAllAssociative(
                'SELECT * FROM ownership_grant WHERE account_id=?',
                [$owner],
            ),
            'api_client_credential' => $s->connection->fetchAllAssociative(
                'SELECT * FROM api_client_credential WHERE publisher_id=?',
                [$publisher],
            ),
            'api_client_scope' => $s->connection->fetchAllAssociative(
                'SELECT c.* FROM api_client_scope c JOIN api_client_credential k ON k.id=c.credential_id WHERE k.publisher_id=?',
                [$publisher],
            ),
        ];
        $receipt = $this->erasure()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        foreach ($snapshot as $table => $rows) {
            foreach ($rows as $row) {
                $binary = array_intersect_key(
                    [
                        'public_uuid' => ParameterType::BINARY,
                        'token_hash' => ParameterType::BINARY,
                        'username_key' => ParameterType::BINARY,
                        'email_key' => ParameterType::BINARY,
                    ],
                    $row,
                );
                $s->connection->insert($table, $row, $binary);
            }
        }
        self::assertArrayHasKey((string) $s->owner->id, $this->log->accounts($s->accounts->clock->now()));
        $result = $this->erasure()->eraseRestored($s->admin, $s->owner->id);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM api_client_scope'));
        self::assertSame(0, (int) $s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        $this->refused(fn() => $this->client->access->authenticate($token->reveal()), 'authentication.invalid');
        $this->refused(fn() => $this
            ->erasure()->eraseRestored($s->admin, $s->owner->id), 'erasure.restored_account_required');
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->base = new PublicationScenario();
        $this->client = new ClientLifecycleScenario($this->base);
        $this->core = new CoreFactory($this->base->connection, $this->base->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-client-erasure-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}
