<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalTimeResolverTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function invalidLocalTimes(): iterable
    {
        yield 'day overflow' => ['2026-02-30T12:00:00', 'UTC'];
        yield 'hour overflow' => ['2026-01-01T24:00:00', 'UTC'];
        yield 'offset instead of IANA' => ['2026-01-01T12:00:00', '+02:00'];
        yield 'offset suffix in local' => ['2026-01-01T12:00:00Z', 'UTC'];
        yield 'excess precision' => ['2026-01-01T12:00:00.1234567', 'UTC'];
        yield 'SQL range' => ['0999-01-01T12:00:00', 'UTC'];
    }

    public function testFoldRequiresPolicyAndResolvesBothInstants(): void
    {
        $resolver = new LocalTimeResolver();
        $early = $resolver->resolve('2026-10-25T02:30:00.123456', 'Europe/Berlin', FoldPolicy::Earlier);
        $late = $resolver->resolve('2026-10-25T02:30:00.123456', 'Europe/Berlin', FoldPolicy::Later);
        self::assertSame('2026-10-25T00:30:00.123456+00:00', $early->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('2026-10-25T01:30:00.123456+00:00', $late->format('Y-m-d\TH:i:s.uP'));
        $this->expectExceptionMessage('time.ambiguous');
        $resolver->resolve('2026-10-25T02:30:00', 'Europe/Berlin');
    }

    public function testGapDoesNotSilentlyMoveAnAuthoredEvent(): void
    {
        $this->expectExceptionMessage('time.gap');
        (new LocalTimeResolver())->resolve('2026-03-29T02:30:00', 'Europe/Berlin');
    }

    public function testNonHourTransitionAndDateLineGap(): void
    {
        $resolver = new LocalTimeResolver();
        $early = $resolver->resolve('2026-04-05T01:45:00', 'Australia/Lord_Howe', FoldPolicy::Earlier);
        $late = $resolver->resolve('2026-04-05T01:45:00', 'Australia/Lord_Howe', FoldPolicy::Later);
        self::assertSame(1800, $late->getTimestamp() - $early->getTimestamp());
        $this->expectExceptionMessage('time.gap');
        $resolver->resolve('2011-12-30T12:00:00', 'Pacific/Apia');
    }

    public function testLeapDateAndCalendarDayOffsetAreTimezoneIndependent(): void
    {
        $date = CivilDate::fromString('2024-02-29');
        self::assertSame('2024-03-01', (string) $date->plusDays(1));
        self::assertSame(2, $date->daysUntil(CivilDate::fromString('2024-03-02')));
    }

    #[DataProvider('invalidLocalTimes')]
    public function testStrictLocalSyntaxAndNamedTimezones(string $local, string $zone): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LocalTimeResolver())->resolve($local, $zone);
    }
}
