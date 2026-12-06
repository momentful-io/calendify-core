<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\LocationApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\LocationPreconditions;
use Calendify\Core\Module\Publishing\Http\Resource\LocationPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\LocationResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<LocationResource|LocationPageResource> */
final readonly class LocationProvider implements ProviderInterface
{
    public function __construct(
        private LocationApiInterface $locations,
        private ApiContext $context,
        private LocationPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LocationResource
    |LocationPageResource
    {
        $actor = $this->context->actor(true);
        $query = $this->context->request()->query->all();
        if (\in_array(
            $operation->getName(),
            ['calendify_location_catalogue', 'calendify_location_choices', 'calendify_room_choices'],
            true,
        )) {
            [$after, $limit] = $this->paging($query);
            $page = 'calendify_location_catalogue' === $operation->getName()
                ? $this->locations->catalogue(
                    $actor,
                    Identity::fromString((string) ($uriVariables['publisher'] ?? '')),
                    $after,
                    $limit,
                )
                : $this->locations->forPublication(
                    $actor,
                    Identity::fromString((string) ($uriVariables['id'] ?? '')),
                    $after,
                    $limit,
                    'calendify_room_choices' === $operation->getName(),
                    'calendify_room_choices' === $operation->getName() ? 'collection' : 'entry',
                );

            return LocationPageResource::from($page);
        }
        if ([] !== $query) {
            throw new InvalidInput('request.invalid');
        }
        if ('calendify_location_editing' === $operation->getName()) {
            $this->context->unconditional();
            CatalogueQueryInput::query($this->context->request(), []);
        }
        $location = 'calendify_location_editing' === $operation->getName()
            ? $this->locations->editing($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')))
            : $this->locations->get($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')));
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $this->state->expose($location);

        return LocationResource::from($location);
    }

    /** @param array<string,mixed> $query
     * @return array{?Identity,int}
     */
    private function paging(array $query): array
    {
        if ([] !== array_diff(array_keys($query), ['after', 'limit']) || !\is_string($query['after'] ?? '')
            || !\is_string($query['limit'] ?? '25')
            || !preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '25')) {
            throw new InvalidInput('request.invalid');
        }

        return [isset($query['after']) ? Identity::fromString($query['after']) : null, (int) ($query['limit'] ?? 25)];
    }
}
