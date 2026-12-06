<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Module\Accounts\Http\State\OwnershipProcessor;
use Calendify\Core\Module\Accounts\Http\State\OwnershipProvider;

#[ApiResource(operations: [
    new GetCollection(
        uriTemplate: '/account/ownership-offers',
        output: OwnershipOfferPageResource::class,
        provider: OwnershipProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'transport.ownership.read.description']],
    ),
    new Get(
        uriTemplate: '/account/ownership-offers/{id}',
        name: 'calendify_ownership_offer_read',
        provider: OwnershipProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'transport.ownership.read.description']],
    ),
    new Post(
        uriTemplate: '/account/ownership-offers/{id}/decision',
        status: 200,
        input: OwnershipDecisionInput::class,
        read: false,
        processor: OwnershipProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.ownership.consent.description']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class OwnershipOfferResource
{
    /** @param list<string> $permissions */
    public function __construct(
        public string $id,
        public string $version,
        public string $state,
        public string $kind,
        public string $target,
        public string $proposer,
        public string $recipient,
        public string $mode,
        public string $ownershipVersion,
        public string $resourceVersion,
        public string $roleId,
        public string $roleVersion,
        public string $expiresAt,
        public string $roleLabel,
        public array $permissions,
        public bool $grantCurrent,
    ) {}

    public static function from(OwnershipOffer $offer): self
    {
        return new self(
            (string) $offer->id,
            $offer->version,
            $offer->state,
            $offer->target->kind,
            (string) $offer->target->id,
            (string) $offer->proposer,
            (string) $offer->recipient,
            $offer->mode,
            $offer->ownershipVersion,
            $offer->resourceVersion,
            null === $offer->role ? '' : (string) $offer->role->id,
            null === $offer->role ? '' : $offer->role->version,
            $offer->expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            null === $offer->grant ? '' : $offer->grant->label,
            null === $offer->grant ? [] : $offer->grant->permissions,
            $offer->grantCurrent,
        );
    }
}
