<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipEditInput;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\WriteState;

/** @implements ProcessorInterface<mixed,MembershipResource> * The relationship adapter combines current HTTP conditions, typed membership values and resource contracts.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MembershipChangeProcessor implements ProcessorInterface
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
    ): MembershipResource {
        $deleting = $operation instanceof Delete;
        $request = $this->context->request();
        if ([] !== $request->query->all() || $request->headers->has('If-None-Match')
            || ($deleting ? '' !== $request->getContent() : !$data instanceof MembershipEditInput)) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $collection = Identity::fromString((string) ($uriVariables['collection'] ?? ''));
        $placement = Identity::fromString((string) ($uriVariables['placement'] ?? ''));
        $version = EntityTags::expectedVersion($request->headers->get('If-Match'), 'publication', $collection);
        $result = $deleting
            ? $this->collections->remove($actor, $collection, $placement, $version)
            : $this->collections->revise(
                $actor,
                $placement,
                new MembershipDraft(
                    $collection,
                    Identity::fromString($data->child),
                    $data->position,
                    $data->offsetDays,
                    $data->offsetSeconds,
                ),
                $version,
            );

        $this->state->expose(new PublicationRevision($collection, $result->collectionVersion));
        $request->attributes->set(
            '_calendify_content_location',
            $this->context->membershipLocation((string) $collection, (string) $result->id),
        );

        return new MembershipResource((string) $result->id, $result->collectionVersion, $result->contentVersion);
    }
}
