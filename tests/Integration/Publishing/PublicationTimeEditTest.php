<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PublicationTimeEditTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    private PublicationEdits $edits;

    public function testTimeEditPreservesSeriesExactSelectionAndOpaqueBytesAndInvalidatesOnlyDerivedState(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $this->seedCache($event->id, $rule);
        $opaque = '{"schema":"urn:invented:future-event:99", "data":{"retained":true}}';
        $s->connection->update('content', ['attributes' => $opaque], ['id' => $s->internal($event->id)]);
        $storedPayload = $s->connection->fetchOne('SELECT attributes FROM content');
        $before = $s->connection->fetchAllAssociative('SELECT * FROM personal_selection');
        $changed = $this->edits->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::fromCivilInput(
                    '2026-11-03',
                    '00:00',
                    endTime: '00:30:00.123456',
                    timezone: 'Europe/Berlin',
                ),
                series: Identity::fromBytes($rule['public_uuid']),
            ),
        );
        self::assertSame('2', $changed->version);
        self::assertSame($rule['public_uuid'], $this->rule()['public_uuid']);
        self::assertSame($rule['id'], $this->rule()['id']);
        self::assertSame('2', (string) $this->rule()['version']);
        self::assertSame($before, $s->connection->fetchAllAssociative('SELECT * FROM personal_selection'));
        self::assertSame($storedPayload, $s->connection->fetchOne('SELECT attributes FROM content'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        self::assertSame('2', $s->version($event->id));
        self::assertCount(1, $this->events());
        $view = $s->publications->get(null, $event->id);
        self::assertSame('2026-11-03 00:30:00.123456', $view?->rules[0]['localEnd']);
        self::assertSame('2026-11-02 23:00:00.000000', $view->rules[0]['startUtc']);
    }

    /** @return array<string,mixed> */
    private function rule(): array
    {
        $row = $this->scenario->connection->fetchAssociative('SELECT * FROM time_rule ORDER BY id LIMIT 1');
        self::assertIsArray($row);

        return $row;
    }

    /** @param array<string, mixed> $rule */
    private function seedCache(Identity $event, array $rule): void
    {
        $s = $this->scenario;
        $target = SelectionTarget::occurrence($event, Identity::fromBytes($rule['public_uuid']), 'unit');
        $content = $s->internal($event);
        $s->connection->insert('personal_selection', [
            'account_id' => $s->accounts->internal($s->admin),
            'kind' => 'agenda',
            'publication_id' => $content,
            'series_id' => $rule['id'],
            'original_key' => 'unit',
            'target_key' => $target->digest(),
            'created_at' => '2026-10-25 12:00:00',
        ], ['target_key' => ParameterType::BINARY]);
        $generation = Identity::create()->bytes();
        $digest = hash('sha256', 'invented editor cache', true);
        $s->connection->insert('cache_evaluation_coverage', [
            'unit_kind' => 'series',
            'unit_id' => $rule['id'],
            'generation_token' => $generation,
            'date_from' => '2026-11-01',
            'date_until' => '2026-11-02',
            'utc_from' => '2026-11-01 00:00:00',
            'utc_until' => '2026-11-02 00:00:00',
            'fingerprint' => $digest,
            'expected_row_count' => 1,
            'completed_at' => '2026-10-25 12:00:00',
        ], ['generation_token' => ParameterType::BINARY, 'fingerprint' => ParameterType::BINARY]);
        $s->connection->insert(
            'cache_occurrence',
            [
                'occurrence_key' => $target->digest(),
                'unit_kind' => 'series',
                'unit_id' => $rule['id'],
                'generation_token' => $generation,
                'content_id' => $content,
                'series_id' => $rule['id'],
                'original_key' => 'unit',
                'placement_path' => '',
                'shape' => 'date',
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-02',
                'fingerprint' => $digest,
            ],
            [
                'occurrence_key' => ParameterType::BINARY,
                'generation_token' => ParameterType::BINARY,
                'fingerprint' => ParameterType::BINARY,
            ],
        );
    }

    /** Read actual successful aggregate updates, including concurrent workers.
     * @return list<array<string,string>>
     */
    private function events(): array
    {
        return $this->logs->read(
            $this->scenario->accounts->clock->now(),
            limit: 1000,
            action: 'publication.update',
            result: 'success',
        )['items'];
    }

    public function testEquivalentTimeKeepsRuleCoverageAndAggregateVersion(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $this->seedCache($event->id, $rule);
        $unchanged = $this->edits->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::fromCivilInput('2026-11-01', wholeDay: true),
                series: Identity::fromBytes($rule['public_uuid']),
            ),
        );
        self::assertSame('1', $unchanged->version);
        self::assertSame('1', (string) $this->rule()['version']);
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        self::assertCount(0, $this->events());
    }

    public function testBlindManagerCannotDistinguishAnEqualPrivateTimeFromAChangedOne(): void
    {
        $s = $this->scenario;
        $one = $s->event('one', 'private');
        $series = Identity::fromBytes($this->rule()['public_uuid']);
        $two = $s->event('two', 'private');
        $otherSeries = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$s->internal($two->id)],
            ),
        );
        $blind = $s->editor('Blind', ['event.manage']);
        self::assertNull($s->publications->get($blind, $one->id));
        self::assertNull($s->publications->get($blind, $two->id));
        $same = $this->edits->update(
            $blind,
            $one->id,
            '1',
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-01'), series: $series),
        );
        $changed = $this->edits->update(
            $blind,
            $two->id,
            '1',
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-03'), series: $otherSeries),
        );
        self::assertSame('2', $same->version);
        self::assertSame($same->version, $changed->version);
        self::assertCount(2, $this->events());
    }

    public function testStaleVersionForeignSeriesAndAbsentManageRightCannotMutateTime(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $series = Identity::fromBytes($rule['public_uuid']);
        $time = FixedTimeDefinition::date('2026-11-02');
        $this->denied(
            fn() => $this->edits->update(
                $s->owner,
                $event->id,
                '2',
                EntryPatch::in('en')->withFixedTime($time, series: $series),
            ),
            'write.precondition_failed',
        );
        $this->denied(
            fn() => $this->edits->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withFixedTime($time, series: Identity::create()),
            ),
            'time.single_fixed_series_required',
        );
        $this->denied(
            fn() => $this->edits->update(
                $s->admin,
                $event->id,
                '1',
                EntryPatch::in('en')->withFixedTime($time, series: $series),
            ),
            'access.denied',
        );
        self::assertSame($rule, $this->rule());
        self::assertSame('1', $s->version($event->id));
    }

    private function denied(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected Core denial.');
        } catch (DomainException $error) {
            self::assertSame($code, $error->getMessage());
        }
    }

    public function testMultipleSeriesCannotBeSilentlyReplacedWithOneFixedDefinition(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $s->connection->transactional(
            fn() => InjectedServices::make(AuthoredRuleWorkflow::class, [$s->connection])->insert(
                $s->internal($event->id),
                FixedTimeDefinition::date('2026-11-07'),
            ),
        );
        $this->denied(
            fn() => $this->edits->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-02'),
                    series: Identity::fromBytes($rule['public_uuid']),
                ),
            ),
            'time.single_fixed_series_required',
        );
        self::assertSame(2, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
        self::assertSame('1', $s->version($event->id));
    }

    public function testInternalTimeWritesRejectMissingTransactionBeforeChangingSourceOrFacts(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $before = $this->rule();
        $facts = $s->connection->fetchAllAssociative(
            'SELECT id,public_uuid,content_id,read_guard FROM time_rule ORDER BY id',
        );
        $store = InjectedServices::make(AuthoredRuleWorkflow::class, [$s->connection]);
        $changed = FixedTimeDefinition::date('2026-11-07');
        foreach (
            [
                fn() => $store->insert($s->internal($event->id), $changed),
                fn() => $store->replace($before, $changed),
            ] as $write
        ) {
            try {
                $write();
                self::fail('An internal time write must share its caller transaction.');
            } catch (LogicException $failure) {
                self::assertSame('write.transaction_required', $failure->getMessage());
            }
            self::assertSame($before, $this->rule());
            self::assertSame(
                $facts,
                $s->connection->fetchAllAssociative(
                    'SELECT id,public_uuid,content_id,read_guard FROM time_rule ORDER BY id',
                ),
            );
        }
    }

    public function testUnknownClockCanBeSetWithoutClearingModeratorHold(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        InjectedServices::make(Moderation::class, [$s->connection, $s->accounts->clock])->hold(
            $s->admin,
            $event->id,
            '1',
            'Invented local hold',
        );
        $changed = $this->edits->update(
            $s->owner,
            $event->id,
            '2',
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::fromCivilInput('2026-11-08'),
                series: Identity::fromBytes($rule['public_uuid']),
            ),
        );
        self::assertSame('3', $changed->version);
        self::assertSame('unknown', $this->rule()['shape']);
        self::assertNull($this->rule()['local_start']);
        self::assertNull($this->rule()['end_date']);
        self::assertSame('held', $s->connection->fetchOne('SELECT moderation_state FROM publication'));
        self::assertNull($s->publications->get($s->owner, $event->id));
    }

    public function testTimeDataUpgradeRefusesEvenAnOtherwiseEquivalentNoop(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $s->connection->executeStatement(
            "UPDATE core_installation SET time_data_version='invented-outdated-time-data' WHERE id=1",
        );
        $this->denied(
            fn() => $this->edits->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-01'),
                    series: Identity::fromBytes($rule['public_uuid']),
                ),
            ),
            'time.data_upgrade_required',
        );
        self::assertSame($rule, $this->rule());
        self::assertSame('1', $s->version($event->id));
    }

    public function testAuthoredExceptionsNeedExplicitResolutionBeforeChangingFixedTime(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule['id'],
            'original_key' => 'unit',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:invented:future-override:99","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $before = $s->connection->fetchAllAssociative('SELECT * FROM occurrence_override');
        $this->denied(
            fn() => $this->edits->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-03'),
                    series: Identity::fromBytes($rule['public_uuid']),
                ),
            ),
            'time.authored_exceptions_require_resolution',
        );
        $unchanged = $this->edits->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-01'),
                series: Identity::fromBytes(
                    $rule['public_uuid'],
                ),
            ),
        );
        self::assertSame('1', $unchanged->version);
        self::assertSame($rule, $this->rule());
        self::assertSame($before, $s->connection->fetchAllAssociative('SELECT * FROM occurrence_override'));
        self::assertSame('1', $s->version($event->id));
    }

    public function testLateRevisionFailureRollsBackTimeVersionAndCacheInvalidation(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $rule = $this->rule();
        $this->seedCache($event->id, $rule);
        $cache = $s->connection->fetchAllAssociative('SELECT * FROM cache_occurrence');
        $coverage = $s->connection->fetchAllAssociative('SELECT * FROM cache_evaluation_coverage');
        $s->connection->executeStatement(
            "CREATE TRIGGER invented_editor_revision_failure BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented editor revision failure'; END IF; END",
        );
        try {
            $this->edits->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-04'),
                    series: Identity::fromBytes($rule['public_uuid']),
                ),
            );
            self::fail('Expected synthetic final revision failure.');
        } catch (DriverException) {
            self::assertSame($rule, $this->rule());
            self::assertSame($cache, $s->connection->fetchAllAssociative('SELECT * FROM cache_occurrence'));
            self::assertSame($coverage, $s->connection->fetchAllAssociative('SELECT * FROM cache_evaluation_coverage'));
            self::assertSame('1', $s->version($event->id));
        }
    }

    public function testConcurrentTimeWritesHaveOneWinnerAndOneVersionConflict(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $series = Identity::fromBytes($this->rule()['public_uuid']);
        $logger = $this->logs;
        $s->connection->close();
        $workers = [];
        foreach (['2026-11-03', '2026-11-04'] as $date) {
            $workers[] = static function () use ($s, $event, $series, $date, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    return InjectedServices::make(PublicationEdits::class, [$connection, $s->accounts->clock, $s->types],
                    )->update(
                        $s->owner,
                        $event->id,
                        '1',
                        EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date($date), series: $series),
                    )->version;
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        }
        $results = ParallelWorkers::run($workers);
        sort($results);
        self::assertSame(['2', 'write.precondition_failed'], $results);
        $connection = SyntheticDatabase::connect(operationLogger: $logger);
        self::assertSame('2', (string) $connection->fetchOne('SELECT version FROM time_rule'));
        self::assertCount(1, $this->events());
        self::assertContains($connection->fetchOne('SELECT start_date FROM time_rule'), ['2026-11-03', '2026-11-04']);
        $connection->close();
    }

    public function testRecurringPromotionPagesAndDeduplicatesWithoutChangingFirstSelection(): void
    {
        $s = $this->scenario;
        $factory = new CoreServices($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $calendar = $s->calendar();
        $event = $s->event();
        $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1');
        $view = $api->find($s->owner, $event->id);
        self::assertNotNull($view);
        $series = Identity::fromString((string) $view->rules[0]['id']);
        $target = SelectionTarget::occurrence($event->id, $series, 'unit');
        $factory->personalMarks()->set($s->owner, $target, 'like', true);
        $before = $s->connection->fetchAllAssociative('SELECT * FROM personal_selection');
        $changed = $api->entries->update(
            $s->owner,
            $event->id,
            $view->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-01')->repeating('WEEKLY', count: 3),
                series: $series,
            ),
        );
        self::assertSame($before, $s->connection->fetchAllAssociative('SELECT * FROM personal_selection'));
        self::assertSame('calendify.recurrence', $api->find($s->owner, $event->id)?->rules[0]['provider']);
        self::assertSame((string) $series, $api->find($s->owner, $event->id)?->rules[0]['id']);
        $key = str_repeat('synthetic-recurrence-key-', 2);
        foreach ([PaginationPolicy::LiveKeyset, PaginationPolicy::StrictRestart] as $policy) {
            $reader = $factory->collectionOccurrences($key, new ReadPolicy(pagination: $policy));
            $keys = [];
            $cursor = null;
            do {
                $page = $reader->read(
                    null,
                    $calendar->id,
                    new OccurrenceQuery('2026-11-01', '2026-11-17', pageSize: 1, after: $cursor),
                );
                foreach ($page->items as $item) {
                    $keys[] = $item->target->originalKey;
                }
                $cursor = $page->nextCursor;
            } while (null !== $cursor);
            self::assertSame(['unit', 'date:2026-11-08', 'date:2026-11-15'], $keys);
        }
        $personal = $factory
            ->personalStreamReader($key)->read($s->owner, new OccurrenceQuery('2026-11-01', '2026-11-17'));
        self::assertCount(3, $personal->items, 'A followed collection and exact first favorite must deduplicate.');
        self::assertCount(
            3,
            array_unique(array_map(static fn($item) => bin2hex($item->target->digest()), $personal->items)),
        );
        $s->connection->executeStatement('DELETE FROM cache_occurrence WHERE original_key=?', ['date:2026-11-08']);
        $rebuilt = $factory
            ->collectionOccurrences($key)->read(null, $calendar->id, new OccurrenceQuery('2026-11-01', '2026-11-17'));
        self::assertCount(
            3,
            $rebuilt->items,
            'Lost derived output must regenerate, not become an empty/short success.',
        );
        $this->denied(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                $view->version,
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 2),
                    series: $series,
                ),
            ),
            'write.precondition_failed',
        );
        $api->entries->update(
            $s->owner,
            $event->id,
            $changed->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 2),
                series: $series,
            ),
        );
        self::assertSame($before, $s->connection->fetchAllAssociative('SELECT * FROM personal_selection'));
        self::assertSame(['2026-11-01', '2026-11-02'],
            array_map(static fn($item) => $item->time->startDate,
                $factory
                    ->collectionOccurrences($key)->read(
                        null,
                        $calendar->id,
                        new OccurrenceQuery('2026-11-01', '2026-11-17'),
                    )->items));
    }

    public function testRecurrenceConfigurationControlsCreatesEditsAndMembershipWithoutRemovingStoredRules(): void
    {
        $s = $this->scenario;
        $factory = new CoreServices($s->connection, $s->accounts->clock);
        $draft = new PublicationDraft(
            $s->publisher,
            'calendify.event',
            'en',
            'Simple weekly event',
            'simple-weekly',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01')->repeating('WEEKLY', count: 3),
        );
        $event = $factory->resources()->entries->create($s->owner, $draft);
        $disabled = new CoreServices(
            $s->connection, $s->accounts->clock,
            configuration: new CoreConfiguration(recurrenceFrequencies: []),
        );
        $this->denied(fn() => $disabled->resources()->entries->create($s->owner, $draft),
            'time.recurrence_not_supported');
        self::assertSame([],
            $disabled
                ->editorialWorkspace()->creation(
                    $s->owner,
                    $s->publisher,
                    'calendify.event',
                )->recurrenceFrequencies['calendify.event']);
        self::assertSame([], $disabled->editorialWorkspace()->item($s->owner, $event->id)->recurrenceFrequencies);
        self::assertSame(
            'FREQ=WEEKLY;INTERVAL=1;COUNT=3',
            $disabled
                ->resources()->find(null, $event->id)?->rules[0]['rrule'],
        );
        $renamed = $disabled->resources()->entries->update(
            $s->owner,
            $event->id,
            $event->version,
            EntryPatch::in('en')->withTitle('Still editable text'),
        );
        self::assertSame('Still editable text', $disabled->resources()->find(null, $event->id)?->title);
        $restricted = new CoreServices(
            $s->connection, $s->accounts->clock,
            configuration: new CoreConfiguration(recurrenceFrequencies: ['WEEKLY'],
                recurrenceByType: ['calendify.calendar' => []]),
        );
        $calendar = $s->calendar();
        $this->denied(
            fn() => $restricted->resources()->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $calendar->version,
            ),
            'time.recurrence_not_supported',
        );
        self::assertSame($calendar->version, $s->version($calendar->id));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        $factory->resources()->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        self::assertSame([], $restricted->editorialWorkspace()->item($s->owner, $event->id)->recurrenceFrequencies);
        $series = Identity::fromString((string) $factory->resources()->find($s->owner, $event->id)?->rules[0]['id']);
        $this->denied(
            fn() => $restricted->resources()->entries->update(
                $s->owner,
                $event->id,
                $s->version($event->id),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-02')->repeating('WEEKLY', count: 2),
                    series: $series,
                ),
            ),
            'time.recurrence_not_supported',
        );
        self::assertSame($renamed->version, $s->version($event->id));
        self::assertCount(
            3,
            $disabled
                ->collectionOccurrences(str_repeat('synthetic-recurrence-key-', 2))->read(
                    null,
                    $calendar->id,
                    new OccurrenceQuery('2026-11-01', '2026-11-17'),
                )->items,
        );
        $missing = new CoreServices($s->connection, $s->accounts->clock, rules: [new FixedRuleProvider()]);
        $this->denied(fn() => $missing->resources()->entries->create($s->owner, $draft),
            'time.recurrence_not_supported',
        );
    }

    public function testRecurringPrivateOutputAndUnsupportedEditStateStayProtected(): void
    {
        $s = $this->scenario;
        $factory = new CoreServices($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $event = $api->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Private recurrent event',
                'private-recurrent',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 3),
            ),
        );
        $calendar = $s->calendar();
        $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        $reader = $factory->collectionOccurrences(str_repeat('synthetic-recurrence-key-', 2));
        $query = new OccurrenceQuery('2026-11-01', '2026-11-05');
        self::assertCount(0, $reader->read(null, $calendar->id, $query)->items);
        self::assertCount(3, $reader->read($s->owner, $calendar->id, $query)->items);
        $rule = $this->rule();
        $series = Identity::fromBytes($rule['public_uuid']);
        $s->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"urn:invented:future-recurrence:99","data":{}}'],
            ['id' => $rule['id']],
        );
        $unsupported = $this->rule();
        $this->denied(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                $s->version($event->id),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 4),
                    series: $series,
                ),
            ),
            'time.absolute_source_unsupported',
        );
        self::assertSame($unsupported, $this->rule());
        $s->connection->update('time_rule', ['parameters' => $rule['parameters']], ['id' => $rule['id']]);
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule['id'],
            'original_key' => 'unit',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:invented:future-override:99","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $before = $s->connection->fetchAllAssociative('SELECT * FROM occurrence_override');
        $this->denied(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                $s->version($event->id),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 4),
                    series: $series,
                ),
            ),
            'time.authored_exceptions_require_resolution',
        );
        self::assertSame($before, $s->connection->fetchAllAssociative('SELECT * FROM occurrence_override'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logDirectory = sys_get_temp_dir() . '/calendify-time-events-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        $this->logs = new JsonFileLogger($this->logDirectory);
        $this->scenario = new PublicationScenario($this->logs);
        $this->edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->logDirectory);
        }
    }
}
