<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Module\Calendar\Export\FormatterRegistry;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ExportPluginRegistryTest extends TestCase
{
    public function testAdditionalPluginCoexistsWithAllSuppliedFormatsAndReceivesOnlyTheAuthorizedSnapshot(): void
    {
        $extra = new class implements PublicationFormatter {
            public ?AuthorizedExportSnapshot $received = null;

            public function formats(): array
            {
                return ['example' => 'application/vnd.example.calendar'];
            }

            public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
            {
                $this->received = $snapshot;

                return new FormattedPublication(
                    'invented-format', $this->formats()[$format], $format,
                    $snapshot->dateFrom, $snapshot->dateUntil, \count($snapshot->events),
                );
            }
        };
        $builtIn = new CalendarFormatter(
            static fn(Identity $id, string $kind): string => 'https://example.invalid/' . $kind . '/' . $id,
        );
        $registry = new FormatterRegistry([$builtIn, $extra]);
        self::assertSame($builtIn->formats() + $extra->formats(), $registry->formats());
        $snapshot = new AuthorizedExportSnapshot(
            Identity::create(),
            'Invented calendar',
            '2026-11-01',
            '2026-11-02',
            'UTC',
            'en',
            new DateTimeImmutable('2026-11-01T00:00:00Z'),
            [],
        );
        self::assertSame('invented-format', $registry->format($snapshot, 'example')->body);
        self::assertSame($snapshot, $extra->received);
        foreach (['ics', 'rss', 'atom'] as $format) {
            self::assertEquals($builtIn->format($snapshot, $format), $registry->format($snapshot, $format));
        }
    }

    public function testDuplicateFormatKeysAreAnExplicitConfigurationFailure(): void
    {
        $formatter = new CalendarFormatter(
            static fn(Identity $id, string $kind): string => 'https://example.invalid/' . $kind . '/' . $id,
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('export.duplicate_format');
        new FormatterRegistry([$formatter, $formatter]);
    }
}
