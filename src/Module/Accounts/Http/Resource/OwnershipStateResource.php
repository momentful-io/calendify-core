<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipState;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\State\OwnershipProcessor;
use Calendify\Core\Module\Accounts\Http\State\OwnershipProvider;

#[ApiResource(operations: [
    new Get(uriTemplate: '/ownership/{kind}/{id}', provider: OwnershipProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'transport.ownership.read.description']]),
    new Get(
        uriTemplate: '/ownership/{kind}/{id}/roles',
        output: OwnershipRolePageResource::class,
        provider: OwnershipProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'transport.ownership.read.description']],
    ),
    new Post(
        uriTemplate: '/ownership/{kind}/{id}/proposals',
        status: 201,
        input: OwnershipProposalInput::class,
        output: OwnershipOfferResource::class,
        read: false,
        processor: OwnershipProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.ownership.consent.description']],
    ),
    new Post(
        uriTemplate: '/ownership/{kind}/{id}/reconcile',
        status: 201,
        input: OwnershipReconciliationInput::class,
        output: OwnershipOfferResource::class,
        read: false,
        processor: OwnershipProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.ownership.consent.description']],
    ),
    new Post(
        uriTemplate: '/ownership/{kind}/{id}/leave',
        status: 200,
        input: OwnershipLeaveInput::class,
        read: false,
        processor: OwnershipProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.ownership.consent.description']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class OwnershipStateResource
{
    /** @param list<string> $owners Direct owners; the assigned publisher remains an editorial ownership space. */
    public function __construct(
        public string $kind,
        public string $id,
        public string $version,
        public string $resourceVersion,
        public bool $resolved,
        public array $owners,
    ) {}

    public static function from(OwnershipState $state): self
    {
        return new self(
            $state->target->kind,
            (string) $state->target->id,
            $state->version,
            $state->resourceVersion,
            $state->resolved,
            array_map(static fn(Identity $id): string => (string) $id, $state->owners),
        );
    }
}
