<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Temporal\CollectionOccurrencesInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Shared\Http\ApiContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Current and historical occurrence reads for one collection.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class CollectionOccurrencesProvider implements ProviderInterface
{
    public function __construct(
        private ApiContext $context,
        private ClockInterface $clock,
        private OccurrenceResponses $responses,
        private ?CollectionOccurrencesInterface $occurrences = null,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $request = $this->context->request();
        if ('calendify_collection_history' === $operation->getName()) {
            $page = ($this->occurrences ?? throw new HttpException(503, 'capability.unavailable'))->history(
                $this->context->actor(),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                OccurrenceQueryInput::history($request),
            );
        } else {
            $query = OccurrenceQueryInput::from($request, $this->readLimits->upcoming($this->clock->now()));
            $page = ($this->occurrences ?? throw new HttpException(503, 'capability.unavailable'))->read(
                $this->context->actor(),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                $query,
            );
            $request->attributes->set('_calendify_version', $page->collection->version);
        }

        return $this->responses->page($page);
    }
}
