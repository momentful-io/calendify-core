<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Access;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

/** Real Core denials and independent audit commits in only the invented-data namespace. */
final class AuthorizationDenialTest extends TestCase
{
    private PublicationScenario $s;
    private RecordingOperationLogger $logs;

    /** @return iterable<string, array{string,string}> */
    public static function permissions(): iterable
    {
        yield 'extension' => ['example-lessons.edit-item', 'example-lessons.edit-item'];
        yield 'padded' => ['publisher.manage ', 'permission.invalid'];
        yield 'untrusted' => ["body\nprivate sentinel", 'permission.invalid'];
    }

    /** @return iterable<string, array{string}> */
    public static function failedAuditModes(): iterable
    {
        yield 'read' => ['read'];
        yield 'write' => ['write'];
    }

    public function testDeniedPublisherCreationPersistsOneSafeEventWithoutDomainEffects(): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $count = $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'");
        $this->refused(
            fn() => InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])
                ->createManaged($actor, 'Private attempted name sentinel'),
            'access.denied',
        );
        self::assertSame($count, $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        $rows = $this->denials();
        self::assertCount(1, $rows);
        self::assertSame('publisher.create', $rows[0]['reasonCode']);
        self::assertSame((string) $actor->id, $rows[0]['actor']);
        self::assertNull($rows[0]['resource']);
        self::assertNull($rows[0]['credential']);
        self::assertFalse($this->s->connection->isTransactionActive());
        self::assertDoesNotMatchRegularExpression(
            '/sentinel|example\.invalid|password|token/',
            json_encode($rows, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE),
        );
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

    /** @return list<array<string,mixed>> */
    private function denials(): array
    {
        return $this->logs->matching('authorization.denied');
    }

    public function testDeniedRenameKeepsVersionAndDoesNotHydrateOrAuditAttemptedBody(): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $before = $this->s->connection->fetchAssociative(
            "SELECT display_name,version FROM account WHERE kind='managed'",
        );
        $this->refused(
            fn() => InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])->update(
                $actor,
                $this->s->publisher,
                '1',
                AccountPatch::empty()->withDisplayName('Untrusted private name sentinel'),
            ),
            'resource.not_found',
        );
        self::assertSame(
            $before,
            $this->s->connection->fetchAssociative("SELECT display_name,version FROM account WHERE kind='managed'"),
        );
        self::assertSame('publisher.manage', $this->denials()[0]['reasonCode']);
        self::assertSame((string) $this->s->publisher, $this->denials()[0]['resource']);
    }

    public function testLateDenialRollsBackEarlierWritesAndInternalRetryProducesOneEvent(): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $before = $this->s->connection->fetchOne("SELECT display_name FROM account WHERE kind='managed'");
        $attempts = 0;
        $this->refused(function () use ($actor, &$attempts): void {
            InjectedServices::make(Transactions::class, [$this->s->connection])->run(
                function () use ($actor, &$attempts): void {
                    ++$attempts;
                    $account = InjectedServices::make(CurrentAccount::class, [$this->s->connection])->lock(
                        $actor,
                    )['authority'];
                    $this->s->connection->executeStatement(
                        "UPDATE account SET display_name='Transient rolled-back sentinel',version=version+1 WHERE kind='managed'",
                    );
                    if (1 === $attempts) {
                        $this->s->connection->executeStatement(
                            'INSERT INTO role_assignment SELECT * FROM role_assignment LIMIT 1',
                        );
                    }
                    InjectedServices::make(ActionAccess::class, [$this->s->connection])->require(
                        $account,
                        'publisher.create',
                    );
                },
            );
        }, 'access.denied');
        self::assertSame(2, $attempts);
        self::assertSame(
            $before,
            $this->s->connection->fetchOne("SELECT display_name FROM account WHERE kind='managed'"),
        );
        self::assertSame(
            '1',
            (string) $this->s->connection->fetchOne("SELECT version FROM account WHERE kind='managed'"),
        );
        self::assertCount(1, $this->denials());
    }

    public function testAnonymousMissingAndPrivatePublicationReadsKeepTheSameOpaqueResultAndSafeShape(): void
    {
        $private = $this->s->event(visibility: 'private')->id;
        $missing = Identity::create();
        self::assertNull($this->s->publications->get(null, $private));
        self::assertNull($this->s->publications->get(null, $missing));
        $rows = $this->denials();
        self::assertCount(2, $rows);
        self::assertSame([(string) $private, (string) $missing], array_column($rows, 'resource'));
        foreach ($rows as $row) {
            self::assertNull($row['actor']);
            self::assertSame('publication.read', $row['reasonCode']);
            self::assertSame('denied', $row['result']);
        }
    }

    public function testPublisherNullReadAuditsBeforeAnyPrivateNameHydration(): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log, operationLogger: $this->logs);
        try {
            self::assertNull(
                InjectedServices::make(Accounts::class, [$connection, $this->s->accounts->clock])->profile(
                    null,
                    $this->s->publisher,
                ),
            );
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => 1 === preg_match(
                            '/\ASELECT[^;]*\b(?:display_name|biography|website|profile|preferences)\b[^;]*\bFROM account\b/i',
                            $sql,
                        ),
                    ),
                ));
            self::assertSame('account.profile_read', $this->denials()[0]['reasonCode']);
        } finally {
            $connection->close();
        }
    }

    public function testClientActionAndTargetScopeFailuresRetainOnlyCredentialAttribution(): void
    {
        $client = new ClientAuthorityScenario($this->s, ['publisher.manage', 'publication.read']);
        $event = $this->s->event()->id;
        $key = $client->credential(['publication.read'], publication: $event);
        self::assertNull(
            InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])->profile(
                $key,
                $this->s->publisher,
            ),
        );
        $this->refused(
            fn() => InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])->update(
                $key,
                $this->s->publisher,
                '1',
                AccountPatch::empty()->withDisplayName('Sentinel'),
            ),
            'resource.not_found',
        );
        $rows = $this->denials();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame(
                null === $key->clientCredential ? null : (string) $key->clientCredential,
                $row['credential'],
            );
            self::assertSame((string) $key->id, $row['actor']);
        }
        self::assertSame(['account.profile_read', 'publisher.manage'], array_column($rows, 'reasonCode'));
    }

    public function testPrincipalRemovalAfterRollbackRetainsVerifiedUuidsWithoutDatabaseForeignKeys(): void
    {
        $client = new ClientAuthorityScenario($this->s, ['publisher.manage']);
        $key = $client->credential(['publication.read']);
        $actorKey = $this->s->accounts->internal($key);
        $entered = false;
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())->method('log')->willReturnCallback(
                function (mixed $level, string|Stringable $event, array $context) use ($actorKey, &$entered): void {
                    $entered = true;
                    $other = SyntheticDatabase::connect();
                    try {
                        $other->executeStatement(
                            'DELETE FROM api_client_scope WHERE credential_id IN (SELECT id FROM api_client_credential WHERE account_id=?)',
                            [$actorKey],
                        );
                        foreach (['api_client_credential', 'role_assignment', 'account_action'] as $table) {
                            $other->delete($table, ['account_id' => $actorKey]);
                        }
                        $other->delete('account', ['id' => $actorKey]);
                    } finally {
                        $other->close();
                    }
                    $this->logs->log($level, $event, $context);
                },
            );
        $connection = SyntheticDatabase::connect(operationLogger: $logger);
        try {
            $this->refused(
                fn() => InjectedServices::make(Accounts::class, [$connection, $this->s->accounts->clock])->update(
                    $key,
                    $this->s->publisher,
                    '1',
                    AccountPatch::empty()->withDisplayName('Sentinel'),
                ),
                'resource.not_found',
            );
            self::assertTrue($entered);
            $rows = $this->denials();
            self::assertCount(1, $rows);
            self::assertSame((string) $key->id, $rows[0]['actor']);
            self::assertSame(
                null === $key->clientCredential ? null : (string) $key->clientCredential,
                $rows[0]['credential'],
            );
            self::assertFalse($connection->isTransactionActive());
            self::assertSame(
                0,
                (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM account WHERE id=?', [$actorKey]),
            );
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('permissions')]
    public function testPermissionIdentifiersAreBoundedAndExtensionHyphensRemainSupported(
        string $action,
        string $expected,
    ): void {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $this->refused(
            fn() => InjectedServices::make(Transactions::class, [$this->s->connection])->run(
                function () use ($actor, $action): void {
                    $account = InjectedServices::make(CurrentAccount::class, [$this->s->connection])->lock(
                        $actor,
                    )['authority'];
                    InjectedServices::make(ActionAccess::class, [$this->s->connection])->require($account, $action);
                },
            ),
            'access.denied',
        );
        self::assertSame($expected, $this->denials()[0]['reasonCode']);
    }

    #[DataProvider('failedAuditModes')]
    public function testLogFailureSurfacesSafelyWithoutChangingOpaqueReadsOrDeniedWrites(string $mode): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log')->willThrowException(new RuntimeException('untrusted.backend_diagnostic_sentinel'));
        $connection = SyntheticDatabase::connect(operationLogger: $logger);
        $errors = tempnam(sys_get_temp_dir(), 'calendify-denial-');
        self::assertIsString($errors);
        $previous = ini_set('error_log', $errors);
        try {
            $publishingAccounts = InjectedServices::make(Accounts::class, [$connection, $this->s->accounts->clock]);
            if ('read' === $mode) {
                self::assertNull($publishingAccounts->profile(null, $this->s->publisher));
            } else {
                $this->refused(
                    fn() => $publishingAccounts->update(
                        $actor,
                        $this->s->publisher,
                        '1',
                        AccountPatch::empty()->withDisplayName('Sentinel'),
                    ),
                    'resource.not_found',
                );
            }
            self::assertSame([], $this->denials());
            self::assertSame(
                '1',
                (string) $this->s->connection->fetchOne("SELECT version FROM account WHERE kind='managed'"),
            );
            self::assertFalse($connection->isTransactionActive());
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

    public function testExplicitCalendarDenialAuditsButNormalPrivateLeafFilteringDoesNot(): void
    {
        $private = $this->s->calendar('hidden', 'private')->id;
        $this->refused(fn() => $this
            ->reader()->read(null, $private, new OccurrenceQuery('2026-11-01', '2026-11-08')), 'resource.not_found');
        self::assertCount(1, $this->denials());
        $public = $this->s->calendar()->id;
        $event = $this->s->event(visibility: 'private')->id;
        InjectedServices::make(Memberships::class, [$this->s->connection, $this->s->accounts->clock, $this->s->types])
            ->attach($this->s->owner, Identity::create(), new MembershipDraft($public, $event), '1');
        self::assertSame([],
            $this
                ->reader()->read(null, $public, new OccurrenceQuery('2026-11-01', '2026-11-08'))->items);
        self::assertCount(1, $this->denials());
    }

    private function reader(): CollectionOccurrences
    {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [$this->s->connection, $this->s->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
                ),
                $this->s->types,
                new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-denial-key-', 3)),
            ],
        );
    }

    public function testDeniedWriteLogsAfterRollbackWithoutSqlAudit(): void
    {
        $actor = $this->s->accounts->active('Reader', 'reader@example.invalid');
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries, operationLogger: $this->logs);
        try {
            $this->refused(
                fn() => InjectedServices::make(Accounts::class, [$connection, $this->s->accounts->clock])->update(
                    $actor,
                    $this->s->publisher,
                    '1',
                    AccountPatch::empty()->withDisplayName('Sentinel'),
                ),
                'resource.not_found',
            );
            self::assertCount(1, $this->denials());
            foreach ($queries->statements as $sql) {
                self::assertStringNotContainsString('audit_event', $sql);
            }
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    public function testUnrelatedDomainFailureRollsBackWithoutInventingAnAuthorizationEvent(): void
    {
        $this->refused(
            fn() => InjectedServices::make(Transactions::class, [$this->s->connection])->run(function (): void {
                $this->s->connection->executeStatement(
                    "UPDATE account SET display_name='Transient sentinel' WHERE kind='managed'",
                );
                throw new DomainException('write.precondition_failed');
            }),
            'write.precondition_failed',
        );
        self::assertCount(0, $this->denials());
        self::assertSame(
            'Invented membership publisher',
            $this->s->connection->fetchOne("SELECT display_name FROM account WHERE kind='managed'"),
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
        $this->s = new PublicationScenario($this->logs);
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
