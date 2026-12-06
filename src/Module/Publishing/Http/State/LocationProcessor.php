<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\LocationApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\LocationPreconditions;
use Calendify\Core\Module\Publishing\Http\Resource\LocationBulkInput;
use Calendify\Core\Module\Publishing\Http\Resource\LocationInput;
use Calendify\Core\Module\Publishing\Http\Resource\LocationPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\LocationResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed,LocationResource|LocationPageResource|null> */
final readonly class LocationProcessor implements ProcessorInterface
{
    public function __construct(
        private LocationApiInterface $locations,
        private ApiContext $context,
        private LocationPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): LocationResource|LocationPageResource|null {
        $actor = $this->context->actor(true);
        $creating = $this->context->request()->isMethod('POST');
        $this->validateRequest($operation);
        if ($creating && $data instanceof LocationBulkInput) {
            $this->context->unconditional();
            $publisher = Identity::fromString((string) ($uriVariables['publisher'] ?? ''));
            $items = $this->locations->createMany($actor, $publisher, $data->creations());

            return new LocationPageResource(
                (string) $publisher,
                array_map(LocationResource::from(...), $items),
                null,
                true,
            );
        }
        $identity = $data instanceof LocationInput ? $data->creationIdentity($creating) : null;
        if ($creating) {
            $result = $this->locations->create(
                $actor,
                Identity::fromString((string) ($uriVariables['publisher'] ?? '')),
                $this->input($data)->address->definition(),
                $identity,
            );
        } else {
            $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
            $version = $this->state->versionFor($id);
            if ($operation instanceof Delete) {
                $this->locations->delete($actor, $id, $version);

                return null;
            }
            $result = $this->locations->update($actor, $id, $version, $this->input($data)->address->definition());
        }
        $this->state->expose($result);

        return LocationResource::from($result);
    }

    private function validateRequest(Operation $operation): void
    {
        if ([] !== $this->context->request()->query->all()
            || ($operation instanceof Delete
                && '' !== trim(
                    $this->context
                        ->request()->getContent(),
                ))) {
            throw new InvalidInput('request.invalid');
        }
    }

    private function input(mixed $data): LocationInput
    {
        if (!$data instanceof LocationInput) {
            throw new InvalidInput('request.invalid');
        }

        return $data;
    }
}
