<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Preparation\CandidateRecovery;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Preparation\PreparedPersonalSelection;
use Calendify\Core\Module\Personal\Read\PersonalDiscovery;
use Calendify\Core\Module\Personal\Read\PersonalOccurrences;
use Calendify\Core\Module\Personal\Read\PersonalStreamReader;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Personal\PersonalSourceScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\PreparedFixedProvider;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Compare selected shared facts with the canonical provider path under synthetic correctness checks. */
final class PersonalReadFoundationTest extends TestCase
{
    protected ReadPolicy $readPolicy;
    private PersonalSourceScenario $s;
    private int $sequence = 0;

    public function testDistinctRootsUseOneSharedMembershipKeysetAndKeepEachPlacement(): void
    {
        $s = $this->s;
        $this->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        for ($index = 0; $index < 31; ++$index) {
            $root = $s->base->calendar('shared-root-' . $index)->id;
            $this->place($root, $s->event);
            $s->mark($s->alice, 'follow', SelectionTarget::publication($root));
        }
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $plan = InjectedServices::make(PersonalDiscovery::class, [$connection])->consume(
                $s->alice,
                static fn(PersonalReadPlan $plan): PersonalReadPlan => $plan,
            );
            self::assertCount(32, $plan->graphs);
            self::assertCount(1, $plan->publicContents);
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM collection_item item'),
                ),
            );
            self::assertSame(
                $this->items($this->read(reference: true)),
                $this->items($this->read(connection: $connection)),
            );
        } finally {
            $connection->close();
        }
    }

    private function place(Identity $root, Identity $event): void
    {
        $this->s->base->connection->insert('collection_item', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $this->s->base->internal($root),
            'child_id' => $this->s->base->internal($event),
            'position' => 0,
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    /** @return list<array{digest:string,document:array<string,mixed>}> */
    private function items(PersonalStreamPage $page): array
    {
        $wire = (new CalendarPageEncoder())->encode($page);
        $document = json_decode($wire, true, 16, \JSON_THROW_ON_ERROR);

        return array_map(static fn(int $index): array => [
            'digest' => bin2hex($page->items[$index]->target->digest()),
            'document' => $document['items'][$index],
        ], array_keys($page->items));
    }

    /** @phpstan-impure Reads current mutable SQL state. */
    private function read(
        ?OccurrenceQuery $query = null,
        ?Connection $connection = null,
        bool $reference = false,
    ): PersonalStreamPage {
        return $this->reader($connection, $reference)->read($this->s->alice, $query ?? $this->query());
    }

    private function reader(?Connection $connection = null, bool $reference = false): PersonalStreamReader
    {
        $s = $this->s->base;
        $provider = $reference ? new PreparedFixedProvider() : new FixedRuleProvider();
        $rules = new RuleRegistry([$provider]);
        $evaluation = InjectedServices::make(
            PersonalEvaluation::class,
            [$rules, $s->types],
            InjectedServices::forConnection($connection ?? $s->connection),
        );
        $prepared = InjectedServices::make(PreparedPersonalSelection::class, [$rules, $s->types, $evaluation]);
        $temporal = InjectedServices::make(
            PersonalOccurrences::class,
            [
                $connection ?? $s->connection,
                $evaluation,
                $prepared,
                InjectedServices::make(
                    CandidateRecovery::class,
                    [$connection ?? $s->connection, $s->accounts->clock, $rules],
                ),
                'policies' => $this->readPolicy,
            ],
        );

        return InjectedServices::personalStream(
            $temporal,
            $s->types,
            new SignedReadCursor($s->accounts->clock, str_repeat('synthetic-personal-foundation-', 3)),
        );
    }

    private function query(int $size = 100, ?string $after = null): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $size, after: $after);
    }

    public function testSharedAndExceptionalUnitsMergeExactlyBeforeIgnoreAwarePagination(): void
    {
        $s = $this->s;
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        for ($index = 0; $index < 35; ++$index) {
            $event = $this->event();
            $this->place($s->root, $event);
            if (0 === $index % 7) {
                $s->mark($s->alice, 'ignore', SelectionTarget::occurrence($event, $this->series($event), 'unit'));
            }
            if (0 === $index % 11) {
                $s->mark($s->alice, 'like', SelectionTarget::publication($event));
            }
            if (0 === $index) {
                $s->base->connection->insert('occurrence_override', [
                    'public_uuid' => Identity::create()->bytes(),
                    'rule_id' => $this->rule($event),
                    'original_key' => 'extra',
                    'action' => 'include',
                    'replacement_shape' => 'date',
                    'start_date' => '2026-11-02',
                    'end_date' => '2026-11-03',
                    'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
                ], ['public_uuid' => ParameterType::BINARY]);
            }
        }
        $expected = $this->items($this->read(reference: true));
        $seen = [];
        $cursor = null;
        do {
            $page = $this->read($this->query(4, $cursor));
            array_push($seen, ...$this->items($page));
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame($expected, $seen);
        self::assertCount(31, $seen);
        self::assertCount(31, array_unique(array_column($seen, 'digest')));
    }

    private function event(): Identity
    {
        return $this->s->base->event('foundation-event-' . (++$this->sequence))->id;
    }

    private function series(Identity $event): Identity
    {
        return Identity::fromBytes(
            (string) $this->s->base->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->s->base->internal($event)],
            ),
        );
    }

    private function rule(Identity $event): string
    {
        return (string) $this->s->base->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=? ORDER BY id LIMIT 1',
            [$this->s->base->internal($event)],
        );
    }

    public function testCacheLossAndDmlOnlyModeSwitchKeepSemanticContinuation(): void
    {
        $s = $this->s;
        foreach (range(1, 5) as $index) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        }
        $first = $this->read($this->query(2));
        self::assertNotNull($first->nextCursor);
        $next = $this->read($this->query(2, $first->nextCursor));
        $s->base->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        self::assertSame($this->items($next), $this->items($this->read($this->query(2, $first->nextCursor))));
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        self::assertSame($this->items($next), $this->items($this->read($this->query(2, $first->nextCursor))));
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::ControlledWrites, $this->readPolicy->pagination);
        self::assertSame($this->items($next), $this->items($this->read($this->query(2, $first->nextCursor))));
    }

    public function testCurrentTextAndTimeEditsRestartWithoutDuplicatingSharedFacts(): void
    {
        $s = $this->s;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::StrictRestart);
        $other = $this->event();
        foreach ([$s->event, $other] as $event) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        }
        $first = $this->read($this->query(1));
        self::assertNotNull($first->nextCursor);
        $before = $s->base->connection->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$this->rule($s->event)],
        );
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$s->base->connection, $s->base->accounts->clock, $s->base->types],
        );
        $edits->update(
            $s->base->owner,
            $s->event,
            $s->base->version($s->event),
            EntryPatch::in('en')->withTitle('Updated shared title'),
        );
        self::assertSame(
            $before,
            $s->base->connection->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$this->rule($s->event)]),
        );
        $this->restart(fn() => $this->read($this->query(1, $first->nextCursor)));
        $edits->update(
            $s->base->owner,
            $s->event,
            $s->base->version($s->event),
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-04'), series: $s->series),
        );
        $page = $this->read();
        self::assertSame('2026-11-04', $page->items[1]->time->startDate);
        self::assertSame(
            1,
            (int) $s->base->connection->fetchOne(
                'SELECT COUNT(*) FROM time_rule WHERE content_id=?',
                [$s->base->internal($s->event)],
            ),
        );
        self::assertSame($this->items($this->read(reference: true)), $this->items($page));
    }

    private function restart(callable $read): void
    {
        try {
            $read();
            self::fail('A full-source change must restart the continuation.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.restart_required', $failure->getMessage());
        }
    }

    public function testRawTimeEditsFollowPolicyAndCorruptFactsCannotHideARequiredUnit(): void
    {
        $s = $this->s;
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        self::assertSame('2026-11-01', $this->read()->items[0]->time->startDate);
        $s->base->connection->update(
            'time_rule',
            ['start_date' => '2026-11-03', 'end_date' => '2026-11-04'],
            ['id' => $this->rule($s->event)],
        );
        // Source-based controlled access can already observe this external edit; it makes no
        // universal detection promise for other out-of-contract storage changes.
        self::assertSame('2026-11-03', $this->read()->items[0]->time->startDate);
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        self::assertSame('2026-11-03', $this->read()->items[0]->time->startDate);
        self::assertSame('2026-11-03', $this->read()->items[0]->time->startDate);
        self::assertSame(
            '2026-11-03',
            $s->base->connection->fetchOne('SELECT start_date FROM time_rule WHERE id=?', [$this->rule($s->event)]),
        );
    }

    public function testExactPublicMarkDoesNotRequireAnUnavailableSiblingRule(): void
    {
        $s = $this->s;
        $s->mark($s->alice, 'agenda', SelectionTarget::occurrence($s->event, $s->series, 'unit'));
        $row = $s->base->connection->fetchAssociative('SELECT * FROM time_rule WHERE id=?', [$this->rule($s->event)]);
        self::assertIsArray($row);
        unset($row['id'], $row['read_guard'], $row['read_supported'], $row['read_bytes'], $row['identity_digest'], $row['relative_result_shape'], $row['relative_start_time'], $row['relative_duration_days'], $row['parameter_bytes'], $row['relative_context_free']);
        $row['public_uuid'] = Identity::create()->bytes();
        $row['provider_key'] = 'example.absent';
        $row['parameters'] = '{"schema":"urn:example:absent:1","data":{}}';
        $s->base->connection->insert(
            'time_rule',
            $row,
            ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
        );
        self::assertCount(1, $this->read()->items);
        self::assertSame((string) $s->series, (string) $this->read()->items[0]->target->series);
    }

    public function testScopedMaintenanceBlocksAffectedPersonalRootsAndKeepsOtherOwnersUsable(): void
    {
        $s = $this->s;
        $this->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $other = $s->base->accounts->active('OtherPersonalOwner', 'other-personal-owner@example.invalid');
        $independent = $this->event();
        $s->mark($other, 'like', SelectionTarget::publication($independent));
        $this->maintenance()->begin($s->root);
        try {
            $this->read();
            self::fail('An affected followed root under explicit maintenance cannot be silently omitted.');
        } catch (DomainException $failure) {
            self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
        }
        self::assertCount(1, $this->reader()->read($other, $this->query())->items);
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $s->root, $this->query());
        self::assertCount(1, $this->read()->items);
    }

    private function maintenance(): PreparationMaintenance
    {
        return InjectedServices::make(
            PreparationMaintenance::class,
            [
                $this->s->base->connection,
                $this->s->base->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                $this->readPolicy,
            ],
        );
    }

    public function testNestedMaintenanceRefreshesPublicDescendantsForPersonalFollows(): void
    {
        $this->nestedMaintenance(false, false);
    }

    private function nestedMaintenance(bool $private, bool $privilegedWarm): void
    {
        $s = $this->s;
        $nested = $s->base->calendar('maintenance-nested', $private ? 'private' : 'public')->id;
        $event = $private ? $s->base->event('maintenance-private-event', 'private')->id : $s->event;
        $this->place($s->root, $nested);
        $this->place($nested, $event);
        $observer = $private ? $s->base->owner : $s->alice;
        if (!$private) {
            $s->mark($observer, 'follow', SelectionTarget::publication($s->root));
        }
        if ($private) {
            $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
            self::assertSame([], $this->read()->items);
        }
        self::assertSame('controlled_writes', $this->maintenance()->status()['policy']);
        $unrelated = $this->event();
        $otherFact = $s->base->connection->fetchAssociative(
            'SELECT id,public_uuid,content_id,version,read_guard FROM time_rule WHERE id=?',
            [$this->rule($unrelated)],
        );
        self::assertIsArray($otherFact);
        $before = $this->reader()->read($observer, $this->query());
        self::assertCount(1, $before->items);
        self::assertSame('2026-11-01', $before->items[0]->time->startDate);
        $rule = $this->rule($event);
        $oldGuard = $s->base->connection->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$rule]);
        $s->base->connection->update(
            'time_rule',
            ['start_date' => '2026-11-04', 'end_date' => '2026-11-05'],
            ['id' => $rule],
        );
        self::assertSame('2026-11-04', $this->reader()->read($observer, $this->query())->items[0]->time->startDate);
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(
                    MaintenanceAction::Rebuild,
                    $s->root,
                    $this->query(),
                    $privilegedWarm ? $s->base->owner : null,
                )['status'],
        );
        $actual = $this->reader()->read($observer, $this->query());
        self::assertCount(1, $actual->items);
        self::assertSame('2026-11-04', $actual->items[0]->time->startDate);
        self::assertSame(
            $this->items(
                $this
                    ->reader(reference: true)->read($observer, $this->query()),
            ),
            $this->items($actual),
        );
        self::assertNotSame(
            $oldGuard,
            $s->base->connection->fetchOne('SELECT read_guard FROM time_rule WHERE id=?', [$rule]),
        );
        self::assertSame(
            $otherFact,
            $s->base->connection->fetchAssociative(
                'SELECT id,public_uuid,content_id,version,read_guard FROM time_rule WHERE id=?',
                [$this->rule($unrelated)],
            ),
        );
        self::assertFalse($this->maintenance()->status()['maintenance']);
        self::assertSame('controlled_writes', $this->maintenance()->status()['policy']);
        if ($private) {
            self::assertSame([], $this->read()->items);
        }
    }

    public function testAnonymousNestedMaintenanceRefreshesPrivateDescendantsForTheirOwner(): void
    {
        $this->nestedMaintenance(true, false);
    }

    public function testPrivatePrincipalNestedMaintenanceUsesTheSameSharedFacts(): void
    {
        $this->nestedMaintenance(true, true);
    }

    public function testNestedMaintenanceCycleRetainsBarrierAndRollsBackFactChanges(): void
    {
        $s = $this->s;
        $nested = $s->base->calendar('maintenance-private-cycle', 'private')->id;
        $this->place($s->root, $nested);
        $this->place($nested, $s->event);
        $this->place($nested, $s->root);
        $rule = $this->rule($s->event);
        $before = $s->base->connection->fetchAssociative(
            'SELECT id,public_uuid,content_id,version,read_guard FROM time_rule WHERE id=?',
            [$rule],
        );
        self::assertIsArray($before);
        $s->base->connection->update(
            'time_rule',
            ['start_date' => '2026-11-04', 'end_date' => '2026-11-05'],
            ['id' => $rule],
        );
        try {
            $this->maintenance()->execute(MaintenanceAction::Rebuild, $s->root, $this->query());
            self::fail(
                'Privileged descendant maintenance must refuse an authored cycle even outside the warming audience.',
            );
        } catch (DomainException $failure) {
            self::assertSame('reader.collection_cycle', $failure->getMessage());
        }
        self::assertTrue($this->maintenance()->status()['maintenance']);
        self::assertSame('freshness.reconciliation_failed', $this->maintenance()->status()['last_failure_code']);
        self::assertSame(
            '2026-11-04',
            $s->base->connection->fetchOne('SELECT start_date FROM time_rule WHERE id=?', [$rule]),
        );
        $s->base->connection->executeStatement(
            'DELETE FROM collection_item WHERE collection_id=? AND child_id=?',
            [$s->base->internal($nested), $s->base->internal($s->root)],
        );
        self::assertSame(
            'rebuilt',
            $this
                ->maintenance()->execute(MaintenanceAction::Rebuild, $s->root, $this->query())['status'],
        );
        self::assertFalse($this->maintenance()->status()['maintenance']);
        self::assertSame(
            '2026-11-04',
            $this
                ->reader()->read($s->base->owner, $this->query())->items[0]->time->startDate,
        );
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
