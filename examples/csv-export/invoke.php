<?php

declare(strict_types=1);

use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\PublicationExportsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;

/* @return \Closure(PublicationExportsInterface, Identity): array{csv: FormattedPublication, ics: FormattedPublication} */
return static function (PublicationExportsInterface $exports, Identity $publicCalendar): array {
    $query = new OccurrenceQuery('2028-04-01', '2028-05-01');

    return [
        'csv' => $exports->exportCollection(null, $publicCalendar, $query, 'csv'),
        'ics' => $exports->exportCollection(null, $publicCalendar, $query, 'ics'),
    ];
};
