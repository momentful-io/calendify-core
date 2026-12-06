<?php

declare(strict_types=1);

namespace Calendify\Example\Csv;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use RuntimeException;

/** Buffer one row per authorized occurrence, preserving civil dates and explicit UTC columns. */
final class CsvFormatter implements PublicationFormatter
{
    public function formats(): array
    {
        return ['csv' => 'text/csv; charset=utf-8'];
    }

    /** Preserve one bounded stream lifecycle and check every I/O result before returning bytes.
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
    {
        if ('csv' !== $format) {
            throw new InvalidInput('export.unsupported_format');
        }
        $stream = fopen('php://temp', 'w+');
        if (false === $stream) {
            throw new RuntimeException('CSV buffer could not be opened.');
        }
        try {
            if (false === fputcsv(
                    $stream,
                    [
                        'uid',
                        'title',
                        'shape',
                        'start_date',
                        'end_date_exclusive',
                        'start_utc',
                        'end_utc',
                        'status',
                        'type_available',
                    ],
                    escape: '',
                )) {
                throw new RuntimeException('CSV header could not be written.');
            }
            foreach ($snapshot->events as $event) {
                $title = preg_match('/\A[\x00-\x20]*[=+@-]/', $event->title) ? "'" . $event->title : $event->title;
                if (false === fputcsv($stream, [
                        $event->uid,
                        $title,
                        $event->time->shape,
                        $event->time->startDate,
                        $event->time->endDate,
                        $event->time->startUtc,
                        $event->time->endUtc,
                        $event->status ?? '',
                        $event->typeAvailable ? '1' : '0',
                    ], escape: '')) {
                    throw new RuntimeException('CSV event could not be written.');
                }
            }
            if (!rewind($stream)) {
                throw new RuntimeException('CSV buffer could not be rewound.');
            }
            $body = stream_get_contents($stream);
            if (false === $body) {
                throw new RuntimeException('CSV buffer could not be read.');
            }

            return new FormattedPublication(
                $body, 'text/csv; charset=utf-8', 'csv',
                $snapshot->dateFrom, $snapshot->dateUntil, \count($snapshot->events),
            );
        } finally {
            fclose($stream);
        }
    }
}
