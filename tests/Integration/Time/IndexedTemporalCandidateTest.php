<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Time;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Persistence\UnitCandidateQueries;
use Calendify\Core\Module\Calendar\Persistence\UnitPreparationQueries;
use Calendify\Core\Module\Calendar\Preparation\UnitAvailability;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/** Independent canonical responses, current authority and supported-write recovery for the prepared path. */
final class IndexedTemporalCandidateTest extends TestCase
{
    private PublicationScenario $s;
    private CoreServices $core;
    private Connection $connection;

    /** @return iterable<string,array{string,mixed}> */
    public static function candidatePublicationFaults(): iterable
    {
        yield 'old revision' => ['revision', '0'];
        yield 'old environment' => ['environment', 'stale-environment'];
        yield 'malformed provider list' => ['providers', 'calendify.fixed'];
        yield 'empty window' => ['date_until', '2026-11-01'];
    }

    /** @return iterable<string,array{string,bool}> */
    public static function missingPrefixRemainders(): iterable
    {
        foreach (['later', 'long', 'moved'] as $kind) {
            yield $kind . '-classification' => [$kind, true];
            yield $kind . '-no-metadata' => [$kind, false];
        }
    }

    /** @return iterable<string,array{bool}> */
    public static function liveTitleReaders(): iterable
    {
        yield 'calendar' => [false];
        yield 'personal' => [true];
    }

    /** @return iterable<string,array{string}> */
    public static function concurrentReadInputs(): iterable
    {
        foreach (['time', 'visibility'] as $field) {
            yield $field => [$field];
        }
    }

