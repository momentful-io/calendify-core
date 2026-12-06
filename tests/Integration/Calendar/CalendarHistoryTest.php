<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\CollectionOccurrencesInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarHistoryTest extends TestCase
{
    private PublicationScenario $s;
    private Identity $calendar;
    private int $sequence = 0;

    /** @return iterable<string,array{ReadPolicy}> */
    public static function policies(): iterable
    {
        foreach (FreshnessPolicy::cases() as $freshness) {
            foreach (PaginationPolicy::cases() as $pagination) {
                yield $freshness->value . '/' . $pagination->value => [new ReadPolicy($freshness, $pagination)];
            }
        }
    }

    #[DataProvider('policies')]
    public function testContinuousHistoryAndReverseNavigationKeepExactOrderAndExcludeUnfinished(ReadPolicy $policy,
    ): void {
        $old = $this->event(FixedTimeDefinition::date('2019-01-01'));
        $day = $this->event(FixedTimeDefinition::date('2026-10-24'));
        $microOne = $this->event(
            FixedTimeDefinition::zoned('2026-10-24T12:00:00.000001', '2026-10-24T13:00:00', 'UTC'),
        );
        $microTwo = $this->event(
            FixedTimeDefinition::zoned('2026-10-24T12:00:00.000002', '2026-10-24T13:00:00', 'UTC'),
        );
        $endedNow = $this->event(FixedTimeDefinition::zoned('2026-10-25T11:00:00', '2026-10-25T12:00:00', 'UTC'));
        $this->event(FixedTimeDefinition::date('2026-10-24', '2026-10-26'));
        $this->event(FixedTimeDefinition::zoned('2026-10-25T11:00:00', '2026-10-25T13:00:00', 'UTC'));
        $this->event(FixedTimeDefinition::date('2018-01-01', unknownTime: true));
        $this->event(FixedTimeDefinition::zoned('2018-01-01T00:00:00', null, 'UTC'));
        $this->event(FixedTimeDefinition::date('2026-10-24'), 'private');
        $reader = $this->reader($policy);
        $first = $reader->history(null, $this->calendar, new OccurrenceHistoryQuery(pageSize: 2));
        self::assertSame(array_map(strval(...), [$endedNow, $microTwo]), $this->ids($first));
        self::assertNull($first->previousCursor);
        $second = $reader->history(
            null,
            $this->calendar,
            new OccurrenceHistoryQuery(pageSize: 2, asOf: $first->query->asOf, after: $first->nextCursor),
        );
        self::assertSame(array_map(strval(...), [$microOne, $day]), $this->ids($second));
        $third = $reader->history(
            null,
            $this->calendar,
            new OccurrenceHistoryQuery(pageSize: 2, asOf: $first->query->asOf, after: $second->nextCursor),
        );
        self::assertSame([(string) $old], $this->ids($third));
        self::assertNull($third->nextCursor);
        $back = $reader->history(
            null,
            $this->calendar,
            new OccurrenceHistoryQuery(pageSize: 2, asOf: $first->query->asOf, before: $third->previousCursor),
        );
        self::assertSame($this->ids($second), $this->ids($back));
        $backFirst = $reader->history(
            null,
            $this->calendar,
            new OccurrenceHistoryQuery(pageSize: 2, asOf: $first->query->asOf, before: $back->previousCursor),
        );
        self::assertSame($this->ids($first), $this->ids($backFirst));
        self::assertNull($backFirst->previousCursor);
        self::assertSame(['past', 'past'], array_column($first->items, 'temporalState'));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'));
    }

    private function event(FixedTimeDefinition $time, string $visibility = 'public'): Identity
    {
        $event = $this->s->publications->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Invented history event',
                'history-' . (++$this->sequence),
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                $visibility,
                'published',
                $time,
            ),
        )->id;
        $this->s->connection->insert('collection_item', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $this->s->internal($this->calendar),
            'child_id' => $this->s->internal($event),
            'position' => $this->sequence,
        ], ['public_uuid' => ParameterType::BINARY]);

        return $event;
    }

    private function reader(ReadPolicy $policy): CollectionOccurrencesInterface
    {
        return (new CoreFactory($this->s->connection, $this->s->accounts->clock))->collectionOccurrences(
            str_repeat('invented-history-cursor-', 3),
            $policy,
        );
    }

    /** @return list<string> */
    private function ids(CollectionHistoryPage $page): array
    {
        return array_map(static fn($item): string => (string) $item->target->publication, $page->items);
    }

    #[DataProvider('policies')]
    public function testFullIdentityTiesAcrossNativeBatchBoundaryAndSkippedCivilDate(ReadPolicy $policy): void
    {
        for ($i = 0; $i < 35; ++$i) {
            $this->event(FixedTimeDefinition::date('2011-12-30'));
        }
        $this->event(FixedTimeDefinition::date('2011-12-31'));
        $this->event(FixedTimeDefinition::zoned('2011-12-30T10:00:00', '2011-12-30T11:00:00', 'UTC'));
        $reader = $this->reader($policy);
        $whole = $reader->history(null, $this->calendar, new OccurrenceHistoryQuery('Pacific/Apia', pageSize: 100));
        self::assertCount(37, $whole->items);
        $seen = [];
        $cursor = null;
        do {
            $page = $reader->history(
                null,
                $this->calendar,
                new OccurrenceHistoryQuery('Pacific/Apia', pageSize: 7, asOf: $whole->query->asOf, after: $cursor),
            );
            array_push($seen, ...$this->ids($page));
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame($this->ids($whole), $seen);
        self::assertCount(37, array_unique($seen));
        self::assertSame('2011-12-31', $whole->items[0]->time->startDate ?? '2011-12-31');
        $digests = array_map(static fn($item): string => bin2hex($item->target->digest()),
            array_slice($whole->items, 2),
        );
        $sorted = $digests;
        rsort($sorted, SORT_STRING);
        self::assertSame($sorted, $digests);
    }

    #[DataProvider('policies')]
    public function testMovedIncludedExcludedAndDisplayOverridesUseExistingStableTargets(ReadPolicy $policy): void
    {
        $moved = $this->event(FixedTimeDefinition::date('2027-01-01'));
        $this->patch($moved, 'unit', 'move', '2026-10-24', '2026-10-25');
        $excluded = $this->event(FixedTimeDefinition::date('2026-10-24'));
        $this->patch($excluded, 'unit', 'exclude');
        $included = $this->event(FixedTimeDefinition::date('2027-01-01'));
        $this->patch($included, 'additional:one', 'include', '2020-01-01', '2020-01-02');
        $page = $this->reader($policy)->history(null, $this->calendar, new OccurrenceHistoryQuery());
        self::assertSame(array_map(strval(...), [$moved, $included]), $this->ids($page));
        self::assertSame(['unit', 'additional:one'],
            array_map(static fn($item): ?string => $item->target->originalKey, $page->items));
        self::assertSame('2026-10-24', $page->items[0]->time->startDate);
    }

    private function patch(
        Identity $event,
        string $key,
        string $action,
        ?string $start = null,
        ?string $until = null,
    ): void {
        $this->s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $this->s->connection->fetchOne(
                'SELECT id FROM time_rule WHERE content_id=?',
                [$this->s->internal($event)],
            ),
            'original_key' => $key,
            'action' => $action,
            'replacement_shape' => null === $start ? null : 'date',
            'start_date' => $start,
            'end_date' => $until,
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    #[DataProvider('policies')]
    public function testCursorRechecksCurrentRightsAndHonorsLiveVersusStrictSourcePolicy(ReadPolicy $policy): void
    {
        $first = $this->event(FixedTimeDefinition::date('2026-10-24'));
        $later = $this->event(FixedTimeDefinition::date('2020-01-01'));
        $reader = $this->reader($policy);
        $page = $reader->history(null, $this->calendar, new OccurrenceHistoryQuery(pageSize: 1));
        self::assertSame([(string) $first], $this->ids($page));
        $this->s->connection->executeStatement(
            "UPDATE publication SET visibility='private',access_version=access_version+1 WHERE id=?",
            [$this->s->internal($later)],
        );
        $query = new OccurrenceHistoryQuery(pageSize: 1, asOf: $page->query->asOf, after: $page->nextCursor);
        if (PaginationPolicy::StrictRestart === $policy->pagination) {
            $this->expectExceptionMessage('cursor.restart_required');
        }
        $next = $reader->history(null, $this->calendar, $query);
        self::assertSame([], $next->items);
    }

    #[DataProvider('policies')]
    public function testHiddenUnsupportedRuleDoesNotBreakOrChangePublicHistory(ReadPolicy $policy): void
    {
        $visible = $this->event(FixedTimeDefinition::date('2020-01-01'));
        $hidden = $this->event(FixedTimeDefinition::date('2020-01-01'), 'private');
        $this->s->connection->update(
            'time_rule',
            ['provider_key' => 'example.unavailable'],
            ['content_id' => $this->s->internal($hidden)],
        );
        $page = $this->reader($policy)->history(null, $this->calendar, new OccurrenceHistoryQuery());
        self::assertSame([(string) $visible], $this->ids($page));
        $this->expectExceptionMessage('time.provider_unavailable');
        $this->reader($policy)->history($this->s->owner, $this->calendar, new OccurrenceHistoryQuery());
    }

    public function testUnsupportedStoredRecurrenceFailsInsteadOfReturningIncompleteSuccess(): void
    {
        $event = $this->event(FixedTimeDefinition::date('2020-01-01'));
        $this->s->connection->update(
            'time_rule',
            [
                'provider_key' => 'calendify.recurrence',
                'parameters' => '{"schema":"urn:calendify:payload:time-recurrence:1","data":{}}',
                'rrule' => 'FREQ=DAILY;COUNT=3',
            ],
            ['content_id' => $this->s->internal($event)],
        );
        $this->expectExceptionMessage('time.history_capability_unavailable');
        $this->reader(new ReadPolicy())->history(null, $this->calendar, new OccurrenceHistoryQuery());
    }

    #[DataProvider('policies')]
    public function testMetadataSelectionPrecedesPagingAndChoicesOmitPrivateLanguages(ReadPolicy $policy): void
    {
        $newest = $this->event(FixedTimeDefinition::date('2026-10-24'));
        $other = $this->event(FixedTimeDefinition::date('2025-01-01'));
        $oldest = $this->event(FixedTimeDefinition::date('2019-01-01'));
        $hidden = $this->event(FixedTimeDefinition::date('2020-01-01'), 'private');
        foreach ([[$newest, 'de'], [$other, 'en'], [$oldest, 'de'], [$hidden, 'fr']] as [$event, $language]) {
            $this->s->connection->update('content', ['spoken_locale' => $language], ['id' => $this->s->internal($event)],
            );
        }
        $filters = new OccurrenceFilters(languages: ['de'], options: true);
        $reader = $this->reader($policy);
        $first = $reader->history(null, $this->calendar, new OccurrenceHistoryQuery(pageSize: 1, filters: $filters));
        self::assertSame([(string) $newest], $this->ids($first));
        self::assertSame(['de', 'en'], $first->filterOptions['languages']);
        $second = $reader->history(
            null,
            $this->calendar,
            new OccurrenceHistoryQuery(
                pageSize: 1,
                asOf: $first->query->asOf,
                after: $first->nextCursor,
                filters: $filters,
            ),
        );
        self::assertSame([(string) $oldest], $this->ids($second));
        self::assertNull($second->nextCursor);
    }

    #[DataProvider('policies')]
    public function testNestedDuplicateMembershipsKeepOneStableOccurrence(ReadPolicy $policy): void
    {
        $event = $this->event(FixedTimeDefinition::date('2019-01-01'));
        $nested = $this->s->calendar('nested-history')->id;
        foreach ([[$this->calendar, $nested], [$nested, $event]] as [$parent, $child]) {
            $this->s->connection->insert('collection_item', [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $this->s->internal($parent),
                'child_id' => $this->s->internal($child),
                'position' => ++$this->sequence,
            ], ['public_uuid' => ParameterType::BINARY]);
        }
        $page = $this->reader($policy)->history(null, $this->calendar, new OccurrenceHistoryQuery());
        self::assertSame([(string) $event], $this->ids($page));
        self::assertSame('unit', $page->items[0]->target->originalKey);
    }

    #[DataProvider('policies')]
    public function testHiddenRuleChangesDoNotInvalidateAnAuthorizedHistoryCursor(ReadPolicy $policy): void
    {
        $this->event(FixedTimeDefinition::date('2026-10-24'));
        $older = $this->event(FixedTimeDefinition::date('2019-01-01'));
        $hidden = $this->event(FixedTimeDefinition::date('2020-01-01'), 'private');
        $reader = $this->reader($policy);
        $first = $reader->history(null, $this->calendar, new OccurrenceHistoryQuery(pageSize: 1));
        $this->s->connection->update(
            'time_rule',
            ['provider_key' => 'example.unavailable'],
            ['content_id' => $this->s->internal($hidden)],
        );
        $second = $reader->history(
            null,
            $this->calendar,
            new OccurrenceHistoryQuery(pageSize: 1, asOf: $first->query->asOf, after: $first->nextCursor),
        );
        self::assertSame([(string) $older], $this->ids($second));
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->calendar = $this->s->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
