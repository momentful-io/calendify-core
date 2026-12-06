<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\PersonalUse\PersonalStreamReaderInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Shared\Http\ApiContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Owner-bound occurrence selection.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class FavoriteSessionsProvider implements ProviderInterface
{
    public function __construct(
        private ApiContext $context,
        private ClockInterface $clock,
        private OccurrenceResponses $responses,
        private ?PersonalStreamReaderInterface $stream = null,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $query = OccurrenceQueryInput::from(
            $this->context->request(),
            $this->readLimits->upcoming($this->clock->now()),
        );
        $this->context->unconditional();
        $actor = $this->context->actor(true);
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $page = ($this->stream ?? throw new HttpException(503, 'capability.unavailable'))->favoriteSessions(
            $actor,
            $query,
        );

        return $this->responses->page($page);
    }
}
