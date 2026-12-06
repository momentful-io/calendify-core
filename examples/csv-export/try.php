<?php

declare(strict_types=1);

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\ExportEvent;
use Calendify\Example\Csv\CsvFormatter;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/src/CsvFormatter.php';

$time = OccurrenceTime::date('2028-04-10', '2028-04-11');
$event = new ExportEvent(
    target: SelectionTarget::publication(Identity::create()),
    time: $time,
    original: $time,
    uid: 'walk-1',
    title: $argv[1] ?? 'Garden walk',
    location: 'Garden gate',
);
$snapshot = new AuthorizedExportSnapshot(
    source: Identity::create(),
    title: 'Field trips',
    dateFrom: '2028-04-01',
    dateUntil: '2028-05-01',
    timezone: 'Europe/Lisbon',
    locale: 'en',
    generatedAt: new DateTimeImmutable('2028-04-01T00:00:00Z'),
    events: [$event],
);

echo (new CsvFormatter())->format($snapshot, 'csv')->body;
