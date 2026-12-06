<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Freshness\ReadChecks as PreparationChecks;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Policy-specific semantic regressions. These generous correctness budgets are not latency proof. */
final class ReadStrategiesTest extends TestCase
{
    protected ReadPolicy $readPolicy;
    private PublicationScenario $scenario;
    private Identity $root;

    /** @return iterable<string, array{FreshnessPolicy}> */
    public static function freshnessPolicies(): iterable
    {
        foreach (FreshnessPolicy::cases() as $policy) {
            yield $policy->value => [$policy];
        }
    }

    /** @return iterable<string, array{FreshnessPolicy, PaginationPolicy}> */
    public static function maintenancePolicies(): iterable
    {
        foreach (FreshnessPolicy::cases() as $freshness) {
            foreach (PaginationPolicy::cases() as $pagination) {
                yield $freshness->value . '/' . $pagination->value => [$freshness, $pagination];
            }
        }
    }

    /** @return iterable<string,array{FreshnessPolicy,PaginationPolicy,bool}> */
    public static function temporalMoves(): iterable
    {
        foreach (FreshnessPolicy::cases() as $freshness) {
            foreach (PaginationPolicy::cases() as $pagination) {
                foreach ([false, true] as $ahead) {
                    yield $freshness->value . '/' . $pagination->value . '/' . ($ahead ? 'ahead'
                            : 'behind') => [$freshness, $pagination, $ahead];
                }
            }
        }
    }

