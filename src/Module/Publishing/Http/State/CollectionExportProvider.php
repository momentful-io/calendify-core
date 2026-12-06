<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\PublicationExportsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Shared\Http\ApiContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Authorized Collection output in the operation's declared export format.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class CollectionExportProvider implements ProviderInterface
{
    public function __construct(
        private ApiContext $context,
        private ClockInterface $clock,
        private OccurrenceResponses $responses,
        private ?PublicationExportsInterface $exports = null,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        $query = OccurrenceQueryInput::forExport(
            $request,
            OccurrenceQuery::forSourceExport($this->clock->now()),
            $this->clock->now(),
        );
        $exports = $this->exports ?? throw new HttpException(503, 'capability.unavailable');
        $format = OccurrenceResponses::exportFormat($operation);
        $output = $exports->exportCollection(
            $this->context->actor(),
            Identity::fromString((string) ($uriVariables['id'] ?? '')),
            $query,
            $format,
        );

        return $this->responses->export($output);
    }
}
