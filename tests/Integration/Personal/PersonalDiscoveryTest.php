<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Personal\Read\PersonalDiscovery;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Personal\PersonalSourceScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Current source/root/path/ignore policy; no provider-original validation or temporal/page acceptance. */
final class PersonalDiscoveryTest extends TestCase
{
    private ReadPolicy $readPolicy;
    private PersonalSourceScenario $s;

    /** @return iterable<string, array{string, string}> */
    public static function hiddenRoots(): iterable
    {
        yield 'private' => ['visibility', 'private'];
        yield 'held' => ['moderation_state', 'held'];
    }

    public function testOverlappingFollowsAndDirectLikeProduceOneRequiredPublicContent(): void
    {
        $s = $this->s;
        $other = $s->base->calendar('other')->id;
        $this->place($s->root, $s->event);
        $this->place($other, $s->event);
        foreach ([$s->root, $other] as $root) {
            $s->mark($s->alice, 'follow', SelectionTarget::publication($root));
        }
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $plan = $this->plan();
        self::assertCount(1, $plan->publicContents);
        self::assertCount(1, $plan->wholePublic);
        self::assertCount(1, $plan->selections);
        self::assertCount(2, $plan->graphs);
        self::assertSame($s->event->bytes(), array_values($plan->publicContents)[0]['public_uuid']);
    }

    private function place(Identity $parent, Identity $child, ?int $days = null, ?int $seconds = null): Identity
    {
        $id = Identity::create();
        $s = $this->s->base;
        $s->connection->insert('collection_item', [
            'public_uuid' => $id->bytes(),
            'collection_id' => $s->internal($parent),
            'child_id' => $s->internal($child),
            'position' => 0,
            'offset_days' => $days,
            'offset_seconds' => $seconds,
        ], ['public_uuid' => ParameterType::BINARY]);

        return $id;
    }

    private function plan(?AuthenticatedAccount $actor = null, ?Connection $connection = null): PersonalReadPlan
    {
        return InjectedServices::make(
            PersonalDiscovery::class,
            [$connection ?? $this->s->base->connection, 'policies' => $this->readPolicy],
        )->consume($actor ?? $this->s->alice, static fn(PersonalReadPlan $plan): PersonalReadPlan => $plan);
    }

    public function testIgnoringAFollowReasonPreservesAnIndependentContentLike(): void
    {
        $s = $this->s;
        $this->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $plan = $this->plan();
        self::assertSame([], $plan->graphs);
        self::assertCount(1, $plan->publicContents);
        self::assertCount(1, $plan->selections);
    }