    public function testControlledColdAndWarmPagesNeedNoTemporalCopyAndSurviveManagedCacheLoss(): void
    {
        $events = $this->events(5);
        $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $first = $this->reader()->read(null, $this->root, $this->query());
        self::assertCount(2, $first->items);
        self::assertNotNull($first->nextCursor);
        $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $second = $this->reader()->read(null, $this->root, $this->query($first->nextCursor));
        self::assertCount(2, $second->items);
        self::assertNotNull($second->nextCursor);
        $third = $this->reader()->read(null, $this->root, $this->query($second->nextCursor));
        self::assertCount(1, $third->items);
        self::assertNull($third->nextCursor);
        $actual = array_map(static fn($item): string => (string) $item->target->publication,
            [...$first->items, ...$second->items, ...$third->items]);
        self::assertCount(5, array_unique($actual));
        $expected = array_map(strval(...), $events);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shared_fixed_fact'",
            ),
        );
    }

    /** @return list<Identity> */
    private function events(int $count): array
    {
        $result = [];
        for ($index = 0; $index < $count; ++$index) {
            $event = $this->scenario->event('strategy-' . $index)->id;
            InjectedServices::make(
                Memberships::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($this->root, $event),
                $this->scenario->version($this->root),
            );
            $result[] = $event;
        }

        return $result;
    }

    private function reader(
        ?Connection $connection = null,
        int $milliseconds = 30000,
        ?ReadPolicy $policies = null,
        ?RuleRegistry $registry = null,
    ): CollectionOccurrences {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $connection ?? $this->scenario->connection,
                        $this->scenario->accounts->clock,
                        $registry ?? new RuleRegistry([new FixedRuleProvider()]),
                        'policies' => $policies ?? $this->readPolicy,
                    ],
                ),
                $this->scenario->types,
                new SignedReadCursor($this->scenario->accounts->clock, str_repeat('synthetic-test-cursor-', 4)),
            ],
        );
    }

    private function query(?string $after = null): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2, after: $after);
    }

    public function testOptionalPlanningSizeCannotChangeCurrentAccessAndOldMetadataStillWorks(): void
    {
        $events = $this->events(5);
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        foreach ($events as $event) {
            $series = Identity::fromBytes(
                (string) $this->scenario->connection->fetchOne(
                    'SELECT public_uuid FROM time_rule WHERE content_id=?',
                    [$this->scenario->internal($event)],
                ),
            );
            $edits->update(
                $this->scenario->owner,
                $event,
                $this->scenario->version($event),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                    series: $series,
                ),
            );
        }
        $reader = $this->reader();
        $first = $reader->read(null, $this->root, $this->query());
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'),
        );
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $raw = $this->scenario->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata');
        self::assertIsString($raw);
        $metadata = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        unset($metadata['workRows']);
        $this->scenario->connection->executeStatement(
            'UPDATE cache_collection_read_metadata SET metadata=?',
            [json_encode($metadata, \JSON_THROW_ON_ERROR)],
        );
        self::assertEquals($first->items, $reader->read(null, $this->root, $this->query())->items);
        $metadata['workRows'] = 1000000;
        $this->scenario->connection->executeStatement(
            'UPDATE cache_collection_read_metadata SET metadata=?',
            [json_encode($metadata, \JSON_THROW_ON_ERROR)],
        );
        self::assertEquals($first->items, $reader->read(null, $this->root, $this->query())->items);
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $events[0],
            $this->scenario->version($events[0]),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $visible = $reader->read(null, $this->root, $this->query());
        self::assertNotContains(
            (string) $events[0],
            array_map(static fn($item): string => (string) $item->target->publication, $visible->items),
        );
    }

    private function maintenance(): PreparationMaintenance
    {
        return InjectedServices::make(
            PreparationMaintenance::class,
            [
                $this->scenario->connection,
                $this->scenario->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                $this->readPolicy,
            ],
        );
    }

    public function testLiveContinuationUsesCurrentTextAfterSupportedEdit(): void
    {
        $this->events(5);
        $reader = $this->reader();
        $first = $reader->read(null, $this->root, $this->query());
        $next = $reader->read(null, $this->root, $this->query($first->nextCursor));
        $changed = $next->items[0]->target->publication;
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $changed,
            $this->scenario->version($changed),
            EntryPatch::in('en')->withTitle('Current invented title'),
        );
        $current = $reader->read(null, $this->root, $this->query($first->nextCursor));
        self::assertSame((string) $changed, (string) $current->items[0]->target->publication);
        self::assertSame('Current invented title', $current->items[0]->publication->title);
    }

    public function testStrictContinuationRestartsAfterSupportedEdit(): void
    {
        $events = $this->events(5);
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            PaginationPolicy::StrictRestart,
            $this->readPolicy->checkOverride ? $this->readPolicy->checks : null,
        );
        $first = $this->reader()->read(null, $this->root, $this->query());
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $events[0],
            $this->scenario->version($events[0]),
            EntryPatch::in('en')->withTitle('Changed invented title'),
        );
        $this->expectExceptionMessage('cursor.restart_required');
        $this->reader()->read(null, $this->root, $this->query($first->nextCursor));
    }

    public function testPaginationSwitchDoesNotReinterpretExistingCursor(): void
    {
        $this->events(5);
        $first = $this->reader()->read(null, $this->root, $this->query());
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            PaginationPolicy::StrictRestart,
            $this->readPolicy->checkOverride ? $this->readPolicy->checks : null,
        );
        $this->expectExceptionMessage('cursor.restart_required');
        $this->reader()->read(null, $this->root, $this->query($first->nextCursor));
    }

    public function testAudienceMutationInvalidatesClassificationAndCurrentReadHidesTheMember(): void
    {
        $events = $this->events(1);
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query())->items);
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $events[0],
            $this->scenario->version($events[0]),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertCount(0, $this->reader()->read(null, $this->root, $this->query())->items);
        self::assertCount(1, $this->reader()->read($this->scenario->owner, $this->root, $this->query())->items);
    }

    public function testAuthoritativeVerificationRemainsIndependentOfLivePagination(): void
    {
        $this->events(5);
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $first = $this->reader()->read(null, $this->root, $this->query());
        self::assertCount(2, $first->items);
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shared_fixed_fact'",
            ),
            'Verification reads authoritative source without rebuilding unused temporal copies.',
        );
        self::assertCount(2, $this->reader()->read(null, $this->root, $this->query($first->nextCursor))->items);
    }

    #[DataProvider('freshnessPolicies')]
    public function testHiddenUnsupportedSourceDoesNotInvalidateStrictVisibleContinuation(FreshnessPolicy $freshness,
    ): void {
        $this->events(5);
        $hidden = $this->scenario->event('hidden-native-partition', 'private')->id;
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($this->root, $hidden),
            $this->scenario->version($this->root),
        );
        $reader = $this->reader(policies: new ReadPolicy($freshness, PaginationPolicy::StrictRestart));
        $first = $reader->read(null, $this->root, $this->query());
        $expected = $reader->read(null, $this->root, $this->query($first->nextCursor));
        $this->scenario->connection->executeStatement(
            'UPDATE time_rule SET provider_key=? WHERE content_id=?',
            ['example.unavailable', $this->scenario->internal($hidden)],
        );
        $actual = $reader->read(null, $this->root, $this->query($first->nextCursor));
        self::assertSame(array_map(static fn($item): string => (string) $item->target->publication, $expected->items),
            array_map(static fn($item): string => (string) $item->target->publication, $actual->items));
    }

    public function testStrictCanonicalTraversalStillHonorsScopedMaintenance(): void
    {
        $this->events(1);
        $this->maintenance()->begin($this->root);
        $this->expectExceptionMessage('installation.read_freshness_maintenance');
        $this
            ->reader(policies: new ReadPolicy(FreshnessPolicy::ControlledWrites, PaginationPolicy::StrictRestart))
            ->read(null, $this->root, $this->query());
    }

    #[DataProvider('maintenancePolicies')]
    public function testScopedMaintenanceDoesNotDependOnARegisteredFixedProvider(
        FreshnessPolicy $freshness,
        PaginationPolicy $pagination,
    ): void {
        $this->maintenance()->begin($this->root);
        $this->expectExceptionMessage('installation.read_freshness_maintenance');
        $this
            ->reader(policies: new ReadPolicy($freshness, $pagination), registry: new RuleRegistry([]))
            ->read(null, $this->root, $this->query());
    }

    public function testPrivateRootMaintenanceRemainsOpaqueWithoutAFixedProvider(): void
    {
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $this->root,
            $this->scenario->version($this->root),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->maintenance()->begin($this->root);
        $this->expectExceptionMessage('resource.not_found');
        $this->reader(registry: new RuleRegistry([]))->read(null, $this->root, $this->query());
    }

    public function testUnpaginatedPrimitiveHonorsScopedMaintenanceWithoutAFixedProvider(): void
    {
        $this->maintenance()->begin($this->root);
        $this->expectExceptionMessage('installation.read_freshness_maintenance');
        $window = ViewerWindow::create(
            CivilDate::fromString('2026-11-01'),
            CivilDate::fromString('2026-11-08'),
            new DateTimeZone('UTC'),
        );
        InjectedServices::make(
            CalendarOccurrences::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, new RuleRegistry([])],
        )
            ->read(null, $this->root, $window->evaluation);
    }

    public function testAllFourPolicyCombinationsProduceTheSameUnchangedCompleteTraversal(): void
    {
        $events = $this->events(5);
        $expected = array_map(strval(...), $events);
        sort($expected);
        foreach (FreshnessPolicy::cases() as $freshness) {
            foreach (PaginationPolicy::cases() as $pagination) {
                $this->readPolicy = new ReadPolicy($freshness, $this->readPolicy->pagination);
                $this->readPolicy = new ReadPolicy(
                    $this->readPolicy->freshness,
                    $pagination,
                    $this->readPolicy->checkOverride ? $this->readPolicy->checks : null,
                );
                $actual = [];
                $after = null;
                do {
                    $page = $this->reader()->read(null, $this->root, $this->query($after));
                    foreach ($page->items as $item) {
                        $actual[] = (string) $item->target->publication;
                    }
                    $after = $page->nextCursor;
                } while (null !== $after);
                self::assertCount(5, array_unique($actual));
                sort($actual);
                self::assertSame($expected, $actual, $freshness->value . '/' . $pagination->value);
            }
        }
    }

    public function testOneAuthoredEventIsReusedAcrossRootsAndCallersWithoutTemporalCopies(): void
    {
        $events = $this->events(1);
        $other = $this->scenario->calendar('other-strategy-root')->id;
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($other, $events[0]),
            $this->scenario->version($other),
        );
        $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $left = $this->reader()->read(null, $this->root, $this->query());
        $right = $this->reader()->read($this->scenario->owner, $other, $this->query());
        self::assertEquals($left->items[0]->target, $right->items[0]->target);
        self::assertEquals($left->items[0]->time, $right->items[0]->time);
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shared_fixed_fact'",
            ),
        );
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
    }

    public function testExactGrantsNeverAuthorizePrivateSiblingsThroughTheCachedRepresentative(): void
    {
        $events = $this->events(2);
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        foreach ($events as $event) {
            $edits->update(
                $this->scenario->owner,
                $event,
                $this->scenario->version($event),
                EntryPatch::in('en')->withVisibility('private')->withState('published'),
            );
        }
        self::assertCount(2, $this->reader()->read($this->scenario->owner, $this->root, $this->query())->items);
        foreach ($events as $index => $event) {
            $name = 'ScopedReader' . $index;
            $initial = $this->scenario->accounts->active($name, strtolower($name) . '@example.invalid');
            $role = $this->scenario->accounts->role(['publication.read_private']);
            $reference = Identity::fromBytes(
                (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
            );
            InjectedServices::make(
                RoleAssignments::class,
                [$this->scenario->connection, $this->scenario->accounts->clock],
            )->assign(
                $this->scenario->admin,
                $initial->id,
                $reference,
                TestAccounts::roleVersionFor($this->scenario->connection, $reference),
                RoleScope::publication($event),
            );
            $actor = $this->scenario->accounts->login->password(
                $name,
                TestAccounts::PASSWORD,
                $this->scenario->accounts->address,
            );
            $page = $this->reader()->read($actor, $this->root, $this->query());
            self::assertCount(1, $page->items);
            self::assertSame((string) $event, (string) $page->items[0]->target->publication);
        }
    }

    public function testAnotherColdReaderCompletesWhileClassificationPublicationIsUncommitted(): void
    {
        $this->events(2);
        $other = SyntheticDatabase::connect();
        $window = ViewerWindow::create(
            CivilDate::fromString('2026-11-01'),
            CivilDate::fromString('2026-11-08'),
            new DateTimeZone('UTC'),
        );
        $source = InjectedServices::make(
            CalendarOccurrences::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, new RuleRegistry([new FixedRuleProvider()])],
        );
        try {
            $page = $source->consume(
                null,
                $this->root,
                $window->evaluation,
                function () use ($other) {
                    self::assertFalse($this->scenario->connection->isTransactionActive());

                    return $this->reader($other, 750)->read(null, $this->root, $this->query());
                },
                page: new CalendarPageRequest($window, null, 2),
            );
            self::assertCount(2, $page->items);
            self::assertNull($page->nextCursor);
        } finally {
            $other->close();
        }
    }

    public function testMixedFixedAndExceptionalCalendarKeepsCompleteOrderingAndUnchangedStrictCursorAfterRecovery(
    ): void {
        $events = $this->events(5);
        $this->reader()->read(null, $this->root, $this->query());
        // Approved synthetic external maintenance: introduce a genuine temporal override, then
        // run the shared Core reconciliation before relying on controlled reads again.
        $rule = $this->scenario->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->scenario->internal($events[0])],
        );
        $this->scenario->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'replace',
            'replacement_shape' => 'date',
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-03',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            PaginationPolicy::StrictRestart,
            $this->readPolicy->checkOverride ? $this->readPolicy->checks : null,
        );
        $first = $this->reader()->read(null, $this->root, $this->query());
        $second = $this->reader()->read(null, $this->root, $this->query($first->nextCursor));
        $third = $this->reader()->read(null, $this->root, $this->query($second->nextCursor));
        self::assertSame((string) $events[0], (string) $third->items[0]->target->publication);
        self::assertSame('2026-11-02', $third->items[0]->time->startDate);
        self::assertCount(5, [...$first->items, ...$second->items, ...$third->items]);
        $this->scenario->connection->executeStatement('DELETE FROM cache_occurrence');
        $this->scenario->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $restored = $this->reader()->read(null, $this->root, $this->query($second->nextCursor));
        self::assertEquals($third->items, $restored->items);
    }

    public function testExplicitAssuranceOverrideReportsItsRealGuaranteesAndRepairsCorruptClassification(): void
    {
        $this->events(3);
        $before = $this->reader()->read(null, $this->root, $this->query());
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            $this->readPolicy->pagination,
            new PreparationChecks(['derived', 'source']),
        );
        $state = $this->maintenance()->status();
        self::assertSame('controlled_writes', $state['policy']);
        self::assertTrue($state['check_override']);
        self::assertTrue($state['effective_guarantees']['external_source_verification']);
        self::assertTrue($state['effective_guarantees']['derived_state_verification']);
        $this->reader()->read(null, $this->root, $this->query());
        // Out-of-contract corruption: same source revision, different complete metadata bytes.
        $this->scenario->connection->executeStatement(
            'UPDATE cache_collection_read_metadata SET metadata=?',
            ['{"ids":[],"direct":true,"fixed":true,"rules":false}'],
        );
        $after = $this->reader()->read(null, $this->root, $this->query());
        self::assertEquals($before->items, $after->items);
        self::assertNotSame(
            '{"ids":[],"direct":true,"fixed":true,"rules":false}',
            $this->scenario->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
        );
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            $this->readPolicy->pagination,
            new PreparationChecks([]),
        );
        self::assertFalse($this->maintenance()->status()['effective_guarantees']['external_source_verification']);
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, $this->readPolicy->pagination, null);
        self::assertFalse($this->maintenance()->status()['check_override']);
        // Assurance changes do not change live continuation semantics or grant authority.
        self::assertCount(1, $this->reader()->read(null, $this->root, $this->query($before->nextCursor))->items);
    }

    public function testNestedCalendarSharesTheCanonicalRemainderWithoutLosingItsDirectFixedEntries(): void
    {
        $events = $this->events(2);
        $nested = $this->scenario->calendar('nested-strategy')->id;
        $leaf = $this->scenario->event('nested-leaf')->id;
        $memberships = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        $memberships->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($nested, $leaf),
            $this->scenario->version($nested),
        );
        // Structural graph fixture, as in CollectionDiscoveryTest. Built-in calendar authoring
        // intentionally accepts events only; this is a reader/composition compatibility proof.
        $this->scenario->connection->insert(
            'collection_item',
            [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $this->scenario->internal($this->root),
                'child_id' => $this->scenario->internal($nested),
                'position' => 0,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $first = $this->reader()->read(null, $this->root, $this->query());
        $second = $this->reader()->read(null, $this->root, $this->query($first->nextCursor));
        $actual = array_map(static fn($item): string => (string) $item->target->publication,
            [...$first->items, ...$second->items]);
        $expected = array_map(strval(...), [...$events, $leaf]);
        sort($actual);
        sort($expected);
        self::assertSame($expected, $actual);
        self::assertNull($second->nextCursor);
    }

    #[DataProvider('temporalMoves')]
    public function testMovesAcrossTheCursorHaveTheSelectedPolicySemantics(
        FreshnessPolicy $freshness,
        PaginationPolicy $pagination,
        bool $ahead,
    ): void {
        $events = $this->events(5);
        foreach ($events as $index => $event) {
            $this->setTime($event, '2026-11-0' . ($index + 1));
        }
        $this->readPolicy = new ReadPolicy($freshness, $this->readPolicy->pagination);
        $this->readPolicy = new ReadPolicy(
            $this->readPolicy->freshness,
            $pagination,
            $this->readPolicy->checkOverride ? $this->readPolicy->checks : null,
        );
        $first = $this->reader()->read(null, $this->root, $this->query());
        self::assertSame([(string) $events[0], (string) $events[1]],
            array_map(static fn($item): string => (string) $item->target->publication, $first->items));
        $this->setTime($ahead ? $events[0] : $events[3], $ahead ? '2026-11-06' : '2026-11-01');
        if (PaginationPolicy::StrictRestart === $pagination) {
            $this->expectExceptionMessage('cursor.restart_required');
            $this->reader()->read(null, $this->root, $this->query($first->nextCursor));

            return;
        }
        $actual = [];
        $after = $first->nextCursor;
        do {
            $page = $this->reader()->read(null, $this->root, $this->query($after));
            foreach ($page->items as $item) {
                $actual[] = (string) $item->target->publication;
            }
            $after = $page->nextCursor;
        } while (null !== $after);
        self::assertSame(
            array_map(
                strval(...),
                $ahead ? [$events[2], $events[3], $events[4], $events[0]] : [$events[2], $events[4]],
            ),
            $actual,
        );
    }

    private function setTime(Identity $event, string $date): void
    {
        $series = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->scenario->internal($event)],
            ),
        );
        InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->update(
            $this->scenario->owner,
            $event,
            $this->scenario->version($event),
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date($date), series: $series),
        );
    }

    public function testLiveCursorRemainsBoundToItsCalendarEvenWhenTheSourceEntriesMatch(): void
    {
        $events = $this->events(3);
        $other = $this->scenario->calendar('cursor-other-root')->id;
        $memberships = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        foreach ($events as $event) {
            $memberships->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($other, $event),
                $this->scenario->version($other),
            );
        }
        $first = $this->reader()->read(null, $this->root, $this->query());
        $this->expectExceptionMessage('cursor.restart_required');
        $this->reader()->read(null, $other, $this->query($first->nextCursor));
    }

    public function testTrustedViewOverrideIsSharedThroughPreparationAndDoesNotChangeInstallationDefaults(): void
    {
        $this->events(3);
        $strictPolicy = new ReadPolicy(FreshnessPolicy::ControlledWrites, PaginationPolicy::StrictRestart);
        $strict = $this->reader(policies: $strictPolicy);
        $first = $strict->read(null, $this->root, $this->query());
        self::assertSame($strictPolicy->describe(), $first->readPolicy?->describe());
        self::assertSame('live_keyset', $this->maintenance()->status()['pagination']);
        $this->expectExceptionMessage('cursor.restart_required');
        $this->reader()->read(null, $this->root, $this->query($first->nextCursor));
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->scenario = new PublicationScenario();
        $this->root = $this->scenario->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
