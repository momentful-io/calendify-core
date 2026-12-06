<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\Http\Documentation\OpenApiText;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class ReadLimitsTest extends TestCase
{
    /** @return iterable<string,array{string,int}> */
    public static function invalidLimits(): iterable
    {
        foreach (['max_window_days', 'default_window_days'] as $name) {
            foreach ([0, -1, ReadWindow::MAX_DAYS + 1] as $value) {
                yield $name . '=' . $value => [$name, $value];
            }
        }
    }

    public function testDefaultsAndEffectiveUpcomingWindowAreSharedWithDocumentation(): void
    {
        self::assertSame(['max_window_days' => 366, 'default_window_days' => 90],
            PolicyConfiguration::core()['read_limits']);
        $now = new DateTimeImmutable('2026-03-29T00:30:00Z');
        foreach ([new ReadLimits(31), new ReadLimits(730, 400)] as $limits) {
            $query = $limits->upcoming($now, 'Europe/Berlin');
            self::assertSame('2026-03-29', $query->dateFrom);
            self::assertSame(
                (string) CivilDate::fromString($query->dateFrom)->plusDays($limits->defaultWindowDays),
                $query->dateUntil,
            );
            $resolved = $query
                ->withExportWindow('2026-01-01', '2029-01-01')->withCollectionWindow()->resolveCollectionWindow(
                    null,
                    $now,
                    $limits->maxWindowDays,
                    $limits->defaultWindowDays,
                );
            self::assertSame($query->dateUntil, $resolved->dateUntil);
            $description = (new OpenApiText($limits))->get('temporal.calendar.parameters.dateUntil');
            self::assertStringContainsString('default ' . $limits->defaultWindowDays . ' days', $description);
            self::assertStringContainsString('maximum ' . $limits->maxWindowDays, $description);
        }
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidHostConfigurationRefusesBeforeAnySql(string $name, int $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        PolicyConfiguration::core(['read_limits' => [$name => $value]]);
    }

    public function testFiniteLargerWindowsAreAnOperatorChoice(): void
    {
        self::assertSame(
            730,
            PolicyConfiguration::core(['read_limits' => ['max_window_days' => 730]])['read_limits']['max_window_days'],
        );
        $from = CivilDate::fromString('2026-01-01');
        $filter = new CatalogueDateFilter((string) $from, (string) $from->plusDays(729));
        self::assertSame(
            730,
            $filter->boundaryWindow(730)->evaluation->dateFrom->daysUntil(
                $filter->boundaryWindow(730)->evaluation->dateUntil,
            ),
        );
        $this->expectExceptionMessage('time.invalid_window');
        $filter->boundaryWindow(31);
    }
}
