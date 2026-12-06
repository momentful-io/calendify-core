<?php

declare(strict_types=1);

namespace Calendify\Example\Csv;

use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\PublicationExportsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** An opt-in HOST route for public calendars; anonymous authority cannot read private content. */
final readonly class ExportController
{
    public function __construct(private PublicationExportsInterface $exports) {}

    public function __invoke(Request $request, string $calendar): Response
    {
        $query = OccurrenceQueryInput::forExport($request, new OccurrenceQuery('2028-04-01', '2028-05-01'));
        $output = $this->exports->exportCollection(null, Identity::fromString($calendar), $query, 'csv');

        return new Response($output->body, Response::HTTP_OK, [
            'Content-Type' => $output->mediaType,
            'Content-Disposition' => 'attachment; filename="calendar.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