    public function testWholeContentIgnoreSuppressesAllInclusionReasonsAndPersonalTargets(): void
    {
        $s = $this->s;
        $path = $this->place($s->root, $s->event);
        $run = $s->run($s->alice);
        $personal = SelectionTarget::personal(
            $s->event,
            $s->series,
            'unit',
            $run,
            PlacementPath::fromString((string) $path),
        );
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $s->mark($s->alice, 'agenda', $personal);
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->event));
        $plan = $this->plan();
        self::assertSame([], $plan->publicContents);
        self::assertSame([], $plan->selections);
        self::assertTrue($plan->ignores->target($personal));
        self::assertCount(1, $plan->runs);
    }

    public function testExactIgnoreKeepsTheWholeUnitAndOtherOriginalsForLaterTemporalFiltering(): void
    {
        $s = $this->s;
        $one = SelectionTarget::occurrence($s->event, $s->series, 'unit');
        $two = SelectionTarget::occurrence($s->event, $s->series, 'other-original');
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $s->mark($s->alice, 'agenda', $one);
        $s->mark($s->alice, 'agenda', $two);
        $s->mark($s->alice, 'ignore', $one);
        $plan = $this->plan();
        self::assertCount(1, $plan->publicContents);
        self::assertCount(1, $plan->wholePublic);
        self::assertCount(2, $plan->selections);
        self::assertTrue($plan->ignores->target($one));
        self::assertFalse($plan->ignores->target($two));
    }

    public function testCollectionBookmarksDoNotInventFollowsOrStarts(): void
    {
        $s = $this->s;
        $this->place($s->root, $s->event);
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->root));
        $plan = $this->plan();
        self::assertSame([], $plan->publicContents);
        self::assertSame([], $plan->runs);
        self::assertSame([], $plan->graphs);
        self::assertSame([], $plan->selections);
    }

    public function testAnExactPublicMarkDoesNotBecomeAWholePublicationReason(): void
    {
        $s = $this->s;
        $target = SelectionTarget::occurrence($s->event, $s->series, 'unit');
        $s->mark($s->alice, 'agenda', $target);
        $plan = $this->plan();
        self::assertCount(1, $plan->publicContents);
        self::assertSame([], $plan->wholePublic);
        self::assertTrue($target->sameAs($plan->selections[0]->target));
    }

    public function testDirectMetadataAuthorizationCrossesFiveHundredBeforeAnyPaging(): void
    {
        $s = $this->s;
        $row = $s->base->connection->fetchAssociative(
            'SELECT * FROM publication WHERE id=?',
            [$s->base->internal($s->event)],
        );
        self::assertIsArray($row);
        unset($row['id'], $row['read_guard']);
        $last = null;
        foreach (range(1, 501) as $index) {
            $last = Identity::create();
            $s->base->connection->insert(
                'publication',
                array_replace($row, ['public_uuid' => $last->bytes(), 'slug' => 'bulk-' . $index]),
                ['public_uuid' => ParameterType::BINARY],
            );
            $key = (string) $s->base->connection->lastInsertId();
            $s->base->connection->insert(
                'content',
                ['id' => $key, 'attributes' => '{"schema":"urn:calendify:payload:content-event:1","data":{}}'],
            );
            $s->mark($s->alice, 'like', SelectionTarget::publication($last));
        }
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $plan = $this->plan(connection: $connection);
            self::assertCount(501, $plan->publicContents);
            self::assertCount(501, $plan->selections);
            self::assertCount(
                2,
                array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, 'WHERE p.id IN (')),
            );
        } finally {
            $connection->close();
        }
        self::assertInstanceOf(Identity::class, $last);
        $s->base->connection->update('publication', ['moderation_state' => 'held'], ['id' => $s->base->internal($last)],
        );
        self::assertCount(500, $this->plan()->publicContents);
    }

    public function testPlanContextIsStableAndDoesNotIncludeUnauthorizedTargetVersions(): void
    {
        $s = $this->s;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('strict_restart'));
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $first = $this->plan()->context->digest();
        self::assertSame($first, $this->plan()->context->digest());
        $s->base->connection->update('publication', ['visibility' => 'private'], ['id' => $s->base->internal($s->event)],
        );
        $hidden = $this->plan()->context->digest();
        self::assertNotSame($first, $hidden);
        $s->base->connection->executeStatement(
            'UPDATE publication SET version=version+1 WHERE id=?',
            [$s->base->internal($s->event)],
        );
        self::assertSame($hidden, $this->plan()->context->digest());
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->root));
        self::assertNotSame($hidden, $this->plan()->context->digest());
    }

    #[DataProvider('hiddenRoots')]
    public function testCurrentRootDenialPrunesFollowAndRunWithoutUnavailableMetadata(
        string $field,
        string $value,
    ): void {
        $s = $this->s;
        $this->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->run($s->alice);
        $s->base->connection->update('publication', [$field => $value], ['id' => $s->base->internal($s->root)]);
        $plan = $this->plan();
        self::assertSame([], $plan->publicContents);
        self::assertSame([], $plan->runs);
        self::assertSame([], $plan->graphs);
        $this->expectExceptionMessage('reader.unauthorized_hydration');
        $plan->context->metadata($s->root);
    }

    public function testDirectAndFollowedContentUseCurrentItemGrantsWithoutAncestorVeto(): void
    {
        $s = $this->s;
        $canonical = $s->base->calendar('canonical', 'private')->id;
        $s->base->connection->update(
            'content',
            ['canonical_schedule_id' => $s->base->internal($canonical)],
            ['id' => $s->base->internal($s->event)],
        );
        $this->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'agenda', SelectionTarget::occurrence($s->event, $s->series, 'unit'));
        self::assertCount(1, $this->plan()->publicContents);
        $actor = $this->grantPrivate($canonical);
        self::assertCount(1, $this->plan($actor)->publicContents);
        $s->base->connection->update(
            'publication',
            ['moderation_state' => 'held'],
            ['id' => $s->base->internal($canonical)],
        );
        self::assertCount(1, $this->plan($actor)->publicContents);
        $s->base->connection->update('publication', ['visibility' => 'private'], ['id' => $s->base->internal($s->event)],
        );
        self::assertSame([],
            $this->plan($actor)->publicContents,
            'A parent grant does not grant private access to the child.');
        $actor = $this->grantPrivate($s->event);
        self::assertCount(1, $this->plan($actor)->publicContents);
        $s->base->connection->update(
            'publication',
            ['moderation_state' => 'held'],
            ['id' => $s->base->internal($s->event)],
        );
        self::assertSame([], $this->plan($actor)->publicContents);
        self::assertSame([], $this->plan($actor)->selections);
    }

    private function grantPrivate(Identity $publication): AuthenticatedAccount
    {
        $s = $this->s->base;
        $role = $s->accounts->role(['publication.read_private']);
        $id = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock])->assign(
            $s->admin,
            $this->s->alice->id,
            $id,
            TestAccounts::roleVersionFor($s->connection, $id),
            RoleScope::publication($publication),
        );

        return $s->accounts->login->password('Alice', TestAccounts::PASSWORD, $s->accounts->address);
    }

    public function testHundredStartsShareOneCurrentGraphAndKeepEveryRunIdentityAndAnchor(): void
    {
        $s = $this->s;
        $path = $this->place($s->root, $s->event, 3, 600);
        $runs = [];
        foreach (range(1, 100) as $index) {
            $runs[] = (string) $s->run(
                $s->alice,
                anchor: 0 === $index % 2 ? '2026-03-28' : '2026-10-24',
                zone: 0 === $index % 2 ? 'Europe/Berlin' : 'Pacific/Apia',
            );
        }
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $plan = $this->plan(connection: $connection);
            self::assertSame($runs, array_map(static fn($run): string => (string) $run->id, $plan->runs));
            self::assertCount(1, $plan->graphs);
            $leaf = array_values($plan->graphs)[0][(string) $path];
            self::assertSame([3, 600, true],
                [$leaf['composed_days'], $leaf['composed_seconds'], $leaf['requires_anchor']]);
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM collection_item item'),
                ),
            );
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
            self::assertCount(
                1,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT id,public_uuid,kind,state,activated_at,security_version FROM account',
                    ),
                ),
            );
            foreach (
                [
                    'FROM cache_occurrence',
                    'cache_evaluation_coverage',
                    'publication_text',
                    'parameters',
                    'attributes',
                    'settings',
                ] as $forbidden
            ) {
                self::assertSame([],
                    array_values(
                        array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, $forbidden)),
                    ));
            }
        } finally {
            $connection->close();
        }
    }

    public function testPersonalMarksRequireActiveParticipationAndTheCurrentExactContentPath(): void
    {
        $s = $this->s;
        $path = $this->place($s->root, $s->event);
        $other = $s->base->event('other-event')->id;
        $wrong = $this->place($s->root, $other);
        $run = $s->run($s->alice);
        $valid = SelectionTarget::personal(
            $s->event,
            $s->series,
            'unit',
            $run,
            PlacementPath::fromString((string) $path),
        );
        foreach (
            [
                $valid,
                SelectionTarget::personal(
                    $s->event,
                    $s->series,
                    'unit',
                    $run,
                    PlacementPath::fromString((string) $wrong),
                ),
                SelectionTarget::personal(
                    $s->event,
                    $s->series,
                    'unit',
                    $run,
                    PlacementPath::fromString((string) Identity::create()),
                ),
            ] as $target
        ) {
            $s->mark($s->alice, 'agenda', $target);
        }
        self::assertSame([$valid->tuple()],
            array_map(static fn($selection): array => $selection->target->tuple(), $this->plan()->selections));
        $s->base->connection->update(
            'collection_subscription',
            ['state' => 'ended'],
            ['run_id' => $s->runKey($run), 'account_id' => $s->base->accounts->internal($s->alice)],
        );
        self::assertSame([], $this->plan()->selections);
        self::assertSame(
            3,
            (int) $s->base->connection->fetchOne("SELECT COUNT(*) FROM personal_selection WHERE kind='agenda'"),
        );
    }

    public function testPersonalMarkCannotBypassAPrivateIntermediateCollection(): void
    {
        $s = $this->s;
        $branch = $s->base->calendar('private-branch', 'private')->id;
        $outer = $this->place($s->root, $branch);
        $inner = $this->place($branch, $s->event);
        $run = $s->run($s->alice);
        $target = SelectionTarget::personal(
            $s->event,
            $s->series,
            'unit',
            $run,
            PlacementPath::fromString((string) $outer . '/' . $inner),
        );
        $s->mark($s->alice, 'agenda', $target);
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $plan = $this->plan();
        self::assertCount(1, $plan->selections);
        self::assertNull($plan->selections[0]->target->run);
        self::assertCount(1, $plan->publicContents);
        self::assertSame([], array_values($plan->graphs)[0]);
    }

    public function testIgnoringProgrammeSuppressesItsRunsAndMarksButKeepsIndependentPublicLike(): void
    {
        $s = $this->s;
        $path = $this->place($s->root, $s->event);
        $run = $s->run($s->alice);
        $s->mark(
            $s->alice,
            'agenda',
            SelectionTarget::personal($s->event, $s->series, 'unit', $run, PlacementPath::fromString((string) $path)),
        );
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $plan = $this->plan();
        self::assertSame([], $plan->runs);
        self::assertSame([], $plan->graphs);
        self::assertCount(1, $plan->publicContents);
        self::assertCount(1, $plan->selections);
        self::assertNull($plan->selections[0]->target->run);
    }

    public function testOffsetEditsKeepPathAuthorityAndFreshReplacementDoesNotRepointOldMark(): void
    {
        $s = $this->s;
        $path = $this->place($s->root, $s->event, 0);
        $run = $s->run($s->alice);
        $target = SelectionTarget::personal(
            $s->event,
            $s->series,
            'unit',
            $run,
            PlacementPath::fromString((string) $path),
        );
        $s->mark($s->alice, 'agenda', $target);
        $s->base->connection->update(
            'collection_item',
            ['offset_days' => 20, 'position' => 99],
            ['public_uuid' => $path->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $plan = $this->plan();
        self::assertTrue($target->sameAs($plan->selections[0]->target));
        self::assertSame(20, array_values($plan->graphs)[0][(string) $path]['composed_days']);
        self::assertSame('2026-03-28', (string) $plan->runs[0]->anchor);
        $s->base->connection->delete(
            'collection_item',
            ['public_uuid' => $path->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $fresh = $this->place($s->root, $s->event, 20);
        $plan = $this->plan();
        self::assertSame([], $plan->selections);
        self::assertSame([(string) $fresh], array_keys(array_values($plan->graphs)[0]));
    }

    public function testExplicitZeroAncestorOffsetDoesNotInventAPublicAnchor(): void
    {
        $s = $this->s;
        $branch = $s->base->calendar('branch')->id;
        $this->place($s->root, $branch, 0);
        $inner = $this->place($branch, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $plan = $this->plan();
        self::assertSame([], $plan->publicContents);
        $row = array_values(array_values($plan->graphs)[0])[0];
        self::assertTrue($row['requires_anchor']);
        self::assertSame(0, $row['composed_days']);
        self::assertStringEndsWith((string) $inner, $row['placement_path']);
    }

    public function testLaterRequiredCycleCannotReleaseAnEarlierValidRoot(): void
    {
        $s = $this->s;
        $this->place($s->root, $s->event);
        $bad = $s->base->calendar('bad-root')->id;
        $this->place($bad, $bad);
        foreach ([$s->root, $bad] as $root) {
            $s->mark($s->alice, 'follow', SelectionTarget::publication($root));
        }
        $called = false;
        try {
            InjectedServices::make(PersonalDiscovery::class, [$s->base->connection])->consume(
                $s->alice,
                static function () use (&$called): void {
                    $called = true;
                },
            );
            self::fail('A later required invalid graph must suppress the entire consumer.');
        } catch (DomainException $failure) {
            self::assertSame('reader.collection_cycle', $failure->getMessage());
        }
        self::assertFalse($called);
        self::assertFalse($s->base->connection->isTransactionActive());
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($bad));
        self::assertCount(1, $this->plan()->publicContents);
    }

    public function testActualPathAndPublicationEditsCommitDuringAutocommitConsumption(): void
    {
        $s = $this->s;
        $path = $this->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $other = SyntheticDatabase::connect();
        try {
            InjectedServices::make(PersonalDiscovery::class, [$s->base->connection])->consume(
                $s->alice,
                function (PersonalReadPlan $plan) use ($s, $path, $other): void {
                    self::assertSame($s->base->connection, $plan->connection);
                    self::assertFalse($plan->connection->isTransactionActive());
                    self::assertCount(1, $plan->publicContents);
                    $other->beginTransaction();
                    foreach (
                        [
                            'SELECT id FROM collection_item WHERE public_uuid=? FOR UPDATE NOWAIT' => $path->bytes(),
                            'SELECT id FROM publication WHERE public_uuid=? FOR UPDATE NOWAIT' => $s->event->bytes(),
                        ] as $sql => $id
                    ) {
                        self::assertNotFalse($other->fetchOne($sql, [$id], [ParameterType::BINARY]));
                    }
                    $other->executeStatement(
                        'DELETE FROM collection_item WHERE public_uuid=?',
                        [$path->bytes()],
                        [ParameterType::BINARY],
                    );
                    $other->executeStatement(
                        "UPDATE publication SET visibility='private',version=version+1 WHERE public_uuid=?",
                        [$s->event->bytes()],
                        [ParameterType::BINARY],
                    );
                    $other->commit();
                    self::assertSame(
                        'private',
                        $plan->connection->fetchOne(
                            'SELECT visibility FROM publication WHERE public_uuid=?',
                            [$s->event->bytes()],
                            [ParameterType::BINARY],
                        ),
                    );
                    self::assertSame(
                        0,
                        (int) $plan->connection->fetchOne(
                            'SELECT COUNT(*) FROM collection_item WHERE public_uuid=?',
                            [$path->bytes()],
                            [ParameterType::BINARY],
                        ),
                    );
                    self::assertCount(1, $plan->publicContents);
                },
            );
            self::assertSame([], $this->plan()->publicContents);
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->s = new PersonalSourceScenario();
    }

    protected function tearDown(): void
    {
        $this->s->base->connection->close();
    }
}
