<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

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
 * Authorized ProgrammeRun output in the operation's declared export format.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class ProgrammeRunExportProvider implements ProviderInterface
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
        $actor = $this->context->actor(true);
        $now = $this->clock->now();
        $query = OccurrenceQueryInput::forExport($request, OccurrenceQuery::forSourceExport($now), $now);
        $exports = $this->exports ?? throw new HttpException(503, 'capability.unavailable');
        $format = OccurrenceResponses::exportFormat($operation);
        $output = $exports->exportProgrammeRun(
            $actor,
            Identity::fromString((string) ($uriVariables['id'] ?? '')),
            $query,
            $format,
        );

        return $this->responses->export($output);
    }
}
