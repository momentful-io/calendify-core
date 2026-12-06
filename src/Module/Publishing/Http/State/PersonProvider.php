<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\PeopleApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\PersonPreconditions;
use Calendify\Core\Module\Publishing\Http\Resource\PersonPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonProfileResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<PersonResource|PersonPageResource|PersonProfileResource> */
final readonly class PersonProvider implements ProviderInterface
{
    public function __construct(
        private PeopleApiInterface $people,
        private ApiContext $context,
        private PersonPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PersonResource
    |PersonPageResource
    |PersonProfileResource
    {
        if ('calendify_person_profile' === $operation->getName()) {
            return $this->profile(Identity::fromString((string) ($uriVariables['id'] ?? '')));
        }
        $actor = $this->context->actor(true);
        $query = $this->context->request()->query->all();
        if (\in_array($operation->getName(), ['calendify_person_catalogue', 'calendify_person_choices'], true)) {
            $query = CatalogueQueryInput::query($this->context->request(), ['after', 'limit']);
            if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '25')) {
                throw new InvalidInput('request.invalid');
            }
            $after = isset($query['after']) ? Identity::fromString($query['after']) : null;
            $limit = (int) ($query['limit'] ?? 25);
            $page = 'calendify_person_choices' === $operation->getName()
                ? $this->people->forPublication(
                    $actor,
                    Identity::fromString((string) ($uriVariables['id'] ?? '')),
                    $after,
                    $limit,
                    'entry',
                )
                : $this->people->catalogue(
                    $actor,
                    Identity::fromString((string) ($uriVariables['publisher'] ?? '')),
                    $after,
                    $limit,
                );

            return PersonPageResource::from($page);
        }
        if ([] !== $query) {
            throw new InvalidInput('request.invalid');
        }
        if ('calendify_person_editing' === $operation->getName()) {
            $this->context->unconditional();
            CatalogueQueryInput::query($this->context->request(), []);
        }
        $person = 'calendify_person_editing' === $operation->getName()
            ? $this->people->editing($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')))
            : $this->people->get($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')));
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $this->state->expose($person);

        return PersonResource::from($person);
    }

    private function profile(Identity $id): PersonProfileResource
    {
        $query = CatalogueQueryInput::query($this->context->request(), ['after', 'limit', 'locale']);
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '25')) {
            throw new InvalidInput('request.invalid');
        }

        return PersonProfileResource::from(
            $this->people->profile(
                $this->context->actor(),
                $id,
                isset($query['after']) ? Identity::fromString($query['after']) : null,
                (int) ($query['limit'] ?? 25),
                $query['locale'] ?? 'en',
            ),
        );
    }
}
