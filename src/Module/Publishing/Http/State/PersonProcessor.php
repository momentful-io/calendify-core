<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\PeopleApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\PersonPreconditions;
use Calendify\Core\Module\Publishing\Http\Resource\PersonBulkInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed,PersonResource|PersonPageResource|null> */
final readonly class PersonProcessor implements ProcessorInterface
{
    public function __construct(
        private PeopleApiInterface $people,
        private ApiContext $context,
        private PersonPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): PersonResource|PersonPageResource|null {
        $actor = $this->context->actor(true);
        $creating = $this->context->request()->isMethod('POST');
        $this->validateRequest($operation);
        if ($creating && $data instanceof PersonBulkInput) {
            $this->context->unconditional();
            $publisher = Identity::fromString((string) ($uriVariables['publisher'] ?? ''));
            $items = $this->people->createMany($actor, $publisher, $data->creations());

            return new PersonPageResource(
                (string) $publisher, array_map(PersonResource::from(...), $items), null, true,
            );
        }
        $identity = $data instanceof PersonInput ? $data->creationIdentity($creating) : null;
        if ($creating) {
            $result = $this->people->create(
                $actor,
                Identity::fromString((string) ($uriVariables['publisher'] ?? '')),
                $this->input($data)->details->definition(),
                $identity,
            );
        } else {
            $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
            $version = $this->state->versionFor($id);
            if ($operation instanceof Delete) {
                $this->people->delete($actor, $id, $version);

                return null;
            }
            $result = $this->people->update($actor, $id, $version, $this->input($data)->details->definition());
        }
        $this->state->expose($result);

        return PersonResource::from($result);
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

    private function input(mixed $data): PersonInput
    {
        if (!$data instanceof PersonInput) {
            throw new InvalidInput('request.invalid');
        }

        return $data;
    }
}
