<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\RoomInput;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;
use Calendify\Core\Shared\Http\WriteState;

/** @implements ProcessorInterface<mixed,WriteAcknowledgement> */
final readonly class RoomProcessor implements ProcessorInterface
{
    public function __construct(
        private CollectionApiInterface $collections,
        private ApiContext $context,
        private WriteState $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): WriteAcknowledgement {
        if (!$data instanceof RoomInput || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $result = $this->collections->setRoom(
            $actor,
            $id,
            EntityTags::expectedVersion($this->context->request()->headers->get('If-Match'), 'publication', $id),
            Identity::fromString($data->locationId),
            $data->liveStreamUrl,
            $data->remove,
        );
        $this->state->expose($result);

        return new WriteAcknowledgement((string) $result->id, $result->version);
    }
}
