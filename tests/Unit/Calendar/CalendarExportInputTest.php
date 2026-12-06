<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class CalendarExportInputTest extends TestCase
{
    public function testRollingWindowUsesTheSelectedCivilDayAndKeepsExplicitBounds(): void
    {
        $defaults = OccurrenceQuery::forExport(new DateTimeImmutable('2026-11-04T00:30:00Z'), 'Pacific/Honolulu', 'de');
        self::assertSame('2026-10-06', $defaults->dateFrom);
        self::assertSame('2027-11-03', $defaults->dateUntil);
        $query = OccurrenceQueryInput::forExport(
            Request::create('/export.ics?dateFrom=2026-11-01&dateUntil=2026-12-01&timezone=UTC&locale=en'),
            $defaults,
        );
        self::assertSame(['2026-11-01', '2026-12-01', 'UTC', 'en'],
            [$query->dateFrom, $query->dateUntil, $query->timezone, $query->locale]);
        $now = new DateTimeImmutable('2026-11-04T00:30:00Z');
        $selected = OccurrenceQueryInput::forExport(
            Request::create('/export.ics?timezone=Pacific%2FHonolulu'),
            OccurrenceQuery::forExport($now),
            $now,
        );
        self::assertSame(['2026-10-06', '2027-11-03'], [$selected->dateFrom, $selected->dateUntil]);
    }

    public function testExportInputDoesNotAcceptIgnoredPaginationOrAnAccountSelector(): void
    {
        foreach (
            [
                'pageSize=1',
                'after=anything',
                'owner=anything',
                'filterOptions=1',
                'collectionWindow=1',
                'temporal=auto',
                'locale=en&locale=de',
                'timezone[zone]=UTC',
                'dateFrom=2026-11-01',
            ] as $input
        ) {
            try {
                OccurrenceQueryInput::forExport(
                    Request::create('/export.ics?' . $input),
                    OccurrenceQuery::forExport(new DateTimeImmutable('2026-11-04T00:00:00Z')),
                );
                self::fail('Closed export input must reject ' . $input);
            } catch (InvalidArgumentException $failure) {
                self::assertStringStartsWith('reader.', $failure->getMessage());
            }
        }
    }

    public function testSharedDomainFiltersRemainAvailableToExportClients(): void
    {
        $query = OccurrenceQueryInput::forExport(
            Request::create(
                '/export.ics?track[]=Engineering&format[]=Talk&language[]=de&favorites=1&temporal=not_past',
            ),
            OccurrenceQuery::forExport(new DateTimeImmutable('2026-11-04T00:00:00Z')),
        );
        self::assertSame(['Engineering'], $query->filters->tracks);
        self::assertSame(['Talk'], $query->filters->formats);
        self::assertTrue($query->filters->favoritesOnly);
        self::assertSame('not_past', $query->filters->temporal);
    }
}
