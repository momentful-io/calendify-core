<?php

declare(strict_types=1);

namespace Calendify\Example\Csv;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\ExportEvent;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once \dirname(__DIR__) . '/src/CsvFormatter.php';

/** Test-local interception of PHP's buffer functions; the production recipe has no test hooks. */
final class BufferFault
{
    public static string $stage = '';
    public static int $writes = 0;
    public static bool $closed = false;
}

/** @param resource $stream
 * @param array<int, string|null> $fields
 */
function fputcsv($stream, array $fields, string $escape): int|false
{
    ++BufferFault::$writes;
    if (('header' === BufferFault::$stage && 1 === BufferFault::$writes)
        || ('event' === BufferFault::$stage && 2 === BufferFault::$writes)) {
        return false;
    }

    return \fputcsv($stream, $fields, escape: $escape);
}

/** @param resource $stream */
function rewind($stream): bool
{
    return 'rewind' !== BufferFault::$stage && \rewind($stream);
}

/** @param resource $stream */
function stream_get_contents($stream): string|false
{
    return 'read' === BufferFault::$stage ? false : \stream_get_contents($stream);
}

/** @param resource $stream */
function fclose($stream): bool
{
    BufferFault::$closed = true;

    return \fclose($stream);
}

final class CsvFormatterTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function failures(): iterable
    {
        yield 'header write' => ['header', 'CSV header could not be written.'];
        yield 'event write after header' => ['event', 'CSV event could not be written.'];
        yield 'rewind after rows' => ['rewind', 'CSV buffer could not be rewound.'];
        yield 'read after rewind' => ['read', 'CSV buffer could not be read.'];
    }

    #[DataProvider('failures')]
    public function testFailureCannotReturnACompletePublicationAndClosesBuffer(string $stage, string $message): void
    {
        BufferFault::$stage = $stage;
        try {
            (new CsvFormatter())->format($this->snapshot(), 'csv');
            self::fail('A failed buffer operation returned an export.');
        } catch (RuntimeException $failure) {
            self::assertSame($message, $failure->getMessage());
            self::assertTrue(BufferFault::$closed);
        }
    }

    private function snapshot(): AuthorizedExportSnapshot
    {
        $time = OccurrenceTime::date('2028-04-10', '2028-04-11');
        $event = new ExportEvent(
            SelectionTarget::publication(Identity::create()),
            $time,
            $time,
            'uid-example',
            'Observe, then "compare"',
        );

        return new AuthorizedExportSnapshot(
            Identity::create(), 'Example calendar', '2028-04-01', '2028-05-01', 'UTC', 'en',
            new DateTimeImmutable('2028-04-01T00:00:00Z'), [$event],
        );
    }

    public function testHealthyCsvPreservesQuotedCellsDatesAndCompleteCount(): void
    {
        $file = (new CsvFormatter())->format($this->snapshot(), 'csv');
        $lines = explode("\n", trim($file->body));
        $header = str_getcsv($lines[0], escape: '');
        $row = str_getcsv($lines[1], escape: '');
        self::assertCount(2, $lines);
        self::assertCount(9, $header);
        self::assertSame(
            ['uid-example', 'Observe, then "compare"', 'date', '2028-04-10', '2028-04-11', '', '', '', '1'],
            $row,
        );
        self::assertSame(1, $file->eventCount);
        self::assertSame('text/csv; charset=utf-8', $file->mediaType);
        self::assertTrue(BufferFault::$closed);
    }

    protected function setUp(): void
    {
        BufferFault::$stage = '';
        BufferFault::$writes = 0;
        BufferFault::$closed = false;
    }
}
