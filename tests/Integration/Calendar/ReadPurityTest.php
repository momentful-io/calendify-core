<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\SeriesOccurrences;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

final class ReadPurityTest extends TestCase
{
    public function testColdCalendarAndSeriesReadsKeepIdentitiesWithoutPublishingMaintenanceState(): void
    {
        $scenario = new PublicationScenario();
        $connection = $scenario->connection;
        $recording = new QueryRecording();
        $readerConnection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $calendar = $scenario->calendar();
            $event = $scenario->event();
            $series = Identity::fromBytes((string) $connection->fetchOne('SELECT public_uuid FROM time_rule'));
            $connection->insert('collection_item', [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $scenario->internal($calendar->id),
                'child_id' => $scenario->internal($event->id),
                'position' => 0,
            ], ['public_uuid' => ParameterType::BINARY]);
            $tables = [
                'cache_evaluation_coverage',
                'cache_occurrence',
                'cache_collection_read_metadata',
                'calendar_read_maintenance',
            ];
            $before = [];
            foreach ($tables as $table) {
                $before[$table] = $connection->fetchAllAssociative('SELECT * FROM ' . $table);
            }
            $provider = new ControlledTimeProvider();
            $rules = new RuleRegistry([$provider]);
            $window = new ReadWindow(
                CivilDate::fromString('2026-11-01'), CivilDate::fromString('2026-11-08'),
                new DateTimeImmutable('2026-11-01T00:00:00Z'), new DateTimeImmutable('2026-11-08T00:00:00Z'),
            );
            $calendarReader = InjectedServices::make(
                CalendarOccurrences::class,
                [$readerConnection, $scenario->accounts->clock, $rules],
            );
            $seriesReader = InjectedServices::make(
                SeriesOccurrences::class,
                [$readerConnection, $scenario->accounts->clock, $rules],
            );
            $first = $calendarReader->read(null, $calendar->id, $window);
            $second = $calendarReader->read(null, $calendar->id, $window);
            $single = $seriesReader->read(null, $event->id, $series, $window);
            self::assertCount(1, $first);
            self::assertCount(1, $second);
            self::assertCount(1, $single);
            self::assertTrue($first[0]->target->sameAs($second[0]->target));
            self::assertTrue($first[0]->target->sameAs($single[0]->target));
            self::assertSame('2026-11-01', $first[0]->time->startDate);
            self::assertSame(3, $provider->evaluations);
            foreach ($tables as $table) {
                self::assertSame($before[$table], $connection->fetchAllAssociative('SELECT * FROM ' . $table), $table);
            }
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => 1 === preg_match(
                            '/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i',
                            $sql,
                        ),
                    ),
                ));
        } finally {
            $readerConnection->close();
            $connection->close();
        }
    }
}
