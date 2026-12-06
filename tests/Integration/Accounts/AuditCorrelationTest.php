<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\ClientGrant;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuditCorrelationTest extends TestCase
{
    private PublicationScenario $s;
    private ReaderConnection $connection;
    private RecordingOperationLogger $logger;
    private QueryRecording $queries;

    public function testCommittedTransactionKeepsEveryFieldWithoutWritingAnAuditTable(): void
    {
        $resource = Identity::create();
        $credential = Identity::create();
        $actor = new AccountAuthority(
            $this->s->accounts->internal($this->s->owner),
            new ClientGrant($credential, null, null, []),
            $this->s->owner->id,
        );
        $now = $this->s->accounts->clock->now();
        $correlation = str_repeat('e', 32);
        FixturePolicies::configure($this->connection, ['retentionPolicy' => new RetentionPolicy(auditDays: 7)]);
        $audit = InjectedServices::service(
            $this->connection,
            OperationLog::class,
            'calendify.core.shared.log.operationlog',
        );
        $this->connection->withAuditCorrelation(
            $correlation,
            fn() => InjectedServices::make(Transactions::class, [$this->connection])->run(
                function () use ($audit, $actor, $resource, $now): void {
                    for ($index = 0; $index < 501; ++$index) {
                        $audit->record(
                            'example.batch',
                            'success',
                            $now,
                            $actor,
                            $resource,
                            'example.reason',
                            (string) ($index + 1),
                            '3',
                        );
                    }
                    InjectedServices::service(
                        $this->connection,
                        OperationLog::class,
                        'calendify.core.shared.log.operationlog',
                    )->record('example.nested', 'success', $now, $actor, $resource, resourceVersion: '502');
                    InjectedServices::make(OperationLog::class, [$this->connection, 0])->record(
                        'example.zero_retention',
                        'success',
                        $now,
                    );
                    self::assertSame([], $this->logger->events());
                },
            ),
        );
        $events = $this->logger->events();
        self::assertCount(502, $events);
        self::assertCount(502, array_unique(array_column($events, 'id')));
        self::assertNotContains('example.zero_retention', array_column($events, 'event'));
        $first = $events[0];
        $expected = [
            'event' => 'example.batch',
            'level' => 'info',
            'action' => 'example.batch',
            'result' => 'success',
            'occurredAt' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'actor' => (string) $this->s->owner->id,
            'resource' => (string) $resource,
            'credential' => (string) $credential,
            'correlation' => $correlation,
            'resourceVersion' => '1',
            'accessVersion' => '3',
            'reasonCode' => 'example.reason',
        ];
        $actual = array_diff_key($first, ['id' => true]);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
        self::assertSame('502', $events[501]['resourceVersion']);
        self::assertNull($this->connection->auditCorrelation());
        self::assertSame([],
            array_values(
                array_filter(
                    $this->queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'audit_event'),
                ),
            ));
    }

    private function record(string $action): void
    {
        InjectedServices::service($this->connection, OperationLog::class, 'calendify.core.shared.log.operationlog')
            ->record($action, 'success', $this->s->accounts->clock->now());
    }

    public function testLateDomainFailureRollsBackDataAndDiscardsDeferredEvents(): void
    {
        $before = $this->connection->fetchFirstColumn('SELECT version FROM account ORDER BY id');
        $audit = InjectedServices::service(
            $this->connection,
            OperationLog::class,
            'calendify.core.shared.log.operationlog',
        );
        $now = $this->s->accounts->clock->now();
        try {
            InjectedServices::make(Transactions::class, [$this->connection])->run(
                function () use ($audit, $now): never {
                    $this->connection->executeStatement('UPDATE account SET version=version+1');
                    for ($index = 0; $index < 501; ++$index) {
                        $audit->record('example.rolled_back', 'success', $now);
                    }
                    throw new DomainException('example.late_failure');
                },
            );
        } catch (DomainException $failure) {
            self::assertSame('example.late_failure', $failure->getMessage());
        }
        self::assertSame($before, $this->connection->fetchFirstColumn('SELECT version FROM account ORDER BY id'));
        self::assertSame([], $this->logger->events());
        $audit->record('example.after_rollback', 'success', $now);
        self::assertSame(['example.after_rollback'], array_column($this->logger->events(), 'event'));
    }

    public function testOneScopeSharesCorrelationAndUnscopedEventsKeepFreshIds(): void
    {
        $id = str_repeat('a', 32);
        $this->connection->withAuditCorrelation($id, function (): void {
            $this->record('example.first');
            $this->record('example.second');
        });
        self::assertSame([$id, $id], array_column($this->logger->events(), 'correlation'));
        self::assertNull($this->connection->auditCorrelation());
        $this->record('example.third');
        $this->record('example.fourth');
        $events = $this->logger->events();
        self::assertNull($events[2]['correlation']);
        self::assertNull($events[3]['correlation']);
        self::assertNotSame($events[2]['id'], $events[3]['id']);
        self::assertSame((string) Identity::fromString($events[2]['id']), $events[2]['id']);
    }

    public function testNestedScopesAndSeparateConnectionsRetainTheirOwnMetadata(): void
    {
        $other = DriverManager::getConnection($this->connection->getParams());
        self::assertInstanceOf(ReaderConnection::class, $other);
        try {
            $this->connection->setAuditCorrelation(str_repeat('a', 32));
            $other->setAuditCorrelation(str_repeat('b', 32));
            $this->record('example.outer');
            InjectedServices::service($other, OperationLog::class, 'calendify.core.shared.log.operationlog')->record(
                'example.other',
                'success',
                $this->s->accounts->clock->now(),
            );
            $this->connection->withAuditCorrelation(str_repeat('c', 32), fn() => $this->record('example.inner'));
            $this->record('example.restored');
            self::assertSame([str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32), str_repeat('a', 32)],
                array_column($this->logger->events(), 'correlation'));
        } finally {
            $other->close();
        }
    }

    public function testRolledBackAuthenticationWorkKeepsOneAnonymousEventInTheScope(): void
    {
        $before = $this->connection->fetchFirstColumn('SELECT version FROM account ORDER BY id');
        $id = str_repeat('d', 32);
        try {
            $this->connection->withAuditCorrelation(
                $id,
                fn() => InjectedServices::make(Transactions::class, [$this->connection])->run(function (): never {
                    $this->connection->executeStatement('UPDATE account SET version=version+1');
                    $this->record('example.discarded');
                    throw new AuthenticationDenied();
                }),
            );
        } catch (AuthenticationDenied) {
        }
        self::assertSame($before, $this->connection->fetchFirstColumn('SELECT version FROM account ORDER BY id'));
        $events = $this->logger->events();
        self::assertCount(1, $events);
        self::assertSame('authentication.rejected', $events[0]['event']);
        $context = array_intersect_key($events[0], array_flip(['actor', 'credential', 'resource', 'correlation']));
        ksort($context);
        self::assertSame(['actor' => null, 'correlation' => $id, 'credential' => null, 'resource' => null], $context);
        self::assertNull($this->connection->auditCorrelation());
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testCurrentAuthorizationDenialKeepsVerifiedAttributionAndCorrelationAfterRollback(): void
    {
        $id = str_repeat('e', 32);
        try {
            $this->connection->withAuditCorrelation(
                $id,
                fn() => InjectedServices::make(Transactions::class, [$this->connection])->run(function (): never {
                    $current = InjectedServices::make(CurrentAccount::class, [$this->connection])->lock(
                        $this->s->owner,
                    );
                    self::assertInstanceOf(AccountAuthority::class, $current['authority']);
                    throw new AuthorizationDenied($current['authority'], 'publisher.manage', $this->s->publisher);
                }),
            );
        } catch (AuthorizationDenied) {
        }
        $events = $this->logger->events();
        self::assertCount(1, $events);
        self::assertSame((string) $this->s->owner->id, $events[0]['actor']);
        self::assertSame((string) $this->s->publisher, $events[0]['resource']);
        self::assertSame($id, $events[0]['correlation']);
        self::assertSame('authorization.denied', $events[0]['event']);
        self::assertSame('publisher.manage', $events[0]['reasonCode']);
        self::assertNull($this->connection->auditCorrelation());
    }

    public function testPlainDbalLibraryConnectionRetainsEventLocalIdentity(): void
    {
        $parameters = $this->connection->getParams();
        unset($parameters['wrapperClass']);
        $plain = DriverManager::getConnection($parameters);
        try {
            self::assertNotInstanceOf(ReaderConnection::class, $plain);
            InjectedServices::service($plain, OperationLog::class, 'calendify.core.shared.log.operationlog')->record(
                'example.plain',
                'success',
                $this->s->accounts->clock->now(),
            );
            $events = $this->logger->events();
            self::assertCount(1, $events);
            self::assertSame((string) Identity::fromString($events[0]['id']), $events[0]['id']);
            self::assertNull($events[0]['correlation']);
        } finally {
            $plain->close();
        }
    }

    public function testInvalidScopeCannotRunDomainWorkOrEmitAnEvent(): void
    {
        $version = $this->connection->fetchFirstColumn('SELECT version FROM account ORDER BY id');
        try {
            $this->connection->withAuditCorrelation('invalid', function (): void {
                $this->connection->executeStatement('UPDATE account SET version=version+1');
                $this->record('example.invalid');
            });
            self::fail('Unsafe metadata must be refused.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('audit.invalid_correlation', $failure->getMessage());
        }
        self::assertSame([], $this->logger->events());
        self::assertSame($version, $this->connection->fetchFirstColumn('SELECT version FROM account ORDER BY id'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->logger = new RecordingOperationLogger();
        $parameters = $this->s->connection->getParams();
        $parameters['calendify_operation_logger'] = $this->logger;
        $this->queries = new QueryRecording();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->queries)]);
        $connection = DriverManager::getConnection($parameters, $configuration);
        self::assertInstanceOf(ReaderConnection::class, $connection);
        $this->connection = $connection;
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
