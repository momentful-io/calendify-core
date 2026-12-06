<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ExportPolicy;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Exception\ExportLimitExceeded;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Tests\Fixtures\Calendar\RecordingExportFormatter;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Time\CountingRecurrenceProvider;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ExportPolicyIntegrationTest extends TestCase
{
    private PublicationScenario $s;

    public function testAdditionalFormatFallbackRefusesBeforeFormattingAndHonorsExplicitUnlimitedOverride(): void
    {
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $calendar = $this->s->calendar();
        foreach (['additional-one', 'additional-two'] as $slug) {
            $event = $this->s->event($slug);
            $factory->resources()->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $this->s->version($calendar->id),
            );
        }
        $formatter = new class implements PublicationFormatter {
            public int $calls = 0;

            public function formats(): array
            {
                return ['example.csv' => 'text/csv'];
            }

            public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
            {
                ++$this->calls;

                return new FormattedPublication(
                    'complete', 'text/csv', 'csv',
                    $snapshot->dateFrom, $snapshot->dateUntil, \count($snapshot->events),
                );
            }
        };
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08');
        try {
            $factory
                ->publicationExports($formatter, exportPolicy: new ExportPolicy(additionalFormatItems: 1))
                ->exportCollection(null, $calendar->id, $query, 'example.csv');
            self::fail('The entire additional-format export must refuse before any formatting.');
        } catch (ExportLimitExceeded $failure) {
            self::assertSame(1, $failure->limit);
            self::assertSame('export.limit_exceeded', $failure->detailCode());
            self::assertSame(0, $formatter->calls);
        }
        foreach (
            [
                new ExportPolicy(additionalFormatItems: 2),
                new ExportPolicy(['example.csv' => ['default' => null]], additionalFormatItems: 1),
                new ExportPolicy(['example.csv' => ['calendify.calendar' => 2]], additionalFormatItems: 1),
            ] as $policy
        ) {
            self::assertSame(
                2,
                $factory
                    ->publicationExports($formatter, exportPolicy: $policy)
                    ->exportCollection(null, $calendar->id, $query, 'example.csv')->eventCount,
            );
            self::assertFalse($this->s->connection->isTransactionActive());
        }
        self::assertSame(3, $formatter->calls);
    }

    public function testHistoricalSchedulesAndLongPersonalProgrammesUseCompleteScopesAndOperatorOverrides(): void
    {
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $event = $this->s->event();
        $schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Historical schedule',
                'historical-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: $this->s->version($event->id),
            ),
        );
        foreach (['2005-02-03', '2006-07-01'] as $n => $date) {
            $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.session',
                    'en',
                    'Historical session ' . $n,
                    'historical-session-' . $n,
                    '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::zoned($date . 'T10:00:00', $date . 'T11:00:00', 'UTC'),
                    context: $schedule->id,
                    contextVersion: $this->s->version($schedule->id),
                ),
            );
        }
        $formatter = $this->formatter();
        foreach ([new ReadPolicy(), new ReadPolicy(FreshnessPolicy::VerifyOnRead)] as $freshness) {
            $exports = $factory->publicationExports($formatter, $freshness);
            foreach (['ics', 'rss', 'atom'] as $format) {
                $output = $exports->exportCollection(
                    null,
                    $schedule->id,
                    OccurrenceQuery::forExport($this->s->accounts->clock->now()),
                    $format,
                );
                self::assertSame(['2005-02-03', '2006-07-02', 2],
                    [$output->dateFrom, $output->dateUntil, $output->eventCount]);
            }
        }
        $limited = $factory->publicationExports(
            $formatter,
            exportPolicy: new ExportPolicy(
                ['ics' => ['calendify.schedule' => 1]],
            ),
        );
        $before = \count($formatter->transactions);
        try {
            $limited->exportCollection(
                null,
                $schedule->id,
                OccurrenceQuery::forSourceExport($this->s->accounts->clock->now()),
                'ics',
            );
            self::fail('A complete ICS scope must refuse excess.');
        } catch (ExportLimitExceeded $failure) {
            self::assertSame(1, $failure->limit);
            self::assertCount($before, $formatter->transactions);
        }
        $unlimited = $factory->publicationExports(
            $formatter,
            exportPolicy: new ExportPolicy(
                ['ics' => ['default' => 1, 'calendify.schedule' => null]],
            ),
        );
        self::assertSame(
            2,
            $unlimited->exportCollection(
                null,
                $schedule->id,
                OccurrenceQuery::forSourceExport($this->s->accounts->clock->now()),
                'ics',
            )->eventCount,
        );
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Long programme', 'long-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        foreach ([0, 500] as $day) {
            $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.entry',
                    'en',
                    'Programme day ' . $day,
                    'programme-day-' . $day,
                    '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                    'public',
                    'published',
                    RelativeTimeDefinition::date($day),
                    context: $programme->id,
                    contextVersion: $this->s->version($programme->id),
                ),
            );
        }
        $run = Identity::create();
        $factory->programmeRuns()->start($this->s->owner, $run, $programme->id, '2005-02-03', 'Pacific/Honolulu');
        foreach ([new ReadPolicy(), new ReadPolicy(FreshnessPolicy::VerifyOnRead)] as $freshness) {
            $output = $factory->publicationExports($formatter, $freshness)->exportProgrammeRun(
                $this->s->owner,
                $run,
                OccurrenceQuery::forSourceExport($this->s->accounts->clock->now(), 'Pacific/Auckland'),
                'ics',
            );
            self::assertSame(2, $output->eventCount);
            self::assertSame('2005-02-03', $output->dateFrom);
            self::assertStringContainsString('Programme day 500', $output->body);
            $selected = $factory->publicationExports($formatter, $freshness)->exportProgrammeRun(
                $this->s->owner,
                $run,
                new OccurrenceQuery(
                    '2026-01-01',
                    '2026-01-02',
                    'Pacific/Auckland',
                    collectionWindow: true,
                    text: 'Programme day 500',
                ),
                'ics',
            );
            self::assertSame(1, $selected->eventCount);
            self::assertStringContainsString('Programme day 500', $selected->body);
            self::assertStringNotContainsString('Programme day 0', $selected->body);
        }
        self::assertSame([false], array_values(array_unique($formatter->transactions)));
    }

    private function formatter(): RecordingExportFormatter
    {
        return new RecordingExportFormatter(
            $this->s->connection,
            CoreServices::publicationFormatter(
                static fn(Identity $id, string $kind): string => 'https://calendar.example.invalid/' . $kind . '/' . $id,
            ),
        );
    }

    public function testCompleteProgrammeExportsIncludeMovedAndIncludedTimesBeforeTheRunAnchor(): void
    {
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Earlier programme', 'earlier-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Moved programme entry',
                'earlier-programme-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(0),
                context: $programme->id,
                contextVersion: $this->s->version($programme->id),
            ),
        );
        $rule = $this->s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->s->internal($entry->id)],
        );
        foreach (
            [
                ['unit', 'move', 'date', '2005-01-01', '2005-01-02', null],
                ['extra', 'include', 'zoned', null, null, '2004-12-31 23:30:00.000000'],
            ] as [$key, $action, $shape, $from, $until, $utc]
        ) {
            $this->s->connection->insert('occurrence_override', [
                'public_uuid' => Identity::create()->bytes(),
                'rule_id' => $rule,
                'original_key' => $key,
                'action' => $action,
                'replacement_shape' => $shape,
                'start_date' => $from,
                'end_date' => $until,
                'start_utc' => $utc,
                'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
            ], ['public_uuid' => ParameterType::BINARY]);
        }
        $run = Identity::create();
        $factory->programmeRuns()->start($this->s->owner, $run, $programme->id, '2005-02-03', 'Pacific/Honolulu');
        $formatter = $this->formatter();
        $expectedUids = null;
        foreach ([new ReadPolicy(), new ReadPolicy(FreshnessPolicy::VerifyOnRead)] as $freshness) {
            foreach (['Pacific/Auckland', 'Pacific/Honolulu'] as $timezone) {
                $output = $factory
                    ->publicationExports($formatter, $freshness)->exportProgrammeRun(
                        $this->s->owner,
                        $run,
                        OccurrenceQuery::forSourceExport($this->s->accounts->clock->now(), $timezone),
                        'ics',
                    );
                self::assertSame(2, $output->eventCount);
                self::assertNotNull($formatter->snapshot);
                $uids = array_map(static fn($event): string => $event->uid, $formatter->snapshot->events);
                sort($uids);
                self::assertCount(2, array_unique($uids));
                $expectedUids ??= $uids;
                self::assertSame($expectedUids, $uids);
                self::assertSame('Pacific/Honolulu' === $timezone ? '2004-12-31' : '2005-01-01', $output->dateFrom);
                self::assertStringContainsString('DTSTART;VALUE=DATE:20050101', $output->body);
                self::assertStringContainsString('DTSTART:20041231T233000Z', $output->body);
            }
        }
        self::assertSame([false], array_values(array_unique($formatter->transactions)));
    }

    public function testRollingRssAndAtomKeepTheLatestTwoHundredPastStartsWhileExplicitArchivesStayComplete(): void
    {
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        for ($n = 0; $n < 5; ++$n) {
            $event = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', 'Feed series ' . $n, 'feed-series-' . $n,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published',
                    FixedTimeDefinition::date('2026-08-01')->withRecurrence(
                        RecurrenceRule::fromString('FREQ=DAILY;COUNT=120'),
                    ),
                ),
            );
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $this->s->version($calendar->id),
            );
        }
        $formatter = $this->formatter();
        $exports = $factory->publicationExports($formatter);
        $reader = $factory->collectionOccurrences(str_repeat('synthetic-export-policy-', 3));
        $query = new OccurrenceQuery('2026-08-25', '2026-10-26', pageSize: 100);
        $expected = [];
        do {
            $page = $reader->read(null, $calendar->id, $query);
            foreach ($page->items as $item) {
                $expected[] = $item->target->key();
            }
            $query = new OccurrenceQuery($query->dateFrom, $query->dateUntil, pageSize: 100, after: $page->nextCursor);
        } while (null !== $page->nextCursor);
        self::assertCount(310, $expected);
        $expected = \array_slice(array_reverse($expected), 0, 200);
        foreach (['rss', 'atom'] as $format) {
            $output = $exports->exportCollection(
                null,
                $calendar->id,
                OccurrenceQuery::forExport($this->s->accounts->clock->now()),
                $format,
            );
            self::assertSame(['2026-08-25', '2026-10-26', 200],
                [$output->dateFrom, $output->dateUntil, $output->eventCount]);
            self::assertNotNull($formatter->snapshot);
            self::assertSame(
                $expected,
                array_map(static fn($event): string => $event->target->key(), $formatter->snapshot->events),
            );
            $complete = $exports->exportCollection(
                null,
                $calendar->id,
                new OccurrenceQuery('2026-08-01', '2026-12-01'),
                $format,
            );
            self::assertSame(600, $complete->eventCount);
        }
        $narrow = $factory->publicationExports(
            $formatter,
            exportPolicy: new ExportPolicy(
                ['atom' => ['calendify.calendar' => 7]],
            ),
        );
        self::assertSame(
            7,
            $narrow->exportCollection(
                null,
                $calendar->id,
                OccurrenceQuery::forExport($this->s->accounts->clock->now()),
                'atom',
            )->eventCount,
        );
    }

    public function testRollingPastOnlyFeedsDoNotInventAStartClockForTodaysUnknownTime(): void
    {
        $clock = new MockClock('2026-11-01T12:00:00Z');
        $factory = new CoreServices($this->s->connection, $clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        $times = [
            'unknown_yesterday' => FixedTimeDefinition::date('2026-10-31', unknownTime: true),
            'unknown_today' => FixedTimeDefinition::date('2026-11-01', unknownTime: true),
            'all_day_today' => FixedTimeDefinition::date('2026-11-01'),
            'known_past' => FixedTimeDefinition::zoned('2026-11-01T11:00:00', null, 'UTC'),
            'known_future' => FixedTimeDefinition::zoned('2026-11-01T13:00:00', null, 'UTC'),
        ];
        $ids = [];
        foreach ($times as $name => $time) {
            $event = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher, 'calendify.event', 'en', $name, str_replace('_', '-', $name),
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
                ),
            );
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $this->s->version($calendar->id),
            );
            $ids[$name] = (string) $event->id;
        }
        $formatter = $this->formatter();
        $exports = $factory->publicationExports($formatter);
        foreach (['rss', 'atom'] as $format) {
            $result = $exports->exportCollection(
                null,
                $calendar->id,
                OccurrenceQuery::forExport($clock->now()),
                $format,
            );
            self::assertSame(3, $result->eventCount);
            self::assertNotNull($formatter->snapshot);
            self::assertSame([$ids['known_past'], $ids['all_day_today'], $ids['unknown_yesterday']],
                array_map(static fn($event): string => (string) $event->target->publication,
                    $formatter->snapshot->events));
            self::assertSame('unknown', $formatter->snapshot->events[2]->time->shape);
            $archive = $exports->exportCollection(
                null,
                $calendar->id,
                new OccurrenceQuery('2026-11-01', '2026-11-02'),
                $format,
            );
            self::assertSame(4, $archive->eventCount);
        }
    }

    public function testCompleteRefusalStopsProviderIterationBeforeDisplayAndSerialization(): void
    {
        $provider = new CountingRecurrenceProvider();
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock, rules: [
            new FixedRuleProvider(),
            $provider,
        ]);
        $event = $factory->resources()->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.event', 'en', 'Large export', 'large-policy-export',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published',
                FixedTimeDefinition::date('2020-01-01')->withRecurrence(
                    RecurrenceRule::fromString('FREQ=DAILY;COUNT=2000'),
                ),
            ),
        );
        $formatter = $this->formatter();
        $exports = $factory->publicationExports(
            $formatter,
            exportPolicy: new ExportPolicy(
                ['ics' => ['calendify.event' => 2]],
            ),
        );
        $provider->yielded = 0;
        $provider->armed = true;
        try {
            $exports->exportEntry(null, $event->id, new OccurrenceQuery('2020-01-01', '2027-01-01'), 'ics');
            self::fail('Complete export cannot return a truncated success.');
        } catch (ExportLimitExceeded $failure) {
            self::assertSame(2, $failure->limit);
            self::assertSame(100, $provider->yielded);
            self::assertNull($formatter->snapshot);
            self::assertSame([], $formatter->transactions);
            self::assertFalse($this->s->connection->isTransactionActive());
        }
        $provider->armed = false;
        $provider->originalLookups = 0;
        $provider->originalKeys = [];
        $unlimited = $factory->publicationExports(
            $formatter,
            exportPolicy: new ExportPolicy(
                ['ics' => ['default' => null]],
            ),
        );
        $output = $unlimited->exportEntry(null, $event->id, new OccurrenceQuery('2020-01-01', '2027-01-01'), 'ics');
        self::assertSame(2000, $output->eventCount);
        self::assertSame(
            0,
            $provider->originalLookups,
            'Unchanged outputs already are provider originals; do not restart recurrence traversal for each exported item.',
        );
        self::assertSame(2001, substr_count($output->body, 'BEGIN:VEVENT'));
        $last = (new DateTimeImmutable('2020-01-01'))->modify('+1999 days')->format('Ymd');
        self::assertStringContainsString('RECURRENCE-ID;VALUE=DATE:' . $last, $output->body);
    }

    public function testMovedRecurrenceExportsResolveOnlyChangedOriginals(): void
    {
        $provider = new CountingRecurrenceProvider();
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock, rules: [
            new FixedRuleProvider(),
            $provider,
        ]);
        $event = $factory->resources()->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Moved recurrence',
                'moved-original-policy',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2020-01-01')->repeating('DAILY', count: 3),
            ),
        );
        $rule = $this->s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->s->internal($event->id)],
        );
        $this->s->connection->insert(
            'occurrence_override',
            [
                'public_uuid' => Identity::create()->bytes(),
                'rule_id' => $rule,
                'original_key' => 'unit',
                'action' => 'move',
                'replacement_shape' => 'date',
                'start_date' => '2005-01-01',
                'end_date' => '2005-01-02',
                'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $formatter = $this->formatter();
        $provider->originalLookups = 0;
        $provider->originalKeys = [];
        $output = $factory
            ->publicationExports($formatter)->exportEntry(
                null,
                $event->id,
                new OccurrenceQuery('2005-01-01', '2020-01-04'),
                'ics',
            );
        self::assertSame(3, $output->eventCount);
        self::assertSame(
            2,
            $provider->originalLookups,
            'Canonical exception validation and export mapping each resolve the moved original once.',
        );
        self::assertSame(['unit', 'unit'], $provider->originalKeys);
        self::assertNotNull($formatter->snapshot);
        $moved = array_values(
            array_filter($formatter->snapshot->events, static fn($item): bool => 'unit' === $item->target->originalKey),
        );
        self::assertCount(1, $moved);
        self::assertSame('2020-01-01', $moved[0]->original->startDate);
        self::assertSame('2005-01-01', $moved[0]->time->startDate);
        self::assertStringContainsString('RECURRENCE-ID;VALUE=DATE:20200101', $output->body);
        self::assertStringContainsString('DTSTART;VALUE=DATE:20050101', $output->body);
    }

    public function testImplicitFixedContentScopeIncludesMovedTimesAndHasNoThousandRulePreparationCap(): void
    {
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $event = $this->s->event('moved-complete-scope');
        $rule = $this->s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->s->internal($event->id)],
        );
        $this->s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'move',
            'replacement_shape' => 'date',
            'start_date' => '2005-02-03',
            'end_date' => '2005-02-04',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $exports = $factory->publicationExports($this->formatter());
        $output = $exports->exportEntry(
            null,
            $event->id,
            OccurrenceQuery::forSourceExport($this->s->accounts->clock->now()),
            'ics',
        );
        self::assertSame(['2005-02-03', '2026-11-02', 1], [$output->dateFrom, $output->dateUntil, $output->eventCount]);
        self::assertStringContainsString('DTSTART;VALUE=DATE:20050203', $output->body);
        $many = $this->s->event('many-complete-series');
        $this->s->connection->transactional(function () use ($many): void {
            $writer = InjectedServices::make(AuthoredRuleWorkflow::class, [$this->s->connection]);
            foreach (range(1, 1000) as $number) {
                $writer->insert($this->s->internal($many->id), FixedTimeDefinition::date('2026-11-01'));
            }
        });
        $output = $exports->exportEntry(
            null,
            $many->id,
            OccurrenceQuery::forSourceExport($this->s->accounts->clock->now()),
            'ics',
        );
        self::assertSame(1001, $output->eventCount);
        self::assertSame(1001, substr_count($output->body, 'BEGIN:VEVENT'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
