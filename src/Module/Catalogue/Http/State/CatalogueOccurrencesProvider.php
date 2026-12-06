<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Shared\Http\ApiContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Catalogue selection projected as authorized occurrences.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class CatalogueOccurrencesProvider implements ProviderInterface
{
    public function __construct(
        private ApiContext $context,
        private ClockInterface $clock,
        private OccurrenceResponses $responses,
        private ?CatalogueReaderInterface $catalogue = null,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        [$selection, $query] = CatalogueQueryInput::occurrences(
            $request,
            $this->readLimits->upcoming($this->clock->now()),
        );
        $page = ($this->catalogue ?? throw new HttpException(503, 'capability.unavailable'))->occurrences(
            $this->context->actor(),
            $selection,
            $query,
        );

        return $this->responses->page($page);
    }
}
