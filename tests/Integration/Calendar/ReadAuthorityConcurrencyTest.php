<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Authentication\AccessJwt;
use Calendify\Core\Module\Accounts\Authentication\ApiAccess;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Clients\ClientCredentials;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Actual overlapping transactions and Core revocations; no fixture-only authorization result. */
final class ReadAuthorityConcurrencyTest extends TestCase
{
    private PublicationScenario $scenario;

    /** @return array<string,array{bool}> */
    public static function overlappingRoots(): array
    {
        return ['different roots' => [false], 'same root' => [true]];
    }

    /** @return iterable<string,array{string}> */
    public static function edits(): iterable
    {
        yield 'title edit' => ['title'];
        yield 'time edit' => ['time'];
    }

    /** @return iterable<string, array{string}> */
    public static function securityChanges(): iterable
    {
        foreach (['family', 'account', 'credential', 'role'] as $change) {
            yield $change => [$change];
        }
    }

    public function testSameHumanFamilyAndSeparateFamiliesReadConcurrentlyWhileLogoutStaysExclusive(): void
    {
        $first = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
            $this->scenario->owner,
        )->actor;
        $other = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
            $this->scenario->owner,
        )->actor;
        $reader = $this->second();
        $holder = $this->scenario->connection;
        $holder->beginTransaction();
        InjectedServices::make(CurrentAccount::class, [$holder])->read($first);
        try {
            foreach ([$first, $other] as $actor) {
                $current = (fn() => InjectedServices::make(Accounts::class, [$reader, $this->scenario->accounts->clock])
                    ->current($actor))();
                self::assertSame((string) $first->id, (string) $current->id);
            }
            $this->busy($reader, fn() => InjectedServices::make(SessionWorkflow::class, [$reader])->logout($first));
            $holder->commit();
            InjectedServices::make(SessionWorkflow::class, [$reader])->logout($first);
            $this->invalid($reader, $first);
            self::assertSame(
                (string) $other->id,
                (string) InjectedServices::make(Accounts::class, [$reader, $this->scenario->accounts->clock])->current(
                    $other,
                )->id,
            );
        } finally {
            $reader->close();
        }
    }

    private function second(): ReaderConnection
    {
        $connection = SyntheticDatabase::connect();
        self::assertInstanceOf(ReaderConnection::class, $connection);

        return $connection;
    }

    private function busy(ReaderConnection $connection, callable $work): void
    {
        try {
            $work();
            self::fail('A security mutation cannot commit through a held current read guard.');
        } catch (OperationFailed|DriverException $failure) {
            if ($failure instanceof OperationFailed) {
                self::assertSame('operation.unavailable', $failure->publicCode());
                self::assertSame(FailureKind::Unavailable, $failure->kind());
                $native = $failure->getPrevious();
                self::assertInstanceOf(DriverException::class, $native);
                self::assertContains((int) $native->getCode(), [188, 1969, 3024]);
            } else {
                $native = $failure;
                self::assertContains((int) $native->getCode(), [1205, 3572]);
            }
            self::assertContains($native->getSQLState(), ['HY000', '70100', 'HYT00']);
            self::assertFalse($connection->isTransactionActive());
        }
    }

    private function invalid(Connection $connection, AuthenticatedAccount $actor): void
    {
        try {
            InjectedServices::make(Transactions::class, [$connection])->run(
                fn() => InjectedServices::make(CurrentAccount::class, [$connection])->read($actor),
            );
            self::fail('Committed revocation cannot leave a usable read assertion.');
        } catch (DomainException $failure) {
            self::assertSame('authentication.no_longer_valid', $failure->getMessage());
        }
    }

    public function testDifferentMachineCredentialsOfTheSameAccountReadConcurrentlyAndRevokeRemainsExclusive(): void
    {
        $machine = new ClientAuthorityScenario($this->scenario, ['publication.read']);
        $first = $machine->credential(['publication.read']);
        $other = $machine->credential(['publication.read']);
        $reader = $this->second();
        $holder = $this->scenario->connection;
        $holder->beginTransaction();
        InjectedServices::make(CurrentAccount::class, [$holder])->read($first);
        try {
            foreach ([$first, $other] as $actor) {
                $current = (fn() => InjectedServices::make(Transactions::class, [$reader])->run(
                    fn() => InjectedServices::make(CurrentAccount::class, [$reader])->read($actor),
                ))();
                self::assertSame(
                    (string) $actor->clientCredential,
                    (string) $current['authority']->client?->credential,
                );
            }
            $this->busy(
                $reader,
                fn() => InjectedServices::make(ClientCredentials::class, [$reader, 3600])->revoke(
                    $this->scenario->admin,
                    $first->clientCredential ?? throw new LogicException('test.missing_credential'),
                ),
            );
            $holder->commit();
            InjectedServices::make(ClientCredentials::class, [$reader, 3600])->revoke(
                $this->scenario->admin,
                $first->clientCredential ?? throw new LogicException('test.missing_credential'),
            );
            $this->invalid($reader, $first);
            $current = InjectedServices::make(Transactions::class, [$reader])->run(
                fn() => InjectedServices::make(CurrentAccount::class, [$reader])->read($other),
            );
            self::assertSame((string) $other->clientCredential, (string) $current['authority']->client?->credential);
        } finally {
            $reader->close();
        }
    }

    #[DataProvider('overlappingRoots')]
    public function testOverlappingCalendarOperationsForTheSameAccountConsumeWithoutReadTransactions(bool $sameRoot,
    ): void {
        $first = $this->scenario->calendar()->id;
        $other = $sameRoot ? $first : $this->scenario->calendar('calendar-two')->id;
        $event = $this->scenario->event()->id;
        foreach ($sameRoot ? [$first] : [$first, $other] as $calendar) {
            InjectedServices::make(
                Memberships::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($calendar, $event),
                $this->scenario->version($calendar),
            );
        }
        $reader = $this->second();
        $window = ViewerWindow::create(
            CivilDate::fromString('2026-11-01'),
            CivilDate::fromString('2026-11-08'),
            new DateTimeZone('UTC'),
        );
        try {
            $result = InjectedServices::make(
                CalendarOccurrences::class,
                [
                    $this->scenario->connection,
                    $this->scenario->accounts->clock,
                    new RuleRegistry([new FixedRuleProvider()]),
                ],
            )
                ->consume(
                    $this->scenario->owner,
                    $first,
                    $window->evaluation,
                    function (CalendarReadSnapshot $snapshot) use ($reader, $other, $event): string {
                        self::assertFalse($this->scenario->connection->isTransactionActive());
                        $second = InjectedServices::make(
                            CollectionOccurrences::class,
                            [
                                InjectedServices::make(
                                    CalendarOccurrences::class,
                                    [
                                        $reader,
                                        $this->scenario->accounts->clock,
                                        new RuleRegistry([new FixedRuleProvider()]),
                                    ],
                                ),
                                $this->scenario->types,
                                new SignedReadCursor(
                                    $this->scenario->accounts->clock,
                                    str_repeat('authority-page-synthetic-key-', 2),
                                ),
                            ],
                        );
                        $page = $second->read(
                            $this->scenario->owner,
                            $other,
                            new OccurrenceQuery('2026-11-01', '2026-11-08', 'UTC'),
                        );
                        self::assertCount(1, $page->items);
                        self::assertSame((string) $event, (string) $page->items[0]->publication->id);

                        return $snapshot->context->digest();
                    },
                    page: new CalendarPageRequest($window, null, 15),
                );
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $result);
        } finally {
            $reader->close();
        }
    }

    #[DataProvider('edits')]
    public function testHeldPureEditAllowsAnUnrelatedCalendarReadButStillGuardsCurrentSecurity(string $edit): void
    {
        $edited = $this->scenario->event('edited-content')->id;
        $unrelated = $this->scenario->event('unrelated-content')->id;
        $calendar = $this->scenario->calendar('unrelated-calendar')->id;
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($calendar, $unrelated),
            $this->scenario->version($calendar),
        );
        $series = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->scenario->internal($edited)],
            ),
        );
        $assignment = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT a.public_uuid FROM role_assignment a JOIN role r ON r.id=a.role_id
            WHERE a.account_id=? AND r.role_key=\'calendify.provider\'',
                [$this->scenario->accounts->internal($this->scenario->owner)],
            ),
        );
        $reader = $this->second();
        $security = $this->second();
        $entered = false;
        $gate = new InstallationQueryGate(
            function () use ($reader, $security, $calendar, $unrelated, $assignment, &$entered): void {
                $entered = true;
                $pageReader = InjectedServices::make(
                    CollectionOccurrences::class,
                    [
                        InjectedServices::make(
                            CalendarOccurrences::class,
                            [$reader, $this->scenario->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
                        ),
                        $this->scenario->types,
                        new SignedReadCursor(
                            $this->scenario->accounts->clock,
                            str_repeat('held-edit-synthetic-page-key-', 2),
                        ),
                    ],
                );
                $page = $pageReader->read(
                    $this->scenario->owner,
                    $calendar,
                    new OccurrenceQuery('2026-11-01', '2026-11-08', 'UTC'),
                );
                self::assertCount(1, $page->items);
                self::assertSame((string) $unrelated, (string) $page->items[0]->publication->id);
                $this->busy(
                    $security,
                    fn() => InjectedServices::make(Accounts::class, [$security, $this->scenario->accounts->clock])
                        ->logoutEverywhere($this->scenario->owner),
                );
                $this->busy(
                    $security,
                    fn() => InjectedServices::make(RoleAssignments::class, [$security, $this->scenario->accounts->clock],
                    )->revoke($this->scenario->admin, $assignment),
                );
            }, 'UPDATE publication SET version=version+1',
        );
        $writer = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $operation = InjectedServices::make(
                PublicationEdits::class,
                [$writer, $this->scenario->accounts->clock, $this->scenario->types],
            );
            $changed = match ($edit) {
                'title' => $operation->update(
                    $this->scenario->owner,
                    $edited,
                    '1',
                    EntryPatch::in('en')->withTitle('Current independently edited title'),
                ),
                'time' => $operation->update(
                    $this->scenario->owner,
                    $edited,
                    '1',
                    EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-03'), series: $series),
                ),
                default => throw new LogicException('test.unknown_edit'),
            };
            self::assertSame('2', $changed->version);
            self::assertTrue(
                $entered,
                'The current-security interleave must run before the domain transaction commits.',
            );
            self::assertFalse($writer->isTransactionActive());
            InjectedServices::make(Accounts::class, [$security, $this->scenario->accounts->clock])->logoutEverywhere(
                $this->scenario->owner,
            );
            $this->invalid($security, $this->scenario->owner);
        } finally {
            $writer->close();
            $reader->close();
            $security->close();
        }
    }

    public function testUncommittedAuthorityChangesDoNotBlockSnapshotsAndCommitRevokesNextRequest(): void
    {
        $actor = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
            $this->scenario->owner,
        )->actor;
        $jwt = $this->jwt();
        $wire = $jwt->issue($actor, $this->scenario->accounts->clock->now()->modify('+5 minutes'))->reveal();
        $reader = $this->second();
        $holder = $this->scenario->connection;
        $holder->beginTransaction();
        InjectedServices::make(CurrentAccount::class, [$holder])->lock($actor);
        $holder->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE public_uuid=?',
            [$actor->id->bytes()],
            [ParameterType::BINARY],
        );
        $operations = [
            fn() => InjectedServices::make(ApiAccess::class, [$reader, $jwt])->authenticate($wire),
            fn() => InjectedServices::make(Accounts::class, [$reader, $this->scenario->accounts->clock])->current(
                $actor,
            ),
        ];
        try {
            foreach ($operations as $authenticate) {
                self::assertSame((string) $actor->id, (string) $authenticate()->id);
                self::assertFalse($reader->isTransactionActive());
            }
            $holder->commit();
            foreach ($operations as $authenticate) {
                try {
                    $authenticate();
                    self::fail('The following request must reject the committed revocation.');
                } catch (AuthenticationFailed $failure) {
                    self::assertContains(
                        $failure->getMessage(),
                        ['authentication.invalid', 'authentication.no_longer_valid'],
                    );
                }
            }
        } finally {
            if ($holder->isTransactionActive()) {
                $holder->rollBack();
            }
            $reader->close();
        }
    }

    private function jwt(): AccessJwt
    {
        $pair = sodium_crypto_sign_keypair();

        return new AccessJwt(
            $this->scenario->accounts->clock, 'https://authority.example.invalid', 'api', 'synthetic',
            sodium_crypto_sign_secretkey($pair), ['synthetic' => sodium_crypto_sign_publickey($pair)],
        );
    }

    #[DataProvider('securityChanges')]
    public function testACommittedSecurityChangeAfterEarlierSnapshotPreventsPublicationHydration(string $change): void
    {
        $publication = $this->scenario->calendar()->id;
        $admin = $this->scenario->admin;
        $owner = $this->scenario->owner;
        $clock = $this->scenario->accounts->clock;
        $types = $this->scenario->types;
        $assignment = null;
        if ('credential' === $change) {
            $machine = new ClientAuthorityScenario($this->scenario, ['publication.read']);
            $actor = $machine->credential(['publication.read']);
        } else {
            $actor = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
                $owner,
            )->actor;
            if ('role' === $change) {
                $assignment = Identity::fromBytes(
                    (string) $this->scenario->connection->fetchOne(
                        'SELECT assignment.public_uuid FROM role_assignment assignment
                    JOIN account a ON a.id=assignment.account_id JOIN role r ON r.id=assignment.role_id
                    WHERE a.public_uuid=? AND r.role_key=\'calendify.provider\'',
                        [$owner->id->bytes()],
                        [ParameterType::BINARY],
                    ),
                );
            }
        }
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($change, $actor, $admin, $assignment, $clock): string {
                $connection = SyntheticDatabase::connect();
                try {
                    match ($change) {
                        'family' => InjectedServices::make(SessionWorkflow::class, [$connection])->logout($actor),
                        'account' => InjectedServices::make(Accounts::class, [$connection, $clock])->logoutEverywhere(
                            $actor,
                        ),
                        'credential' => InjectedServices::make(ClientCredentials::class, [$connection, 3600])->revoke(
                            $admin,
                            $actor->clientCredential ?? throw new LogicException('test.missing_credential'),
                        ),
                        'role' => InjectedServices::make(RoleAssignments::class, [$connection, $clock])->revoke(
                            $admin,
                            $assignment ?? throw new LogicException('test.missing_assignment'),
                        ),
                        default => throw new LogicException('test.unknown_security_change'),
                    };

                    return 'security_change_committed';
                } finally {
                    $connection->close();
                }
            },
            static function (InstallationQueryGate $gate) use ($actor, $publication, $clock, $types): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    InjectedServices::make(Publications::class, [$connection, $clock, $types])->get(
                        $actor,
                        $publication,
                    );

                    return 'incorrectly_hydrated';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['security_change_committed', 'authentication.no_longer_valid'], $results);
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if ($this->scenario->connection->isTransactionActive()) {
            $this->scenario->connection->rollBack();
        }
        $this->scenario->connection->close();
    }
}
