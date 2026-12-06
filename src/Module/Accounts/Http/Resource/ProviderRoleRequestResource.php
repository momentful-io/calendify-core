<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderRoleRequest;
use Calendify\Core\Module\Accounts\Http\State\ProviderRoleRequestProcessor;
use Calendify\Core\Module\Accounts\Http\State\ProviderRoleRequestProvider;

#[ApiResource(operations: [
    new GetCollection(
        uriTemplate: '/account/provider-role-requests',
        output: ProviderRoleRequestPageResource::class,
        provider: ProviderRoleRequestProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'The current account\'s own requests for the provider (publishing) role. Requires a bearer token.',
        ),
    ),
    new GetCollection(
        uriTemplate: '/provider-role-requests/pending',
        output: ProviderRoleRequestPageResource::class,
        provider: ProviderRoleRequestProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Pending provider-role requests that the current account may review. Requires a bearer token and current review authority.',
        ),
    ),
    new Post(
        uriTemplate: '/account/provider-role-requests',
        status: 200,
        input: ProviderRoleRequestInput::class,
        read: false,
        processor: ProviderRoleRequestProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/account/provider-role-requests/{id}/withdraw',
        status: 200,
        input: false,
        read: false,
        processor: ProviderRoleRequestProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/provider-role-requests/{id}/review',
        status: 200,
        input: ProviderRoleReviewInput::class,
        read: false,
        processor: ProviderRoleRequestProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ProviderRoleRequestResource
{
    public function __construct(
        public string $id,
        public string $account,
        public string $state,
        public string $reason,
        public string $createdAt,
        public ?string $reviewedAt,
    ) {}

    public static function from(ProviderRoleRequest $request): self
    {
        return new self(
            (string) $request->id,
            (string) $request->account,
            $request->state,
            $request->reason,
            $request->createdAt,
            $request->reviewedAt,
        );
    }
}
