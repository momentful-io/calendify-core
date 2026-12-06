<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use ApiPlatform\Metadata\Get;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\SeriesOccurrencesInterface;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\State\SeriesOccurrencesProvider;
use Calendify\Core\Shared\Http\ApiContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class SeriesViewerSelectionTest extends TestCase
{
    /** @return iterable<string,array{string,string,string,OccurrenceTime,bool}> */
    public static function windows(): iterable
    {
        yield 'skipped day has no UTC instant' => [
            '2011-12-30',
            '2011-12-31',
            'Pacific/Apia',
            OccurrenceTime::utc('2011-12-30 10:00:00.000000', null),
            false,
        ];
        yield 'DATE survives skipped viewer day' => [
            '2011-12-30',
            '2011-12-31',
            'Pacific/Apia',
            OccurrenceTime::date('2011-12-30', '2011-12-31'),
            true,
        ];
        yield 'exclusive DATE boundary' => [
            '2011-12-30',
            '2011-12-31',
            'Pacific/Apia',
            OccurrenceTime::date('2011-12-31', '2012-01-01'),
            false,
        ];
        yield 'spring lower instant included' => [
            '2026-03-08',
            '2026-03-09',
            'America/New_York',
            OccurrenceTime::utc('2026-03-08 05:00:00.000000', null),
            true,
        ];
        yield 'spring upper instant excluded' => [
            '2026-03-08',
            '2026-03-09',
            'America/New_York',
            OccurrenceTime::utc('2026-03-09 04:00:00.000000', null),
            false,
        ];
        yield 'fall first repeated hour' => [
            '2026-11-01',
            '2026-11-02',
            'America/New_York',
            OccurrenceTime::utc('2026-11-01 05:30:00.000000', null),
            true,
        ];
        yield 'fall second repeated hour' => [
            '2026-11-01',
            '2026-11-02',
            'America/New_York',
            OccurrenceTime::utc('2026-11-01 06:30:00.000000', null),
            true,
        ];
    }

    #[DataProvider('windows')]
    public function testTheActualViewerWindowSelectsTheResponse(
        string $from,
        string $until,
        string $zone,
        OccurrenceTime $time,
        bool $included,
    ): void {
        $id = Identity::create();
        $series = Identity::create();
        $requests = new RequestStack();
        $requests->push(new Request(['dateFrom' => $from, 'dateUntil' => $until, 'timezone' => $zone]));
        $api = $this->createMock(SeriesOccurrencesInterface::class);
        $api
            ->expects(self::once())->method('read')->with(null, $id, $series, self::anything())
            ->willReturn([new TemporalOccurrence(SelectionTarget::occurrence($id, $series, 'invented-slot'), $time)]);
        $context = new ApiContext($requests, new TokenStorage(), true, $this->createStub(UrlGeneratorInterface::class));
        $result = (new SeriesOccurrencesProvider($api, $context))->provide(
            new Get(),
            ['id' => (string) $id, 'series' => (string) $series],
        );
        self::assertCount($included ? 1 : 0, $result->items);
        if ($included) {
            self::assertSame($time->columns(), $result->items[0]['time']);
        }
    }
}