    public function testProviderChangesAndClassificationRefreshPreserveCurrentCompleteCandidates(): void
    {
        $root = $this->s->calendar('provider-roundtrip')->id;
        $entry = $this->s->event('provider-roundtrip-event')->id;
        $api = $this->core->resources();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        foreach (
            [
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 7),
                FixedTimeDefinition::date('2026-11-01'),
            ] as $time
        ) {
            $api->entries->update(
                $this->s->owner,
                $entry,
                $this->s->version($entry),
                EntryPatch::in('en')->withFixedTime($time, series: $this->series($entry)),
            );
            self::assertTrue($this->ready($root));
            $this->assertCalendar($root, $query);
            $this->connection->transactional(function () use ($root): void {
                $id = $this->s->internal($root);
                $classification = InjectedServices::make(CollectionClassification::class, [$this->connection])->read(
                    $id,
                    current: true,
                );
                InjectedServices::make(CollectionReadMetadata::class, [$this->connection])->publish(
                    $id,
                    $classification,
                    InjectedServices::make(ReadFreshness::class, [$this->connection])->forMaintenance(),
                );
            });
            self::assertTrue(
                $this->ready($root),
                'Publishing classification must preserve independent finite-window readiness.',
            );
            $this->assertCalendar($root, $query);
        }
    }

    private function prepare(Identity $root, OccurrenceQuery $query): void
    {
        self::assertTrue(
            $this->core
                ->preparationMaintenance()->execute(MaintenanceAction::Rebuild, $root, $query)['clean'],
        );
        self::assertTrue($this->ready($root));
    }

    private function ready(Identity $root): bool
    {
        $json = $this->s->connection->fetchOne(
            'SELECT metadata FROM cache_collection_read_metadata WHERE root_id=?',
            [$this->s->internal($root)],
        );
        $value = json_decode((string) $json, true, 16, \JSON_THROW_ON_ERROR);

        return (bool) ($value['candidate']['ready'] ?? false);
    }

    private function series(Identity $entry): Identity
    {
        return Identity::fromBytes(
            (string) $this->s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->s->internal($entry)],
            ),
        );
    }

    private function assertCalendar(Identity $root, OccurrenceQuery $query): void
    {
        $key = str_repeat('candidate-test-', 4);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        $actual = (new CoreServices($connection, $this->s->accounts->clock))->collectionOccurrences($key);
        $oracle = $this->core->collectionOccurrences($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        try {
            $this->compare(fn(OccurrenceQuery $q) => $actual->read(null, $root, $q),
                fn(OccurrenceQuery $q) => $oracle->read(null, $root, $q),
                $query);
            self::assertNotEmpty(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM cache_collection_order'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    private function compare(Closure $actual, Closure $oracle, OccurrenceQuery $query): void
    {
        $cursors = [null, null];
        $seen = [];
        do {
            $a = $actual(
                new OccurrenceQuery(
                    $query->dateFrom,
                    $query->dateUntil,
                    $query->timezone,
                    pageSize: $query->pageSize,
                    after: $cursors[0],
                    filters: $query->filters,
                    text: $query->text,
                    sort: $query->sort,
                ),
            );
            $b = $oracle(
                new OccurrenceQuery(
                    $query->dateFrom,
                    $query->dateUntil,
                    $query->timezone,
                    pageSize: $query->pageSize,
                    after: $cursors[1],
                    filters: $query->filters,
                    text: $query->text,
                    sort: $query->sort,
                ),
            );
            $encoder = new CalendarPageEncoder();
            self::assertSame(
                json_decode($encoder->encode($b), true, 32, \JSON_THROW_ON_ERROR)['items'],
                json_decode($encoder->encode($a), true, 32, \JSON_THROW_ON_ERROR)['items'],
            );
            self::assertSame($b->dayCounts, $a->dayCounts);
            self::assertSame($b->filterOptions, $a->filterOptions);
            self::assertSame(null === $b->nextCursor, null === $a->nextCursor);
            foreach ($a->items as $item) {
                self::assertArrayNotHasKey($item->target->key(), $seen);
                $seen[$item->target->key()] = true;
            }
            $cursors = [$a->nextCursor, $b->nextCursor];
        } while (null !== $cursors[0]);
    }

    #[DataProvider('candidatePublicationFaults')]
    public function testClassificationPublicationDoesNotPromoteInvalidCandidateHeaders(
        string $field,
        mixed $value,
    ): void {
        $root = $this->s->calendar('candidate-publication-fault')->id;
        $entry = $this->s->event('candidate-publication-fault-event')->id;
        $this->core->resources()->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
        $this->prepare($root, new OccurrenceQuery('2026-11-01', '2026-11-08'));
        $id = $this->s->internal($root);
        $document = json_decode(
            (string) $this->connection->fetchOne(
                'SELECT metadata FROM cache_collection_read_metadata WHERE root_id=?',
                [$id],
            ),
            true,
            16,
            \JSON_THROW_ON_ERROR,
        );
        $document['candidate'][$field] = $value;
        $this->connection->executeStatement(
            'UPDATE cache_collection_read_metadata SET metadata=? WHERE root_id=?',
            [json_encode($document, \JSON_THROW_ON_ERROR), $id],
        );
        $this->connection->transactional(function () use ($id, $document): void {
            $metadata = InjectedServices::make(CollectionReadMetadata::class, [$this->connection]);
            $state = InjectedServices::make(ReadFreshness::class, [$this->connection])->forMaintenance();
            $classification = InjectedServices::make(CollectionClassification::class, [$this->connection])->read(
                $id,
                current: true,
            );
            self::assertSame($classification, $metadata->publish($id, $classification, $state));
            self::assertSame(
                $classification,
                $metadata->load($id, $state),
                'Source classification and its combined seal are independently clean.',
            );
            $stored = json_decode(
                (string) $this->connection->fetchOne(
                    'SELECT metadata FROM cache_collection_read_metadata WHERE root_id=?',
                    [$id],
                ),
                true,
                16,
                \JSON_THROW_ON_ERROR,
            );
            self::assertFalse($stored['candidate']['ready']);
            self::assertSame('source_or_environment_changed', $stored['candidate']['reason']);
            unset($stored['candidate']['ready'], $stored['candidate']['reason'], $document['candidate']['ready']);
            self::assertSame(
                $document['candidate'],
                $stored['candidate'],
                'Keep the unavailable header and window for diagnosis/recovery.',
            );
        });
    }

    public function testNativePlanningHintsPreserveSharedMembersTiesAndManagedTimeEdit(): void
    {
        $api = $this->core->resources();
        $left = $this->s->calendar('native-left')->id;
        $right = $this->s->calendar('native-right')->id;
        $roots = [$this->s->internal($left), $this->s->internal($right)];
        $events = [[], []];
        foreach ([false, true] as $zoned) {
            for ($index = 0; $index < 70; ++$index) {
                $label = ($zoned ? 'utc' : 'date') . '-' . $index;
                $time = $zoned ? FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC')
                    : FixedTimeDefinition::date('2026-11-01');
                $event = $api->entries->create(
                    $this->s->owner,
                    new PublicationDraft(
                        $this->s->publisher, 'calendify.event', 'en', 'Native ' . $label, 'native-' . $label,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                    ),
                )->id;
                foreach ([$left, $right] as $root) {
                    $api->collections->attach(
                        $this->s->owner,
                        Identity::create(),
                        new MembershipDraft($root, $event),
                        $this->s->version($root),
                    );
                }
                $events[(int) $zoned][] = $event;
            }
        }
        $offset = $this->s->event('native-offset')->id;
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($left, $offset),
            $this->s->version($left),
        );
        // An explicit placement, including zero, must not become a bare native unit.
        $this->connection->executeStatement(
            'UPDATE collection_item SET offset_days=0 WHERE collection_id=? AND child_id=?',
            [$roots[0], $this->s->internal($offset)],
        );
        $this->s->event('native-outside');
        $window = new ReadWindow(
            CivilDate::fromString('2026-11-01'), CivilDate::fromString('2026-11-03'),
            new DateTimeImmutable('2026-11-01T00:00:00Z'), new DateTimeImmutable('2026-11-03T00:00:00Z'),
        );
        $global = $this->nativeSelectionWithEstimate(0);
        $planned = $this->nativeSelectionWithEstimate(2_000_000);
        foreach ([false, true] as $zoned) {
            $first = $global->native($roots, $zoned, $window, null);
            self::assertCount(64, $first);
            self::assertSame($first, $planned->native($roots, $zoned, $window, null));
            $last = $first[array_key_last($first) ?? 0] ?? throw new LogicException('fixture.native_page_empty');
            $after = [(string) $last['sort_start'], (string) $last['sort_date'], (string) $last['target_key'], '0'];
            $next = $global->native($roots, $zoned, $window, $after);
            self::assertCount(6, $next);
            self::assertSame($next, $planned->native($roots, $zoned, $window, $after));
            $actual = array_column([...$first, ...$next], 'content_uuid');
            $expected = array_map(static fn(Identity $id): string => $id->bytes(), $events[(int) $zoned]);
            sort($actual, SORT_STRING);
            sort($expected, SORT_STRING);
            self::assertSame($expected, $actual);
        }
        $moved = $events[0][0];
        $api->entries->update(
            $this->s->owner,
            $moved,
            $this->s->version($moved),
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-02'), series: $this->series($moved)),
        );
        $first = $global->native($roots, false, $window, null);
        self::assertSame($first, $planned->native($roots, false, $window, null));
        $last = $first[array_key_last($first) ?? 0] ?? throw new LogicException('fixture.native_page_empty');
        $after = [(string) $last['sort_start'], (string) $last['sort_date'], (string) $last['target_key'], '0'];
        $next = $planned->native($roots, false, $window, $after);
        self::assertSame($global->native($roots, false, $window, $after), $next);
        $changed = array_values(
            array_filter($next, static fn(array $row): bool => $row['content_uuid'] === $moved->bytes()),
        );
        self::assertCount(1, $changed);
        self::assertSame('2026-11-02', $changed[0]['start_date']);
    }

    private function nativeSelectionWithEstimate(int $estimate): UnitCandidateQueries
    {
        // Only planning statistics vary; candidate SQL uses the real fixture connection.
        $connection = $this->createStub(Connection::class);
        $connection
            ->method('fetchOne')->willReturnCallback(
                fn(string $query, array $params = [], array $types = []): mixed => str_contains(
                    $query,
                    'TABLE_ROWS FROM information_schema.TABLES',
                ) ? $estimate : $this->connection->fetchOne($query, $params, $types),
            );
        $connection->method('fetchAllAssociative')->willReturnCallback($this->connection->fetchAllAssociative(...));

        return new UnitCandidateQueries($connection);
    }

    public function testLargePersonalPagesRefillIgnoredPrefixesAndReauthorizeContinuation(): void
    {
        $root = $this->s->calendar('large-refill')->id;
        $api = $this->core->resources();
        for ($index = 0; $index < 150; ++$index) {
            $event = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.event',
                    'en',
                    'Refill ' . $index,
                    'large-refill-' . $index,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-01'),
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $event),
                $this->s->version($root),
            );
        }
        $actor = $this->s->accounts->active('RefillReader', 'refill-reader@example.invalid');
        $this->core->personalMarks()->set($actor, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100);
        $this->prepare($root, $query);
        $key = str_repeat('large-refill-', 4);
        $actual = $this->core->personalStreamReader($key);
        $oracle = $this->core->personalStreamReader($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        $read = fn(OccurrenceQuery $q) => $actual->read($actor, $q);
        $reference = fn(OccurrenceQuery $q) => $oracle->read($actor, $q);
        $this->compare($read, $reference, $query);
        $before = $read($query);
        $referenceBefore = $reference($query);
        self::assertNotNull($before->nextCursor);
        self::assertNotNull($referenceBefore->nextCursor);
        $referenceNext = $reference(
            new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100, after: $referenceBefore->nextCursor),
        );
        $all = [...$referenceBefore->items, ...$referenceNext->items];
        self::assertCount(150, $all);
        self::assertNull($referenceNext->nextCursor);
        foreach (\array_slice($all, 0, 130) as $item) {
            $this->core->personalMarks()->set($actor, $item->target, 'ignore', true);
        }
        $revoked = $all[149]->target->publication;
        $api->entries->update(
            $this->s->owner,
            $revoked,
            $this->s->version($revoked),
            EntryPatch::in('en')->withVisibility('private'),
        );
        foreach ([64, 100] as $size) {
            $sparse = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $size);
            $this->compare($read, $reference, $sparse);
            self::assertCount(
                19,
                $read($sparse)->items,
                'A full ignored candidate batch is not the end of the stream.',
            );
        }
        $after = $read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100, after: $before->nextCursor));
        $referenceAfter = $reference(
            new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100, after: $referenceBefore->nextCursor),
        );
        $encoder = new CalendarPageEncoder();
        self::assertCount(19, $after->items);
        self::assertSame(
            json_decode($encoder->encode($referenceAfter), true, flags: \JSON_THROW_ON_ERROR)['items'],
            json_decode($encoder->encode($after), true, flags: \JSON_THROW_ON_ERROR)['items'],
        );
        $this->core->personalMarks()->set($actor, $root, 'follow', false);
        foreach ($all as $item) {
            if ((string) $item->target->publication !== (string) $revoked) {
                $this->core->personalMarks()->set($actor, $item->target->publication, 'like', true);
            }
        }
        $this->compare($read, $reference, $query);
        self::assertCount(
            19,
            $read($query)->items,
            'Positive selections retain complete refill without a followed root.',
        );
    }

    public function testPreparedMixedCalendarMatchesCanonicalOverlapAndContinuationAfterTimeEdit(): void
    {
        $root = $this->s->calendar()->id;
        $api = $this->core->resources();
        $events = [];
        foreach (
            [
                FixedTimeDefinition::date('2026-10-29', '2026-11-03'),
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
                FixedTimeDefinition::zoned(
                    '2026-11-01T01:30:00',
                    '2026-11-01T03:30:00',
                    'America/New_York',
                    FoldPolicy::Earlier,
                ),
            ] as $index => $time
        ) {
            $event = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', 'Temporal ' . $index, 'temporal-' . $index,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $event),
                $this->s->version($root),
            );
            $events[] = $event;
        }
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        $this->assertCalendar($root, $query);
        $series = $this->series($events[0]);
        $api->entries->update(
            $this->s->owner,
            $events[0],
            $this->s->version($events[0]),
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-06'), series: $series),
        );
        $this->assertCalendar($root, $query);
        self::assertTrue($this->ready($root));
        $api->entries->update(
            $this->s->owner,
            $events[1],
            $this->s->version($events[1]),
            EntryPatch::in('en')->withVisibility('private'),
        );
        $this->assertCalendar($root, $query);
    }

    public function testPreparedRunsAndPublicMarksMatchCanonicalAndRefreshAfterRelativeEditAndNewStart(): void
    {
        $api = $this->core->resources();
        $root = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Programme', 'candidate-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        )->id;
        $entries = [];
        for ($index = 0; $index < 3; ++$index) {
            $entries[] = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.entry',
                    'en',
                    'Entry ' . $index,
                    'candidate-entry-' . $index,
                    '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                    'public',
                    'published',
                    RelativeTimeDefinition::date($index),
                    context: $root,
                    contextVersion: $this->s->version($root),
                ),
            )->id;
        }
        $run = Identity::create();
        $this->core->programmeRuns()->start($this->s->owner, $run, $root, '2026-11-01', 'Europe/Berlin');
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        self::assertSame(
            3,
            (int) $this->s->connection->fetchOne("SELECT COUNT(*) FROM cache_occurrence WHERE unit_kind='run'"),
        );
        $this->assertPersonal($query);
        $holder = DriverManager::getConnection($this->connection->getParams());
        $holder->beginTransaction();
        $holder->fetchOne('SELECT id FROM publication WHERE id=? FOR UPDATE', [$this->s->internal($entries[1])]);
        try {
            $api->entries->update(
                $this->s->owner,
                $entries[0],
                $this->s->version($entries[0]),
                EntryPatch::in('en')->withRelativeTime(
                    RelativeTimeDefinition::date(4),
                    series: $this->series(
                        $entries[0],
                    ),
                ),
            );
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        $this->assertPersonal($query);
        self::assertTrue($this->ready($root));
        $this->core->programmeRuns()->start($this->s->owner, Identity::create(), $root, '2026-11-02', 'UTC');
        $this->assertPersonal($query);
        self::assertSame(
            6,
            (int) $this->s->connection->fetchOne("SELECT COUNT(*) FROM cache_occurrence WHERE unit_kind='run'"),
        );
        $this->core->personalMarks()->set($this->s->owner, $entries[1], 'ignore', true);
        $this->assertPersonal($query);
        $this->core->programmeRuns()->end($this->s->owner, $run);
        $this->assertPersonal($query);
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $this->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        $this->assertPersonal($query);
    }

    private function assertPersonal(OccurrenceQuery $query): void
    {
        $key = str_repeat('candidate-test-', 4);
        $actual = $this->core->personalStreamReader($key);
        $oracle = $this->core->personalStreamReader($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        $this->compare(fn(OccurrenceQuery $q) => $actual->read($this->s->owner, $q),
            fn(OccurrenceQuery $q) => $oracle->read($this->s->owner, $q),
            $query);
    }

    public function testMissingRootMarkerCannotLeaveAnOldRunUnitUsableAfterSourceEdit(): void
    {
        $api = $this->core->resources();
        $root = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Programme', 'missing-marker-run',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        )->id;
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Entry',
                'missing-marker-relative',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(1),
                context: $root,
                contextVersion: $this->s->version($root),
            ),
        )->id;
        $this->core->programmeRuns()->start($this->s->owner, Identity::create(), $root, '2026-11-01', 'UTC');
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        $identity = RuleRegistry::builtins()
            ->preparationIdentity((new TimeDataVersion())->current());
        self::assertSame(
            $identity,
            $this->connection->fetchOne(
                "SELECT preparation_identity FROM cache_evaluation_coverage WHERE unit_kind='run'",
            ),
        );
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $api->entries->update(
            $this->s->owner,
            $entry,
            $this->s->version($entry),
            EntryPatch::in('en')->withRelativeTime(RelativeTimeDefinition::date(4), series: $this->series($entry)),
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run'"),
        );
        $this->assertPersonal($query);
        self::assertTrue(
            $this->ready($root),
            'Recovery publishes a new current run unit after fallback, never the invalidated old unit.',
        );
        self::assertSame(
            $identity,
            $this->connection->fetchOne(
                "SELECT preparation_identity FROM cache_evaluation_coverage WHERE unit_kind='run'",
            ),
        );
    }

    public function testMissingRootOrderingUsesCompleteUnitsAndRejectsTheirIncompatibleProducer(): void
    {
        $root = $this->s->calendar('unit-backed-personal')->id;
        $api = $this->core->resources();
        foreach (
            [
                FixedTimeDefinition::date('2026-10-29', '2026-11-03'),
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 4),
                FixedTimeDefinition::zoned('2026-11-02T23:30:00', '2026-11-03T00:30:00', 'Europe/Berlin'),
            ] as $index => $time
        ) {
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', 'Unit ' . $index, 'unit-personal-' . $index,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', 'Pacific/Apia', pageSize: 1);
        $this->prepare($root, $query);
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $this->connection->executeStatement('DELETE FROM cache_collection_order');
        $window = ViewerWindow::create(
            CivilDate::fromString($query->dateFrom),
            CivilDate::fromString($query->dateUntil),
            new DateTimeZone($query->timezone),
        )->evaluation;
        $availability = InjectedServices::make(UnitAvailability::class, [$this->connection, RuleRegistry::builtins()]);
        self::assertNotEmpty(
            $this->connection->transactional(
                fn(): array => $availability->available([$this->s->internal($root)], $window),
            ),
        );
        $this->assertPersonal($query);
        $incompatible = random_bytes(32);
        $this->connection->executeStatement(
            "UPDATE cache_evaluation_coverage SET preparation_identity=? WHERE unit_kind='series'",
            [$incompatible],
            [ParameterType::BINARY],
        );
        self::assertSame([],
            $this->connection->transactional(
                fn(): array => $availability->available([$this->s->internal($root)], $window),
            ));
        $this->assertPersonal($query);
        self::assertSame(
            $incompatible,
            $this->connection->fetchOne(
                "SELECT preparation_identity FROM cache_evaluation_coverage WHERE unit_kind='series' LIMIT 1",
            ),
        );
        self::assertTrue(
            $this->ready($root),
            'An active eligible root recovers ordering after the complete fallback read.',
        );
        self::assertGreaterThan(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_order'));
    }

    public function testMixedUnitAdmissionChecksSurvivingRootsBeforeUsingTheCommonUnitSelector(): void
    {
        $roots = [];
        $api = $this->core->resources();
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        foreach (['surviving', 'missing'] as $name) {
            $root = $this->s->calendar('mixed-unit-' . $name)->id;
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.event',
                    'en',
                    $name,
                    'mixed-unit-event-' . $name,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 2),
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
            $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
            $this->prepare($root, $query);
            $roots[$name] = [$root, $entry];
        }
        $incompatible = random_bytes(32);
        $this->connection->executeStatement(
            "UPDATE cache_evaluation_coverage SET preparation_identity=? WHERE unit_kind='series' AND unit_id=(SELECT id FROM time_rule WHERE content_id=?)",
            [$incompatible, $this->s->internal($roots['surviving'][1])],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        $this->connection->executeStatement(
            'DELETE FROM cache_collection_read_metadata WHERE root_id=?',
            [$this->s->internal($roots['missing'][0])],
        );
        $this->connection->executeStatement(
            'DELETE FROM cache_collection_order WHERE root_id=?',
            [$this->s->internal($roots['missing'][0])],
        );
        self::assertTrue($this->ready($roots['surviving'][0]));
        $this->assertPersonal($query);
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM cache_evaluation_coverage WHERE preparation_identity=?',
                [$incompatible],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata'));
        self::assertTrue($this->ready($roots['missing'][0]));
    }

    public function testFixedOnlyMissingFollowKeepsCurrentReadyRootsWithoutGlobalUnitProof(): void
    {
        $api = $this->core->resources();
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $roots = [];
        foreach (['fixed', 'recurring'] as $kind) {
            $root = $this->s->calendar('bounded-follow-' . $kind)->id;
            $time = FixedTimeDefinition::date('2026-11-02');
            if ('recurring' === $kind) {
                $time = $time->repeating('DAILY', count: 3);
            }
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', $kind, 'bounded-follow-event-' . $kind,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
            $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
            $this->prepare($root, $query);
            $roots[$kind] = $root;
        }
        $missing = $this->s->internal($roots['fixed']);
        $this->connection->executeStatement(
            "UPDATE cache_collection_read_metadata SET metadata=JSON_SET(metadata,'$.candidate.ready',FALSE) WHERE root_id=?",
            [$missing],
        );
        $this->connection->executeStatement('DELETE FROM cache_collection_order WHERE root_id=?', [$missing]);
        self::assertGreaterThan(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $key = str_repeat('bounded-follow-', 4);
            $actual = (new CoreServices($connection, $this->s->accounts->clock))->personalStreamReader($key);
            $oracle = $this->core->personalStreamReader($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
            $this->compare(fn(OccurrenceQuery $q) => $actual->read($this->s->owner, $q),
                fn(OccurrenceQuery $q) => $oracle->read($this->s->owner, $q),
                $query);
            self::assertSame([],
                array_filter($recording->statements, static fn(string $sql): bool => str_contains($sql, 'r.id NOT IN ('),
                ));
            self::assertTrue(
                $this->ready($roots['fixed']),
                'The missing root advances after fallback without a whole-scope proof on existing ready hits.',
            );
            self::assertTrue($this->ready($roots['recurring']));
        } finally {
            $connection->close();
        }
    }

    public function testMissingFactsUseTheInstalledRecurrenceContractBeforeScanningUnrelatedRules(): void
    {
        $api = $this->core->resources();
        $root = $this->s->calendar('recurrence-contract-bound')->id;
        foreach (
            [
                FixedTimeDefinition::date('2026-10-01', '2026-11-05'),
                FixedTimeDefinition::date('2026-10-02', '2026-11-05'),
                FixedTimeDefinition::date('2026-10-03', '2026-11-05'),
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
            ] as $index => $time
        ) {
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', 'Contract ' . $index, 'contract-bound-' . $index,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        foreach (['cache_collection_order', 'cache_evaluation_coverage', 'cache_occurrence'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
        $this->connection->executeStatement(
            "UPDATE cache_collection_read_metadata SET metadata=JSON_SET(metadata,'$.candidate.ready',FALSE)",
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $actual = (new CoreServices($connection, $this->s->accounts->clock))->personalStreamReader(
                str_repeat('recurrence-contract-', 3),
            );
            self::assertCount(2, $actual->read($this->s->owner, $query)->items);
            self::assertSame([],
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, ') remaining STRAIGHT_JOIN collection_item'),
                ));
            $this->assertPersonal($query);
        } finally {
            $connection->close();
        }
    }

    public function testMissingRelativeFactsUseTheCurrentRunAnchorBeforeScanningUnrelatedRules(): void
    {
        $api = $this->core->resources();
        $root = $this->s->calendar('relative-anchor-bound')->id;
        foreach (range(1, 3) as $day) {
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.event',
                    'en',
                    'Long prefix ' . $day,
                    'relative-bound-' . $day,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-10-0' . $day, '2026-11-05'),
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Bounded programme', 'relative-bound-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        )->id;
        $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Relative bound',
                'relative-bound-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(0),
                context: $programme,
                contextVersion: $this->s->version($programme),
            ),
        );
        $this->core
            ->programmeRuns()->start(
                $this->s->owner,
                Identity::create(),
                $programme,
                '2026-11-01',
                'Pacific/Kiritimati',
            );
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', 'Pacific/Pago_Pago', pageSize: 2);
        foreach ([$root, $programme] as $source) {
            $this->prepare($source, $query);
        }
        foreach (['cache_collection_order', 'cache_evaluation_coverage', 'cache_occurrence'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
        $this->connection->executeStatement(
            "UPDATE cache_collection_read_metadata SET metadata=JSON_SET(metadata,'$.candidate.ready',FALSE)",
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $actual = (new CoreServices($connection, $this->s->accounts->clock))->personalStreamReader(
                str_repeat('relative-bound-', 4),
            );
            self::assertCount(2, $actual->read($this->s->owner, $query)->items);
            self::assertSame([],
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'r.read_supported=0 AND NOT COALESCE'),
                ));
            $this->assertPersonal($query);
        } finally {
            $connection->close();
        }
    }

    public function testNativeUnitIgnoresCachedFactsFromAnIncompatibleProducer(): void
    {
        $root = $this->s->calendar('native-stale-unit')->id;
        $entry = $this->s->event('native-stale-event')->id;
        $api = $this->core->resources();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $window = ViewerWindow::create(
            CivilDate::fromString($query->dateFrom),
            CivilDate::fromString($query->dateUntil),
            new DateTimeZone($query->timezone),
        )->evaluation;
        $evaluator = new SeriesEvaluator(RuleRegistry::builtins());
        $definitions = InjectedServices::make(SeriesDefinitions::class, [$this->connection, $evaluator]);
        $cache = InjectedServices::make(OccurrenceCache::class, [$this->connection, $this->s->accounts->clock]);
        $transactions = InjectedServices::make(TransactionManager::class, [$this->connection]);
        $series = $this->series($entry);
        $captured = $transactions->read(fn() => $definitions->capture($this->s->owner, $entry, $series, $window));
        $slots = $evaluator->evaluate($captured->rule, $captured->exceptions, $window);
        $transactions->run(function () use ($definitions, $cache, $captured, $slots, $entry, $series, $window): void {
            $current = $definitions->capture($this->s->owner, $entry, $series, $window, true);
            $cache->replace($captured, $current, $slots);
        });
        $this->prepare($root, $query);
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $this->connection->executeStatement('DELETE FROM cache_collection_order');
        $incompatible = random_bytes(32);
        self::assertSame(
            1,
            $this->connection->executeStatement(
                "UPDATE cache_evaluation_coverage SET preparation_identity=? WHERE unit_kind='series'",
                [$incompatible],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(
            1,
            $this->connection->executeStatement(
                "UPDATE cache_occurrence SET start_date='2026-11-05',end_date='2026-11-06' WHERE unit_kind='series'",
            ),
        );
        $availability = InjectedServices::make(UnitAvailability::class, [$this->connection, RuleRegistry::builtins()]);
        self::assertNotEmpty(
            $transactions->read(fn(): array => $availability->available([$this->s->internal($root)], $window)),
            'Native facts remain usable without trusting the incompatible cached copy.',
        );
        $this->assertPersonal($query);
        self::assertSame(
            $incompatible,
            $this->connection->fetchOne(
                "SELECT preparation_identity FROM cache_evaluation_coverage WHERE unit_kind='series'",
            ),
        );
        self::assertSame(
            '2026-11-05',
            $this->connection->fetchOne("SELECT start_date FROM cache_occurrence WHERE unit_kind='series'"),
        );
    }

    public function testPositiveMarksDeduplicateFollowsAndCurrentPermissionsApplyBeforeTruncation(): void
    {
        $root = $this->s->calendar()->id;
        $api = $this->core->resources();
        for ($index = 0; $index < 4; ++$index) {
            $event = $this->s->event('selected-' . $index)->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $event),
                $this->s->version($root),
            );
            $this->core->personalMarks()->set($this->s->owner, SelectionTarget::publication($event), 'like', true);
        }
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        $this->assertPersonal($query);
        $this->core->personalMarks()->set($this->s->owner, $event, 'ignore', true);
        $this->assertPersonal($query);
        $api->entries->update(
            $this->s->owner,
            $event,
            $this->s->version($event),
            EntryPatch::in('en')->withState('draft'),
        );
        $this->assertPersonal($query);
    }

    public function testPreparedExceptionsAndCompleteWindowFavoriteFiltersRetainCanonicalItemsAndCounts(): void
    {
        $root = $this->s->calendar()->id;
        $api = $this->core->resources();
        $entries = [];
        foreach (['include', 'exclude', 'move'] as $index => $action) {
            $entry = $this->s->event('exception-' . $index)->id;
            $entries[] = $entry;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
            $rule = $this->connection->fetchOne(
                'SELECT id FROM time_rule WHERE content_id=?',
                [$this->s->internal($entry)],
            );
            $from = 'exclude' === $action ? null : ('include' === $action ? '2026-11-02' : '2026-11-04');
            $this->connection->insert('occurrence_override', [
                'public_uuid' => Identity::create()->bytes(),
                'rule_id' => $rule,
                'original_key' => 'include' === $action ? 'extra' : 'unit',
                'action' => $action,
                'replacement_shape' => null === $from ? null : 'date',
                'start_date' => $from,
                'end_date' => null === $from ? null : ('include' === $action ? '2026-11-03' : '2026-11-05'),
                'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
            ], ['public_uuid' => ParameterType::BINARY]);
        }
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $this->prepare($root, $query);
        $this->assertCalendar($root, $query);
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $this->assertPersonal($query);
        $window = ViewerWindow::create(
            CivilDate::fromString($query->dateFrom),
            CivilDate::fromString($query->dateUntil),
            new DateTimeZone($query->timezone),
        )->evaluation;
        $identity = RuleRegistry::builtins()->preparationIdentity((new TimeDataVersion())->current());
        $units = new UnitPreparationQueries($this->connection);
        self::assertSame([], $units->missingSeries([$this->s->internal($root)], $window, $identity));
        $this->connection->executeStatement(
            "UPDATE cache_evaluation_coverage SET preparation_identity=NULL WHERE unit_kind='series'",
        );
        self::assertSame([$this->s->internal($root)],
            $units->missingSeries([$this->s->internal($root)], $window, $identity));
        $this->assertPersonal($query);
        $this->core->personalMarks()->set($this->s->owner, $entries[0], 'like', true);
        $filtered = $query->withFilters(new OccurrenceFilters(favoritesOnly: true, options: true, dayCounts: true));
        $key = str_repeat('filter-test-', 4);
        $actual = $this->core->collectionOccurrences($key);
        $oracle = $this->core->collectionOccurrences($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        $this->compare(fn(OccurrenceQuery $q) => $actual->read($this->s->owner, $root, $q),
            fn(OccurrenceQuery $q) => $oracle->read($this->s->owner, $root, $q),
            $filtered);
        $page = $actual->read($this->s->owner, $root, $filtered);
        self::assertNotNull($page->dayCounts);
        self::assertSame(2, array_sum(array_column($page->dayCounts, 'count')));
    }

    public function testRebuildingSharedSeriesReattachesOtherRootsAndNarrowerCoverageInvalidatesThem(): void
    {
        $left = $this->s->calendar('shared-left')->id;
        $right = $this->s->calendar('shared-right')->id;
        $api = $this->core->resources();
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Shared recurrence',
                'shared-recurrence',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
            ),
        )->id;
        foreach ([$left, $right] as $root) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $wide = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $narrow = new OccurrenceQuery('2026-11-03', '2026-11-06', pageSize: 2);
        $this->prepare($left, $wide);
        $this->prepare($right, $wide);
        self::assertTrue($this->ready($left));
        $this->assertCalendar($left, $wide);
        $this->prepare($right, $narrow);
        self::assertFalse($this->ready($left), 'A narrower shared unit must not certify the former wider ordering.');
        self::assertCount(
            5,
            $this->core
                ->collectionOccurrences(str_repeat('shared-cold-', 4))->read(
                    null,
                    $left,
                    new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100),
                )->items,
        );
        $this->prepare($left, $wide);
        $this->assertCalendar($left, $wide);
        $this->assertCalendar($right, $narrow);
    }

    public function testPreparedViewerOrderingPreservesSkippedCivilDateAndUtcTies(): void
    {
        $root = $this->s->calendar()->id;
        $api = $this->core->resources();
        foreach (
            [
                FixedTimeDefinition::date('2011-12-29'),
                FixedTimeDefinition::date('2011-12-30'),
                FixedTimeDefinition::date('2011-12-31'),
                FixedTimeDefinition::zoned('2011-12-30T10:00:00', null, 'UTC'),
            ] as $index => $time
        ) {
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', 'Civil ' . $index, 'civil-' . $index,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                ),
            )->id;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $query = new OccurrenceQuery('2011-12-29', '2012-01-02', 'Pacific/Apia', pageSize: 1);
        $this->prepare($root, $query);
        $this->assertCalendar($root, $query);
    }

    public function testCacheLossIsRebuiltBehindTheExistingScopeBarrierAndLateCacheFailureRollsBack(): void
    {
        $root = $this->s->calendar()->id;
        $entry = $this->s->event()->id;
        $api = $this->core->resources();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $this->prepare($root, $query);
        $version = $this->s->version($entry);
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_order_failure BEFORE INSERT ON cache_collection_order FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.order_unavailable'",
        );
        try {
            $api->entries->update(
                $this->s->owner,
                $entry,
                $version,
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-04'),
                    series: $this->series(
                        $entry,
                    ),
                ),
            );
            self::fail('A failed cache publication must roll the source transaction back.');
        } catch (DriverException) {
            self::assertSame($version, $this->s->version($entry));
            self::assertTrue($this->ready($root));
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_order_failure');
        }
        $this->assertCalendar($root, $query);
        $maintenance = $this->core->preparationMaintenance();
        $maintenance->begin($root);
        $this->connection->executeStatement(
            'DELETE FROM cache_collection_order WHERE root_id=?',
            [$this->s->internal($root)],
        );
        try {
            $this->core->collectionOccurrences(str_repeat('cache-loss-', 4))->read(null, $root, $query);
            self::fail('A scope under recovery cannot publish an incomplete successful page.');
        } catch (DomainException $failure) {
            self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
        }
        $maintenance->execute(MaintenanceAction::Rebuild, $root, $query);
        $this->assertCalendar($root, $query);
    }

    public function testUnavailablePersonalSourcesMatchCanonicalWithPartialAndAbsentPreparation(): void
    {
        $api = $this->core->resources();
        $roots = [$this->s->calendar('missing-left')->id, $this->s->calendar('missing-right')->id];
        foreach ($roots as $index => $root) {
            $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
            foreach (
                [
                    FixedTimeDefinition::date('2026-10-30', '2026-11-03'),
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
                ] as $number => $time
            ) {
                $entry = $api->entries->create(
                    $this->s->owner,
                    new PublicationDraft(
                        $this->s->publisher,
                        'calendify.event',
                        'en',
                        'Unavailable ' . $index . ' ' . $number,
                        'unavailable-' . $index . '-' . $number,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'public',
                        'published',
                        $time,
                    ),
                )->id;
                $api->collections->attach(
                    $this->s->owner,
                    Identity::create(),
                    new MembershipDraft($root, $entry),
                    $this->s->version($root),
                );
                $this->core->personalMarks()->set($this->s->owner, $entry, 'like', true);
            }
        }
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        foreach ($roots as $root) {
            $this->prepare($root, $query);
        }
        $this->connection->executeStatement(
            'DELETE FROM cache_collection_read_metadata WHERE root_id=?',
            [$this->s->internal($roots[0])],
        );
        $this->assertPersonal($query);
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $this->assertPersonal($query);
        $this->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        $this->connection->executeStatement('DELETE FROM cache_collection_order');
        $this->assertPersonal($query);
    }

    #[DataProvider('missingPrefixRemainders')]
    public function testMissingFactsPrefixRetainsCompleteRemainders(string $remainder, bool $keepClassification): void
    {
        $api = $this->core->resources();
        $root = $this->s->calendar('prefix-remainder')->id;
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $times = [
            FixedTimeDefinition::date('2026-10-01', '2026-11-05'),
            FixedTimeDefinition::date('2026-10-02', '2026-11-05'),
            FixedTimeDefinition::date('2026-10-03', '2026-11-05'),
            'long' === $remainder ? FixedTimeDefinition::date('2026-09-01', '2026-11-01')->repeating('WEEKLY', count: 3)
                : FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
        ];
        $entries = [];
        foreach ($times as $index => $time) {
            $entry = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.event',
                    'en',
                    'Prefix ' . $index,
                    'prefix-remainder-' . $index,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    $time,
                ),
            )->id;
            $entries[] = $entry;
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        if ('moved' === $remainder) {
            $this->connection->insert('occurrence_override', [
                'public_uuid' => Identity::create()->bytes(),
                'rule_id' => $this->connection->fetchOne(
                    'SELECT id FROM time_rule WHERE content_id=?',
                    [$this->s->internal($entries[3])],
                ),
                'original_key' => 'unit',
                'action' => 'move',
                'replacement_shape' => 'date',
                'start_date' => '2026-09-01',
                'end_date' => '2026-11-05',
                'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
            ], ['public_uuid' => ParameterType::BINARY]);
        }
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.programme',
                'en',
                'Prefix programme',
                'prefix-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}',
                'public',
                'published',
            ),
        )->id;
        $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Relative remainder',
                'prefix-relative',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(1),
                context: $programme,
                contextVersion: $this->s->version($programme),
            ),
        );
        $this->core
            ->programmeRuns()->start(
                $this->s->owner,
                Identity::create(),
                $programme,
                '2026-11-01',
                'Pacific/Kiritimati',
            );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', 'Pacific/Pago_Pago', pageSize: 2);
        $this->prepare($root, $query);
        $this->prepare($programme, $query);
        foreach (['cache_collection_order', 'cache_evaluation_coverage', 'cache_occurrence'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
        if ($keepClassification) {
            $this->connection->executeStatement(
                "UPDATE cache_collection_read_metadata SET metadata=JSON_SET(metadata,'$.candidate.ready',FALSE)",
            );
        } else {
            $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        }
        // Traverse every page: a correct initial native prefix cannot excuse a missing later remainder.
        $this->assertPersonal($query);
    }

    #[DataProvider('liveTitleReaders')]
    public function testPreparedReadCanDisplayAConcurrentTitleWithoutHoldingAReadTransaction(bool $personal): void
    {
        $root = $this->s->calendar('live-title')->id;
        $entry = $this->s->event('live-title-event')->id;
        $this->core->resources()->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        $edited = false;
        $gate = new InstallationQueryGate(function () use ($entry, &$edited): void {
            $this->core->resources()->entries->update(
                $this->s->owner,
                $entry,
                $this->s->version($entry),
                EntryPatch::in('en')->withTitle('Current displayed title'),
            );
            $edited = true;
        }, 'SELECT STRAIGHT_JOIN ordered.*');
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $services = new CoreServices($connection, $this->s->accounts->clock);
            $read = $personal
                ? fn() => $services->personalStreamReader(str_repeat('live-title-', 4))->read($this->s->owner, $query)
                : fn() => $services->collectionOccurrences(str_repeat('live-title-', 4))->read(null, $root, $query);
            $page = $read();
            self::assertTrue($edited);
            self::assertCount(1, $page->items);
            self::assertSame('Current displayed title', $page->items[0]->publication->title);
            self::assertFalse($connection->isTransactionActive());
            self::assertSame('Current displayed title', $read()->items[0]->publication->title);
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('concurrentReadInputs')]
    public function testPreparedPersonalReadUsesCommittedChangesWithoutRecapturingOwnerSources(string $field): void
    {
        $root = $this->s->calendar('live-conflict')->id;
        $entry = $this->s->event('live-conflict-event')->id;
        $api = $this->core->resources();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($root, $entry),
            $this->s->version($root),
        );
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($root, $query);
        $change = function (int $attempt) use ($field, $api, $entry): void {
            $patch = 'time' === $field
                ? EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-0' . ($attempt + 1)),
                    series: $this->series($entry),
                )
                : EntryPatch::in('en')->withVisibility(0 === $attempt % 2 ? 'public' : 'private');
            $api->entries->update($this->s->owner, $entry, $this->s->version($entry), $patch);
        };
        $gate = new class ($change) extends AbstractLogger {
            public int $snapshots = 0;
            public int $changes = 0;

            public function __construct(private readonly Closure $change) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $sql = $context['sql'] ?? '';
                if (!\is_string($sql)) {
                    return;
                }
                if (str_starts_with($sql, 'SELECT own.id subscription_key')) {
                    ++$this->snapshots;
                }
                if ($this->snapshots > 0 && 0 === $this->changes
                    && str_starts_with($sql, 'SELECT p.id,p.public_uuid,p.publisher_id,p.kind,p.type_key')) {
                    ($this->change)(++$this->changes);
                }
            }
        };
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $reader = (new CoreServices($connection, $this->s->accounts->clock))->personalStreamReader(
                str_repeat('live-conflict-', 4),
            );
            $page = $reader->read($this->s->owner, $query);
            self::assertCount(1, $page->items);
            self::assertSame('time' === $field ? '2026-11-02' : '2026-11-01', $page->items[0]->time->startDate);
            $encoder = new CalendarPageEncoder();
            $oracle = $this->core
                ->personalStreamReader(str_repeat('live-conflict-', 4), new ReadPolicy(FreshnessPolicy::VerifyOnRead))
                ->read($this->s->owner, $query);
            self::assertSame(
                json_decode($encoder->encode($oracle), true, 32, \JSON_THROW_ON_ERROR)['items'],
                json_decode($encoder->encode($page), true, 32, \JSON_THROW_ON_ERROR)['items'],
            );
            self::assertSame(1, $gate->snapshots);
            self::assertSame(1, $gate->changes);
            $next = $reader->read($this->s->owner, $query);
            self::assertSame('time' === $field ? '2026-11-02' : '2026-11-01', $next->items[0]->time->startDate);
            self::assertSame(
                json_decode($encoder->encode($oracle), true, 32, \JSON_THROW_ON_ERROR)['items'],
                json_decode($encoder->encode($next), true, 32, \JSON_THROW_ON_ERROR)['items'],
            );
            self::assertSame(2, $gate->snapshots);
            self::assertSame(1, $gate->changes);
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    public function testUnavailableNestedRunPreservesRepeatedPathsOffsetsAndExactIgnores(): void
    {
        $api = $this->core->resources();
        $roots = [];
        foreach (['outer', 'branch'] as $slug) {
            $roots[] = $api->collections->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.programme', 'en', $slug, 'missing-nested-' . $slug,
                    '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
                ),
            )->id;
        }
        [$outer, $branch] = $roots;
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Nested entry',
                'missing-nested-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(0),
                context: $branch,
                contextVersion: $this->s->version($branch),
            ),
        )->id;
        foreach ([2, 4] as $offset) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($outer, $branch, $offset, $offset),
                $this->s->version($outer),
            );
        }
        $this->core->programmeRuns()->start($this->s->owner, Identity::create(), $outer, '2026-11-01', 'Europe/Berlin');
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $this->connection->executeStatement('DELETE FROM cache_collection_read_metadata');
        $this->assertPersonal($query);
        $reader = $this->core->personalStreamReader(str_repeat('nested-loss-', 4));
        $first = $reader->read($this->s->owner, $query);
        self::assertSame((string) $entry, (string) $first->items[0]->target->publication);
        self::assertSame('2026-11-03', $first->items[0]->time->startDate);
        self::assertNotNull($first->nextCursor);
        $this->core->personalMarks()->set($this->s->owner, $first->items[0]->target, 'ignore', true);
        $this->assertPersonal($query);
        $remaining = $reader->read($this->s->owner, $query);
        self::assertSame('2026-11-05', $remaining->items[0]->time->startDate);
        self::assertNull($remaining->nextCursor);
    }

    public function testDateWritePublishesCurrentRevisionAfterCompetingVisibilityCommitsBeforeCapture(): void
    {
        $root = $this->s->calendar('current-publish')->id;
        $entries = [$this->s->event('current-publish-date')->id, $this->s->event('current-publish-visibility')->id];
        foreach ($entries as $entry) {
            $this->core->resources()->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $this->prepare($root, $query);
        $interleaved = false;
        $gate = new InstallationQueryGate(function () use ($entries, &$interleaved): void {
            $this->core->resources()->entries->update(
                $this->s->owner,
                $entries[1],
                $this->s->version($entries[1]),
                EntryPatch::in('en')->withVisibility('private'),
            );
            $interleaved = true;
        }, 'SELECT DISTINCT collection_id FROM collection_item WHERE child_id=? ORDER BY collection_id');
        $connection = SyntheticDatabase::connect(
            queryGate: $gate,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $api = (new CoreServices($connection, $this->s->accounts->clock))->resources();
            $api->entries->update(
                $this->s->owner,
                $entries[0],
                $this->s->version($entries[0]),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-04'),
                    series: $this->series(
                        $entries[0],
                    ),
                ),
            );
            self::assertTrue($interleaved);
            self::assertTrue($this->ready($root));
            $document = json_decode(
                (string) $this->connection->fetchOne(
                    'SELECT metadata FROM cache_collection_read_metadata WHERE root_id=?',
                    [$this->s->internal($root)],
                ),
                true,
                16,
                \JSON_THROW_ON_ERROR,
            );
            self::assertSame(
                (string) $this->connection->fetchOne(
                    'SELECT read_revision FROM collection WHERE id=?',
                    [$this->s->internal($root)],
                ),
                $document['candidate']['revision'],
            );
        } finally {
            $connection->close();
        }
        $this->assertCalendar($root, $query);
    }

    public function testWriteCannotCertifyUnrelatedOrderingAfterAStaleSourceRevision(): void
    {
        $root = $this->s->calendar('stale-write')->id;
        $entries = [$this->s->event('stale-write-one')->id, $this->s->event('stale-write-two')->id];
        $api = $this->core->resources();
        foreach ($entries as $entry) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $this->s->version($root),
            );
        }
        $this->core->personalMarks()->set($this->s->owner, $root, 'follow', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $this->prepare($root, $query);
        $this->connection->executeStatement(
            "UPDATE cache_collection_read_metadata SET metadata=JSON_SET(metadata,'$.candidate.revision','0') WHERE root_id=?",
            [$this->s->internal($root)],
        );
        $this->connection->executeStatement(
            'DELETE FROM cache_collection_order WHERE content_id=?',
            [$this->s->internal($entries[1])],
        );
        $api->entries->update(
            $this->s->owner,
            $entries[0],
            $this->s->version($entries[0]),
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-04'),
                series: $this->series(
                    $entries[0],
                ),
            ),
        );
        self::assertFalse(
            $this->ready($root),
            'Repairing one changed content must not certify unrelated unavailable ordering.',
        );
        $this->assertPersonal($query);
        self::assertSame(
            2,
            \count(
                $this->core
                    ->personalStreamReader(str_repeat('stale-write-', 4))->read(
                        $this->s->owner,
                        new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100),
                    )->items,
            ),
        );
    }

    public function testPreparedWriteDoesNotWaitForUnrelatedPreparationMetadata(): void
    {
        $api = $this->core->resources();
        $left = $this->s->calendar('metadata-left')->id;
        $right = $this->s->calendar('metadata-right')->id;
        $entry = $this->s->event('metadata-event')->id;
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($left, $entry),
            $this->s->version($left),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2);
        $this->prepare($left, $query);
        $this->prepare($right, $query);
        $holder = DriverManager::getConnection($this->connection->getParams());
        $holder->beginTransaction();
        $holder->fetchOne(
            'SELECT root_id FROM cache_collection_read_metadata WHERE root_id=? FOR UPDATE',
            [$this->s->internal($right)],
        );
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        try {
            $api->entries->update(
                $this->s->owner,
                $entry,
                $this->s->version($entry),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-04'),
                    series: $this->series(
                        $entry,
                    ),
                ),
            );
            self::assertTrue($this->ready($left));
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        self::assertTrue($this->ready($right));
        $this->assertCalendar($left, $query);
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->connection = SyntheticDatabase::withClassificationCache(
            $this->s->connection,
            ClassificationCacheMode::OnWrite,
        );
        $this->core = new CoreServices($this->connection, $this->s->accounts->clock);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $this->s->connection->close();
    }
}
