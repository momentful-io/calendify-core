<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Integration\Http\ReadPolicyHeaders;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder;
use Calendify\Core\Shared\Http\ApiContext;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/** Encode HTTP responses after the domain operation has selected and authorized its result.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class OccurrenceResponses
{
    public function __construct(
        private ApiContext $context,
        private JsonOccurrencePageEncoder $json,
        private XmlOccurrencePageEncoder $xml,
    ) {}

    public static function exportFormat(Operation $operation): string
    {
        if (!$operation instanceof HttpOperation) {
            throw new LogicException('api.invalid_export_metadata');
        }
        $formats = $operation->getFormats();
        if (!\is_array($formats) || 1 !== \count($formats)) {
            throw new LogicException('api.invalid_export_metadata');
        }
        $format = array_key_first($formats);
        if (!\in_array($format, ['ics', 'rss', 'atom'], true)) {
            throw new LogicException('api.invalid_export_metadata');
        }

        return $format;
    }

    public function page(CollectionOccurrencePage|CollectionHistoryPage|PersonalStreamPage|CatalogueOccurrencePage $page,
    ): Response {
        $xml = 'xml' === $this->context->request()->getRequestFormat('json');
        $wire = $xml ? $this->xml->encode($page) : $this->json->encode($page);

        return new Response(
            $wire, headers: [
                'Content-Type' => $xml ? 'application/xml; charset=UTF-8' : 'application/json; charset=UTF-8',
            ] + ReadPolicyHeaders::from($page->readPolicy),
        );
    }

    public function export(FormattedPublication $output): Response
    {
        return new Response($output->body, headers: [
            'Content-Type' => $output->mediaType,
            'Cache-Control' => 'private, no-store',
            'X-Calendify-Horizon-From' => $output->dateFrom,
            'X-Calendify-Horizon-Until' => $output->dateUntil,
            'X-Calendify-Event-Count' => (string) $output->eventCount,
        ]);
    }
}
