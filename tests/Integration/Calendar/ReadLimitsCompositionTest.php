<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Shared\LibraryKernel;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('local-integration')]
final class ReadLimitsCompositionTest extends TestCase
{
    /** @return iterable<string,array{int,int,bool}> */
    public static function limits(): iterable
    {
        yield 'smaller maximum clamps the default' => [31, 90, true];
        yield 'larger maximum and default' => [730, 400, true];
        yield 'run reader independent of personal stream' => [31, 90, false];
    }

    #[DataProvider('limits')]
    public function testActualBundleRejectsOversizeCalendarCatalogueAndSeriesRequestsBeforeSql(
        int $maximum,
        int $default,
        bool $personal,
    ): void {
        $root = sys_get_temp_dir() . '/calendify-read-limits-' . bin2hex(random_bytes(8));
        $kernel = new LibraryKernel(
            $root,
            readers: true,
            databaseUrl: 'mysql://synthetic@127.0.0.1:1/unopened',
            configuration: [
                'read_limits' => ['max_window_days' => $maximum, 'default_window_days' => $default],
                'personal_stream_reader' => ['enabled' => $personal, 'cursor_key' => str_repeat('synthetic-cursor-', 4)],
            ],
        );
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $api = $container->get('synthetic.api');
            self::assertInstanceOf(CalendifyApi::class, $api);
            $limits = $container->get(ReadLimits::class);
            self::assertInstanceOf(ReadLimits::class, $limits);
            self::assertSame($maximum, $limits->maxWindowDays);
            self::assertSame(min($maximum, $default), $limits->defaultWindowDays);
            self::assertNotNull($api->operations->configuration);
            self::assertSame(['max_window_days' => $maximum, 'default_window_days' => $limits->defaultWindowDays],
                $api->operations->configuration->inspect()['read_limits']);
            self::assertNotNull($api->occurrences);
            self::assertNotNull($api->catalogue);
            $from = CivilDate::fromString('2026-01-01');
            $until = $from->plusDays($maximum + 1);
            $query = new OccurrenceQuery((string) $from, (string) $until);
            $window = new ReadWindow(
                $from,
                $until,
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
                new DateTimeImmutable((string) $until . 'T00:00:00Z'),
                ReadWindow::MAX_DAYS,
            );
            $id = Identity::fromString('00000000-0000-4000-8000-000000000001');
            self::assertNotNull($api->runOccurrences);
            $actor = new AuthenticatedAccount($id, '1'); // Synthetic Core fixture only; no HTTP principal.
            $reads = [
                fn() => $api->occurrences->read(null, $id, $query),
                fn() => $api->series->read(null, $id, $id, $window),
                fn() => $api->catalogue->read(
                    null,
                    new CatalogueQuery(dates: new CatalogueDateFilter((string) $from, (string) $until->plusDays(-1))),
                ),
                fn() => $api->catalogue->occurrences(null, new CatalogueQuery(), $query),
                fn() => $api->runOccurrences->read($actor, $window),
            ];
            if ($personal) {
                self::assertNotNull($api->personalStream);
                $reads[] = fn() => $api->personalStream->read($actor, $query);
                $reads[] = fn() => $api->personalStream->favoriteSessions($actor, $query);
            } else {
                self::assertNull($api->personalStream);
            }
            foreach ($reads as $read) {
                try {
                    $read();
                    self::fail('Oversize query reached an unopened database.');
                } catch (Failure $failure) {
                    self::assertSame('time.invalid_window', $failure->detailCode());
                }
            }
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($root);
        }
    }
}
