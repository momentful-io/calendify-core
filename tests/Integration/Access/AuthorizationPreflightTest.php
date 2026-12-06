<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Access;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\ClientGrant;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Clients\ClientCredentials;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Personal\Source\PersonalSourceCapture;
use Calendify\Core\Module\Personal\Source\PersonalSources;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Real Core early guards and explicit form operations; only invented identities/data. */
final class AuthorizationPreflightTest extends TestCase
{
    private PublicationScenario $s;
    private RecordingOperationLogger $logs;

    /** @return iterable<string,array{bool}> */
    public static function machineKinds(): iterable
    {
        yield 'real client' => [true];
        yield 'unverified assertion' => [false];
    }

    /** @return iterable<string,array{string}> */
    public static function editorialOperations(): iterable
    {
        foreach (['publishers', 'publisher', 'publications', 'item', 'publisherCreation', 'creation'] as $name) {
            yield $name => [$name];
        }
    }

    /** @return iterable<string,array{bool}> */
    public static function markOperations(): iterable
    {
        yield 'read' => [false];
        yield 'write' => [true];
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function setupRefusals(): iterable
    {
        yield 'unknown claim' => ['claim-missing', 'setup.verified_user_required', 'setup.claim'];
        yield 'bootstrap closed' => ['claim-closed', 'setup.bootstrap_closed', 'setup.claim'];
        yield 'unknown admin' => ['admin-missing', 'setup.current_administrator_required', 'setup.admin'];
        yield 'nonadmin' => ['admin-role', 'setup.current_administrator_required', 'setup.admin'];
        yield 'unclaimed bootstrap' => ['before-claim', 'setup.bootstrap_not_claimed', 'setup.admin'];
    }

    public function testAtomicImportGrantReuseRetainsExactScopesCredentialLimitsAndRevocationFences(): void
    {
        $s = $this->s;
        $first = $s->event('grant-first')->id;
        $second = $s->event('grant-second')->id;
        $editor = $s->accounts->active('ExactImportEditor', 'exact-import@example.invalid');
        $role = $s->accounts->role(['event.manage']);
        $roleId = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock])->assign(
            $s->admin,
            $editor->id,
            $roleId,
            $s->accounts->roleVersion($roleId),
            RoleScope::publication($first),
        );
        $editor = $s->accounts->login->password('ExactImportEditor', TestAccounts::PASSWORD, $s->accounts->address);
        $publisher = (string) $s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $one = $s->internal($first);
        $two = $s->internal($second);
        InjectedServices::make(Transactions::class, [$s->connection])->run(
            function () use ($s, $editor, $publisher, $one, $two): void {
                $access = InjectedServices::make(ActionAccess::class, [$s->connection]);
                $current = InjectedServices::make(CurrentAccount::class, [$s->connection]);
                $owner = $current->lock($s->owner)['authority'];
                $exact = $current->lock($editor)['authority'];
                try {
                    $access->withLockedGrants(function () use ($access, $owner, $exact, $publisher, $one, $two): void {
                        self::assertTrue($access->allows($exact, 'event.manage', $publisher, $one));
                        self::assertFalse($access->allows($exact, 'event.manage', $publisher, $two));
                        self::assertTrue($access->allows($owner, 'event.manage', $publisher, $one));
                        self::assertTrue($access->allows($owner, 'event.manage', $publisher, $two));
                        $restricted = new AccountAuthority(
                            $owner->id,
                            new ClientGrant(Identity::create(), null, $one, ['event.manage']), $owner->uuid,
                        );
                        self::assertTrue($access->allows($restricted, 'event.manage', $publisher, $one));
                        self::assertFalse($access->allows($restricted, 'event.manage', $publisher, $two));
                        self::assertFalse($access->allows($restricted, 'event.publish', $publisher, $one));
                        $other = SyntheticDatabase::connect();
                        $other->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
                        $other->beginTransaction();
                        try {
                            $other->executeStatement('DELETE FROM role_assignment WHERE account_id=?', [$owner->id]);
                            self::fail('A grant supporting a reused positive proof must remain fenced through commit.');
                        } catch (DriverException $failure) {
                            self::assertContains((int) $failure->getCode(), [1205, 3572]);
                        } finally {
                            $other->rollBack();
                            $other->close();
                        }
                        throw new RuntimeException('synthetic.abort_import_grant_scope');
                    });
                } catch (RuntimeException $failure) {
                    self::assertSame('synthetic.abort_import_grant_scope', $failure->getMessage());
                }
                $metadata = InjectedServices::service(
                    $s->connection,
                    OperationScope::class,
                    'calendify.core.operation_scope',
                )->current();
                self::assertNotNull($metadata);
                self::assertNull($metadata->lockedGrantProofs);
                // Fixture revocation after the scope must affect the next ordinary action in this transaction.
                $s->connection->executeStatement('DELETE FROM role_assignment WHERE account_id=?', [$owner->id]);
                self::assertFalse($access->allows($owner, 'event.manage', $publisher, $one));
            },
        );
    }

    #[DataProvider('machineKinds')]
    public function testPersonalMachineGuardAuditsAnUnattributedAttemptWithoutAnyOwnerOrResourceLookup(bool $real): void
    {
        $actor = $this->machine($real);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log, operationLogger: $this->logs);
        $entered = false;
        try {
            $operation = function () use ($actor, $connection, &$entered): void {
                InjectedServices::make(PersonalSources::class, [$connection])->consume(
                    $actor,
                    static function () use (&$entered): void {
                        $entered = true;
                    },
                );
            };
            $this->refused($operation, 'selection.interactive_owner_required');
            self::assertFalse($entered);
            $this->noPrivateLookup($log);
            $row = $this->oneDenial('personal.interactive');
            self::assertNull($row['actor']);
            self::assertNull($row['credential']);
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    private function machine(bool $real): AuthenticatedAccount
    {
        return $real ? (new ClientAuthorityScenario($this->s, ['publication.read']))->credential(['publication.read'])
            : new AuthenticatedAccount($this->s->owner->id, $this->s->owner->securityVersion, Identity::create());
    }

    private function refused(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Operation unexpectedly completed.');
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    private function noPrivateLookup(QueryRecording $log): void
    {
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
                array_values(array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $needle)),
                ));
        }
    }

    /** @return array<string,mixed> */
    private function oneDenial(string $reason): array
    {
        $rows = $this->denials();
        self::assertCount(1, $rows);
        self::assertSame($reason, $rows[0]['reasonCode']);

        return $rows[0];
    }

    /** @return list<array<string,mixed>> */
    private function denials(): array
    {
        return $this->logs->matching('authorization.denied');
    }

    #[DataProvider('editorialOperations')]
    public function testEveryInteractiveWorkspaceEntryRejectsBeforeAccountOrResourceDiscovery(string $operation): void
    {
        $actor = $this->machine(false);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log, operationLogger: $this->logs);
        try {
            $workspace = InjectedServices::make(EditorialWorkspace::class, [$connection, $this->s->types]);
            $this->refused(fn() => match ($operation) {
                'publishers' => $workspace->publishers($actor),
                'publisher' => $workspace->publisher($actor, $this->s->publisher),
                'publications' => $workspace->publications($actor, $this->s->publisher),
                'item' => $workspace->item($actor, Identity::create()),
                'publisherCreation' => $workspace->publisherCreation($actor),
                'creation' => $workspace->creation($actor, $this->s->publisher, 'calendify.event'),
                default => throw new LogicException('synthetic.invalid_operation'),
            }, 'access.denied');
            $this->noPrivateLookup($log);
            $row = $this->oneDenial('editorial.interactive');
            self::assertNull($row['actor']);
            self::assertNull($row['credential']);
        } finally {
            $connection->close();
        }
    }

    public function testMissingAndScopeFilteredEditorialPublishersHaveTheSameOpaqueAuditedResult(): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$this->s->connection, $this->s->types]);
        foreach ([$this->s->publisher, Identity::create()] as $id) {
            $this->refused(fn() => $workspace->publisher($actor, $id), 'resource.not_found');
        }
        $rows = $this->denials();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('publisher.edit', $row['reasonCode']);
            self::assertSame((string) $actor->id, $row['actor']);
        }
    }

    public function testMissingEditablePublicationAuditsTheRequestedIdentity(): void
    {
        $missing = Identity::create();
        $this->refused(
            fn() => InjectedServices::make(EditorialWorkspace::class, [$this->s->connection, $this->s->types])->item(
                $this->s->owner,
                $missing,
            ),
            'resource.not_found',
        );
        self::assertSame((string) $missing, $this->oneDenial('publication.edit')['resource']);
    }

    public function testCreationFormPermissionIsAnExplicitCoreRequirementRatherThanACapabilityHint(): void
    {
        $this->s->event();
        $actor = $this->s->editor('Manager', ['event.manage']);
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$this->s->connection, $this->s->types]);
        self::assertSame([], $workspace->publisher($actor, $this->s->publisher)->creatable);
        self::assertCount(0, $this->denials());
        $this->refused(fn() => $workspace->creation($actor, $this->s->publisher, 'calendify.event'), 'access.denied');
        self::assertSame((string) $this->s->publisher, $this->oneDenial('event.create')['resource']);
    }

    public function testPublisherCreationFormDenialPersistsAndAllowedFormsDoNotCreateResources(): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$this->s->connection, $this->s->types]);
        $this->refused(fn() => $workspace->publisherCreation($actor), 'access.denied');
        $this->oneDenial('publisher.create');
        $workspace->publisherCreation($this->s->owner);
        self::assertSame(
            (string) $this->s->publisher,
            (string) $workspace->creation($this->s->owner, $this->s->publisher, 'calendify.event')->id,
        );
        self::assertSame(1, (int) $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertCount(1, $this->denials());
    }

    public function testDelegationFailureRetainsItsCodeAndCreatesNoCredentialOrScope(): void
    {
        $client = new ClientAuthorityScenario($this->s, ['publication.read']);
        $this->refused(
            fn() => InjectedServices::make(ClientCredentials::class, [$this->s->connection, 172800])->issue(
                $this->s->admin,
                $client->account,
                RoleScope::publisher($this->s->publisher),
                ['publisher.manage'],
                new DateTimeImmutable('+1 day'),
            ),
            'credential.action_not_granted',
        );
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM api_client_scope'));
        $row = $this->oneDenial('credential.delegate');
        self::assertSame((string) $client->account, $row['resource']);
        self::assertSame((string) $this->s->admin->id, $row['actor']);
    }

    #[DataProvider('markOperations')]
    public function testMachineMarkOperationsAuditCurrentAttributionWithoutPersonalStateAccess(bool $write): void
    {
        $actor = $this->machine(true);
        $event = $this->s->event()->id;
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log, operationLogger: $this->logs);
        try {
            $marks = (new CoreServices($connection, $this->s->accounts->clock))->personalMarks();
            $this->refused(
                $write
                    ? fn() => $marks->set($actor, $event, 'like', true)
                    : fn() => $marks->has(
                        $actor,
                        $event,
                        'like',
                    ),
                'selection.interactive_owner_required',
            );
            foreach (['personal_selection', 'collection_subscription', 'collection_run'] as $table) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $table)),
                    ));
            }
            $row = $this->oneDenial('selection.interactive');
            self::assertSame(
                null === $actor->clientCredential ? null : (string) $actor->clientCredential,
                $row['credential'],
            );
            self::assertSame((string) $actor->id, $row['actor']);
        } finally {
            $connection->close();
        }
    }

    public function testInternalCaptureGuardAuditsVerifiedMachineBeforeReadingPrivateSources(): void
    {
        $actor = $this->machine(true);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log, operationLogger: $this->logs);
        try {
            $this->refused(
                fn() => InjectedServices::make(Transactions::class, [$connection])->run(
                    fn() => InjectedServices::make(PersonalSourceCapture::class, [$connection])->capture($actor),
                ),
                'selection.interactive_owner_required',
            );
            foreach (['personal_selection', 'collection_subscription', 'collection_run'] as $table) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $table)),
                    ));
            }
            self::assertSame(
                null === $actor->clientCredential ? null : (string) $actor->clientCredential,
                $this->oneDenial('personal.interactive')['credential'],
            );
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('setupRefusals')]
    public function testLocalSetupDenialsDoNotClaimThatTheSuppliedAccountIsTheOperator(
        string $mode,
        string $code,
        string $reason,
    ): void {
        $target = str_contains($mode, 'missing') ? Identity::create() : $this->s->owner->id;
        if ('before-claim' === $mode) {
            $this->s->connection->update(
                'core_installation',
                ['bootstrap_complete' => false],
                ['id' => 1],
                ['bootstrap_complete' => ParameterType::BOOLEAN],
            );
        }
        $before = $this->s->connection->fetchOne('SELECT COUNT(*) FROM role_assignment');
        $installer = InjectedServices::make(Installer::class, [$this->s->connection, $this->s->accounts->clock]);
        $this->refused(
            str_starts_with($mode, 'claim') ? fn() => $installer->claimFirstAdministrator($target)
                : fn(
                ) => $installer->existingAdministrator($target),
            $code,
        );
        self::assertSame($before, $this->s->connection->fetchOne('SELECT COUNT(*) FROM role_assignment'));
        $row = $this->oneDenial($reason);
        self::assertNull($row['actor']);
        self::assertNull($row['credential']);
        self::assertSame((string) $target, $row['resource']);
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
