<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CollectionApiInterface as Collections;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipInput;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\WriteState;

/** @implements ProcessorInterface<mixed, MembershipResource> */
final readonly class MembershipProcessor implements ProcessorInterface
{
    public function __construct(private Collections $members, private ApiContext $context, private WriteState $state) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): MembershipResource {
        if (!$data instanceof MembershipInput || [] !== $this->context->request()->query->all()
            || $this->context->request()->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $collection = Identity::fromString((string) ($uriVariables['collection'] ?? ''));
        $result = $this->members->attach(
            $actor,
            Identity::fromString($data->requestId),
            new MembershipDraft(
                $collection,
                Identity::fromString($data->child),
                $data->position,
                $data->offsetDays,
                $data->offsetSeconds,
            ),
            EntityTags::expectedVersion($this->context->request()->headers->get('If-Match'), 'publication', $collection),
        );

        $this->state->expose(new PublicationRevision($collection, $result->collectionVersion));
        $this->context->request()->attributes->set(
            '_calendify_content_location',
            $this->context->membershipLocation((string) $collection, (string) $result->id),
        );
        $this->context->request()->attributes->set(
            '_calendify_location',
            $this->context->membershipLocation((string) $collection, (string) $result->id),
        );

        return new MembershipResource((string) $result->id, $result->collectionVersion);
    }
}
