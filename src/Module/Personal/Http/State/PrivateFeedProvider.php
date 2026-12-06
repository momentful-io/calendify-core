<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\PrivateFeedsInterface;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Secret-scoped export delivery, independent of account authentication.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class PrivateFeedProvider implements ProviderInterface
{
    public function __construct(
        private ApiContext $context,
        private OccurrenceResponses $responses,
        private ?PrivateFeedsInterface $feeds = null,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        $query = null;
        if ([] !== $request->query->all()) {
            // An explicit window cannot accidentally replace the private run's current-span default.
            if (!$request->query->has('dateFrom') || !$request->query->has('dateUntil')) {
                throw new InvalidInput('reader.invalid_request');
            }
            $query = OccurrenceQueryInput::forExport($request, OccurrenceQueryInput::from($request));
        } else {
            QuerySyntax::validate($request, []);
        }
        $values = $request->headers->all('X-Calendify-Feed');
        $wire = (string) ($values[0] ?? '');
        $wire = 1 === \count($values) && \strlen($wire) <= 84 ? $wire : '';
        $feeds = $this->feeds ?? throw new HttpException(503, 'capability.unavailable');
        $output = $feeds->read($wire, OccurrenceResponses::exportFormat($operation), $query);

        return $this->responses->export($output);
    }
}
