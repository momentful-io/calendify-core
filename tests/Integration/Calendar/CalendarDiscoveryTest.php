<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\ClientGrant;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Calendar\Source\CalendarDiscovery;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Discovery and policy correctness, independent of the complete occurrence reader. */
final class CalendarDiscoveryTest extends TestCase
{
    private PublicationScenario $scenario;
    private Identity $root;

    /** @return iterable<string, array{string, int}> */
    public static function readers(): iterable
    {
        yield 'anonymous' => ['anonymous', 1];
        yield 'active registered' => ['registered', 2];
        yield 'management does not grant private read' => ['manage only', 2];
        yield 'owner still cannot read held content' => ['owner', 3];
    }

    /** @return iterable<string, array{string, string}> */
    public static function badGraphs(): iterable
    {
        yield 'cycle' => ['cycle', 'reader.collection_cycle'];
        yield 'ninth placement' => ['depth', 'composition.depth_exceeded'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function hiddenRoots(): iterable
    {
        yield 'private' => ['visibility', 'private'];
        yield 'held' => ['moderation_state', 'held'];
    }

    #[DataProvider('readers')]
    public function testBatchPolicyMatchesTheExistingPolicyBeforeAnyTimeOrTextRead(string $kind, int $expected): void
    {
        $s = $this->scenario;
        foreach (['public', 'registered', 'private', 'held'] as $visibility) {
            $event = $s->event($visibility, 'held' === $visibility ? 'public' : $visibility);
            if ('held' === $visibility) {
                $s->connection->update('publication', ['moderation_state' => 'held'], ['id' => $s->internal($event->id)],
                );
            }
            $this->place($this->root, $event->id);
        }
        $actor = match ($kind) {
            'anonymous' => null,
            'owner' => $s->owner,
            'manage only' => $s->editor('Blind', ['event.manage']),
            default => $s->accounts->active('Reader', 'reader@example.invalid'),
        };
        $found = $this->discover($actor);
        self::assertCount($expected, $found);
        InjectedServices::make(Transactions::class, [$s->connection])->run(function () use ($actor, $found, $s): void {
            $access = InjectedServices::make(PublicationAccess::class, [$s->connection]);
            $account = $access->actor($actor);
            foreach ($found as $row) {
                self::assertTrue($access->readable($row, $account));
                self::assertArrayNotHasKey('attributes', $row);
                self::assertArrayNotHasKey('settings', $row);
                self::assertArrayNotHasKey('title', $row);
            }
        });
    }

    /** Intentionally authored structural/fault fixtures; type-writer validation is tested separately. */
    private function place(Identity $parent, Identity $child, int $position = 0): Identity
    {
        $id = Identity::create();
        $s = $this->scenario;
        $s->connection->insert('collection_item', [
            'public_uuid' => $id->bytes(),
            'collection_id' => $s->internal($parent),
            'child_id' => $s->internal($child),
            'position' => $position,
        ], ['public_uuid' => ParameterType::BINARY]);

        return $id;
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @phpstan-impure
     */
    private function discover(?AuthenticatedAccount $actor = null, ?Connection $connection = null): array
    {
        $connection ??= $this->scenario->connection;
        self::assertInstanceOf(ReaderConnection::class, $connection);

        return (fn(): array => InjectedServices::make(Transactions::class, [$connection])->run(
            function () use ($actor, $connection): array {
                $rows = [];
                foreach (
                    (InjectedServices::make(CalendarDiscovery::class, [$connection]))->batches(
                        $actor,
                        $this->root,
                    ) as $batch
                ) {
                    array_push($rows, ...$batch);
                }

                return $rows;
            },
        ))();
    }

    public function testMembershipKeysetsCrossFiveHundredRowsWithPositionTiesWithoutHydration(): void
    {
        $s = $this->scenario;
        $first = $s->event();
        $template = $s->connection->fetchAssociative('SELECT * FROM publication WHERE id=?', [$s->internal($first->id)],
        );
        self::assertIsArray($template);
        unset($template['id'], $template['read_guard']);
        $identities = [];
        foreach (range(0, 504) as $index) {
            $id = Identity::create();
            $s->connection->insert(
                'publication',
                array_replace($template, ['public_uuid' => $id->bytes(), 'slug' => 'invented-batch-' . $index]),
                ['public_uuid' => ParameterType::BINARY],
            );
            $key = (string) $s->connection->lastInsertId();
            $s->connection->insert(
                'content',
                ['id' => $key, 'attributes' => '{"schema":"urn:calendify:payload:content-event:1","data":{}}'],
            );
            $this->place($this->root, $id, 0 === $index ? 2147483647 : (504 === $index ? -2147483648 : 0));
            $identities[] = $id->bytes();
        }
        $canonical = $s->calendar('shared-canonical-parent');
        $s->connection->executeStatement('UPDATE content SET canonical_schedule_id=?', [$s->internal($canonical->id)]);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $found = $this->discover($s->owner, connection: $connection);
            $expected = [$identities[504], ...\array_slice($identities, 1, 503), $identities[0]];
            self::assertSame($expected, array_column($found, 'public_uuid'));
            self::assertCount(
                2,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM collection_item item'),
                ),
            );
            self::assertSame([],
                array_values(
                    array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, 'WHERE p.id IN ('),
                    ),
                ),
                'Item-local discovery loads no canonical ancestor inventory.');
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT CASE WHEN')
                        && str_contains(
                            $sql,
                            'FROM role_assignment a JOIN role r',
                        ),
                ),
            );
            foreach (
                [
                    'publication_text',
                    'FROM time_rule',
                    'FROM cache_occurrence',
                    'attributes',
                    'settings',
                ] as $forbidden
            ) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $forbidden)),
                    ));
            }
            self::assertCount(505, array_unique(array_column($found, 'placement_path')));
        } finally {
            $connection->close();
        }
    }

    public function testCanonicalContextDoesNotVetoAnIndependentlyReadableItem(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $schedule = $s->calendar('canonical', 'private');
        $parent = $s->event('context');
        $s->connection->update(
            'content',
            ['canonical_schedule_id' => $s->internal($schedule->id)],
            ['id' => $s->internal($event->id)],
        );
        $s->connection->update(
            'collection',
            ['context_content_id' => $s->internal($parent->id)],
            ['id' => $s->internal($schedule->id)],
        );
        $this->place($this->root, $event->id);
        self::assertCount(1, $this->discover());
        self::assertCount(1, $this->discover($s->owner));
        $s->connection->update('publication', ['moderation_state' => 'held'], ['id' => $s->internal($parent->id)]);
        self::assertCount(1, $this->discover($s->owner));
        $s->connection->update('publication', ['moderation_state' => 'clear'], ['id' => $s->internal($parent->id)]);
        $s->connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $s->connection->update(
                'content',
                ['canonical_schedule_id' => '99999999'],
                ['id' => $s->internal($event->id)],
            );
        } finally {
            $s->connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        }
        self::assertCount(1, $this->discover($s->owner));
        $s->connection->update(
            'content',
            ['canonical_schedule_id' => $s->internal($schedule->id)],
            ['id' => $s->internal($event->id)],
        );
        $s->connection->update(
            'collection',
            ['context_content_id' => $s->internal($event->id)],
            ['id' => $s->internal($schedule->id)],
        );
        self::assertCount(1, $this->discover($s->owner));
    }

    public function testPublicationScopedClientChecksOnlyItsCurrentTarget(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $parent = $s->calendar('context');
        $s->connection->update(
            'content',
            ['canonical_schedule_id' => $s->internal($parent->id)],
            ['id' => $s->internal($event->id)],
        );
        InjectedServices::make(Transactions::class, [$s->connection])->run(function () use ($s, $event, $parent): void {
            $access = InjectedServices::make(PublicationAccess::class, [$s->connection]);
            $row = $access->metadata($event->id);
            self::assertIsArray($row);
            $account = new AccountAuthority(
                $s->accounts->internal($s->owner),
                new ClientGrant(Identity::create(), null, $s->internal($event->id), ['publication.read']),
            );
            $scope = InjectedServices::make(PublicationReadScope::class, [$s->connection, $account]);
            self::assertTrue($access->readable($row, $account));
            self::assertTrue($access->readable($row, $account, $scope));
            $other = new AccountAuthority(
                $account->id,
                new ClientGrant(Identity::create(), null, $s->internal($parent->id), ['publication.read']),
            );
            $otherScope = InjectedServices::make(PublicationReadScope::class, [$s->connection, $other]);
            self::assertFalse($access->readable($row, $other));
            self::assertFalse($access->readable($row, $other, $otherScope));
        });
    }

    public function testPreparedScopeCannotBeUsedForADifferentAuthority(): void
    {
        $s = $this->scenario;
        $s->connection->beginTransaction();
        try {
            $scope = InjectedServices::make(PublicationReadScope::class, [$s->connection, null]);
            $this->expectExceptionMessage('reader.scope_account_mismatch');
            $scope->requireAccount(new AccountAuthority($s->accounts->internal($s->owner)));
        } finally {
            $s->connection->rollBack();
        }
    }

    public function testActualStoredMachineBindingIntersectsCurrentRoleAndTargetScope(): void
    {
        $s = $this->scenario;
        $this->place($this->root, $s->event('public')->id);
        $this->place($this->root, $s->event('private', 'private')->id);
        $clients = new ClientAuthorityScenario($s, ['publication.read_private']);
        $public = $clients->credential(['publication.read']);
        $private = $clients->credential(['publication.read_private']);
        self::assertCount(1, $this->discover($public));
        self::assertCount(2, $this->discover($private));
        $rootOnly = $clients->credential(['publication.read'], publication: $this->root);
        self::assertSame([], $this->discover($rootOnly));
        $s->connection->executeStatement(
            'UPDATE api_client_credential SET revoked_at=UTC_TIMESTAMP(6) WHERE public_uuid=?',
            [$private->clientCredential?->bytes()],
            [ParameterType::BINARY],
        );
        $this->refused(fn() => $this->discover($private), 'authentication.no_longer_valid');
    }

    private function refused(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected an explicit incomplete/unavailable discovery.');
        } catch (DomainException|LogicException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testNestedPlacementsKeepAllReasonsAndDoNotLoseLaterSiblings(): void
    {
        $s = $this->scenario;
        $branch = $s->calendar('branch');
        $one = $s->event('one');
        $two = $s->event('two');
        $outer = $this->place($this->root, $branch->id);
        $inner = $this->place($branch->id, $one->id);
        $direct = $this->place($this->root, $one->id, 1);
        $last = $this->place($this->root, $two->id, 2);
        $rows = $this->discover();
        self::assertSame([$one->id->bytes(), $one->id->bytes(), $two->id->bytes()], array_column($rows, 'public_uuid'));
        self::assertSame([(string) $outer . '/' . $inner, (string) $direct, (string) $last],
            array_column($rows, 'placement_path'));
    }

    #[DataProvider('badGraphs')]
    public function testInvalidTraversalIsUnavailableInsteadOfSuccessfulEmpty(string $kind, string $code): void
    {
        $s = $this->scenario;
        $previous = $this->root;
        for ($index = 0; $index < ('cycle' === $kind ? 1 : 9); ++$index) {
            $next = $s->calendar('branch-' . $index)->id;
            $this->place($previous, $next);
            $previous = $next;
        }
        if ('cycle' === $kind) {
            $this->place($previous, $this->root);
        }
        $this->refused(fn() => $this->discover(), $code);
    }

    public function testEightPlacementsRemainReadableWithTheExactStablePath(): void
    {
        $parent = $this->root;
        $path = [];
        foreach (range(1, 7) as $index) {
            $child = $this->scenario->calendar('depth-' . $index)->id;
            $path[] = (string) $this->place($parent, $child);
            $parent = $child;
        }
        $event = $this->scenario->event()->id;
        $path[] = (string) $this->place($parent, $event);
        $rows = $this->discover();
        self::assertSame([$event->bytes()], array_column($rows, 'public_uuid'));
        self::assertSame([implode('/', $path)], array_column($rows, 'placement_path'));
    }

    public function testInaccessibleOffsetIsPrunedButAuthorizedOffsetRequiresAnAnchor(): void
    {
        $s = $this->scenario;
        $event = $s->event(visibility: 'private');
        $placement = $this->place($this->root, $event->id);
        $s->connection->executeStatement(
            'UPDATE collection_item SET offset_days=1 WHERE public_uuid=?',
            [$placement->bytes()],
            [ParameterType::BINARY],
        );
        self::assertSame([], $this->discover());
        $this->refused(fn() => $this->discover($s->owner), 'time.anchor_required');
    }

    public function testPrivateGrantFactsAreReloadedAndActionMatchingIsExact(): void
    {
        $s = $this->scenario;
        $event = $s->event(visibility: 'private');
        $this->place($this->root, $event->id);
        self::assertCount(1, $this->discover($s->owner));
        $rules = FixturePolicies::roles($s->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $original = [];
        foreach ($rules->keys() as $key) {
            $original[$key] = $rules->permissions($key);
            $rules->define(
                $key,
                array_map(
                    static fn(string $action): string => 'publication.read_private' === $action
                        ? 'PUBLICATION.READ_PRIVATE' : $action,
                    $original[$key],
                ),
            );
        }
        try {
            self::assertSame([], $this->discover($s->owner));
        } finally {
            foreach ($original as $key => $permissions) {
                $rules->define($key, $permissions);
            }
        }
        self::assertCount(1, $this->discover($s->owner));
    }

    public function testPublicationScopedPrivateGrantDoesNotWidenToSiblingsOrAncestors(): void
    {
        $s = $this->scenario;
        $one = $s->event('one', 'private');
        $two = $s->event('two', 'private');
        $this->place($this->root, $one->id);
        $this->place($this->root, $two->id);
        $actor = $s->accounts->active('Scoped', 'scoped@example.invalid');
        $role = $s->accounts->role(['publication.read_private']);
        $uuid = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $assign = InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock]);
        $assign->assign(
            $s->admin,
            $actor->id,
            $uuid,
            TestAccounts::roleVersionFor($s->connection, $uuid),
            RoleScope::publication($one->id),
        );
        $actor = $s->accounts->login->password('Scoped', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertSame([$one->id->bytes()], array_column($this->discover($actor), 'public_uuid'));
        $parent = $s->calendar('private-context', 'private');
        $s->connection->update(
            'content',
            ['canonical_schedule_id' => $s->internal($parent->id)],
            ['id' => $s->internal($one->id)],
        );
        self::assertSame([$one->id->bytes()], array_column($this->discover($actor), 'public_uuid'));
        $assign->assign(
            $s->admin,
            $actor->id,
            $uuid,
            TestAccounts::roleVersionFor($s->connection, $uuid),
            RoleScope::publication($parent->id),
        );
        $actor = $s->accounts->login->password('Scoped', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertSame([$one->id->bytes()], array_column($this->discover($actor), 'public_uuid'));
    }

    public function testDiscoveryUsesAutocommitWithoutRequiringACallerTransaction(): void
    {
        $operation = InjectedServices::make(CalendarDiscovery::class, [$this->scenario->connection]);
        self::assertSame([], iterator_to_array($operation->batches(null, $this->root)));
        self::assertFalse($this->scenario->connection->isTransactionActive());
    }

    #[DataProvider('hiddenRoots')]
    public function testPrivateAndHeldRootCannotExposeMemberships(string $field, string $value): void
    {
        $s = $this->scenario;
        $s->connection->update('publication', [$field => $value], ['id' => $s->internal($this->root)]);
        $this->place($this->root, $s->event()->id);
        $this->refused(fn() => $this->discover(), 'resource.not_found');
    }

    public function testLockedRootRefusesTheWholeReadAndTheConnectionRemainsUsable(): void
    {
        $other = SyntheticDatabase::connect();
        $other->beginTransaction();
        try {
            $other->executeStatement(
                'UPDATE publication SET version=version+1 WHERE id=?',
                [$this->scenario->internal($this->root)],
            );
            $this->nativeLockRefusal(fn() => $this->discover());
        } finally {
            $other->rollBack();
            $other->close();
        }
        self::assertSame([], $this->discover());
    }

    /** Native timeout or conflicting lock must abort before returning any discovery. */
    private function nativeLockRefusal(Closure $operation): void
    {
        try {
            $operation();
            self::fail('A conflicting write must prevent discovery.');
        } catch (OperationFailed|DriverException $failure) {
            if ($failure instanceof OperationFailed) {
                self::assertSame('operation.unavailable', $failure->publicCode());
                self::assertSame(FailureKind::Unavailable, $failure->kind());
                $native = $failure->getPrevious();
                self::assertInstanceOf(DriverException::class, $native);
                self::assertContains((int) $native->getCode(), [188, 1969, 3024]);
            } else {
                $native = $failure;
                // Engines report NOWAIT or ordinary lock-wait refusal separately.
                self::assertContains((int) $native->getCode(), [1205, 3572]);
            }
            self::assertContains($native->getSQLState(), ['HY000', '70100', 'HYT00']);
            self::assertFalse($this->scenario->connection->isTransactionActive());
        }
    }

    public function testLockedMembershipRefusesRatherThanReadingAnOlderPlacement(): void
    {
        $placement = $this->place($this->root, $this->scenario->event()->id);
        $other = SyntheticDatabase::connect();
        $other->beginTransaction();
        try {
            $other->executeStatement(
                'UPDATE collection_item SET position=1 WHERE public_uuid=?',
                [$placement->bytes()],
                [ParameterType::BINARY],
            );
            $this->nativeLockRefusal(fn() => $this->discover());
        } finally {
            $other->rollBack();
            $other->close();
        }
        self::assertCount(1, $this->discover());
    }

    public function testDiscoveredMembershipRetainsItsLockUntilTheConsumerCompletes(): void
    {
        $placement = $this->place($this->root, $this->scenario->event()->id);
        $connection = $this->scenario->connection;
        self::assertInstanceOf(ReaderConnection::class, $connection);
        $other = SyntheticDatabase::connect();
        try {
            (fn() => InjectedServices::make(Transactions::class, [$connection])->run(
                function () use ($connection, $other, $placement): void {
                    self::assertCount(
                        1,
                        iterator_to_array(
                            InjectedServices::make(CalendarDiscovery::class, [$connection])->batches(null, $this->root),
                        ),
                    );
                    $other->beginTransaction();
                    try {
                        $other->fetchOne(
                            'SELECT id FROM collection_item WHERE public_uuid=? FOR UPDATE NOWAIT',
                            [$placement->bytes()],
                            [ParameterType::BINARY],
                        );
                        self::fail('A second writer must not replace a discovered placement.');
                    } catch (DriverException $failure) {
                        self::assertContains($failure->getSQLState(), ['HY000', '40001']);
                    } finally {
                        $other->rollBack();
                    }
                },
            ))();
        } finally {
            $other->close();
        }
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->root = $this->scenario->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
