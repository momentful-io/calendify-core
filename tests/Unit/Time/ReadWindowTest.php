<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ReadWindowTest extends TestCase
{
    public function testInitial730DayWindowIsRejectedBeforeAnyEvaluation(): void
    {
        $from = CivilDate::fromString('2026-01-01');
        $this->expectExceptionMessage('time.invalid_window');
        new ReadWindow(
            $from,
            $from->plusDays(730),
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            new DateTimeImmutable('2028-01-01T00:00:00Z'),
            maxDays: 31,
        );
    }

    public function testBoundsAreHalfOpenAndFiniteInBothDomains(): void
    {
        $window = new ReadWindow(
            CivilDate::fromString('2026-03-29'), CivilDate::fromString('2026-03-30'),
            new DateTimeImmutable('2026-03-28T23:00:00Z'), new DateTimeImmutable('2026-03-29T22:00:00Z'), maxDays: 1,
        );
        self::assertSame(82800, $window->utcUntil->getTimestamp() - $window->utcFrom->getTimestamp());
        self::assertSame(1, $window->dateFrom->daysUntil($window->dateUntil));
    }

    public function testUTCSpanCannotHideBehindSmallDateSpan(): void
    {
        $this->expectExceptionMessage('time.invalid_window');
        new ReadWindow(
            CivilDate::fromString('2026-01-01'), CivilDate::fromString('2026-01-02'),
            new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2027-01-01T00:00:00Z'), maxDays: 31,
        );
    }
}
