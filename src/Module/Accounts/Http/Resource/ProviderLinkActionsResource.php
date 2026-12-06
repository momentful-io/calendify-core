<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Module\Accounts\Http\State\LinkedProvidersProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/provider-links',
        stateless: false,
        status: 200,
        input: ProviderLinkInput::class,
        output: SocialAuthorizationResource::class,
        read: false,
        processor: LinkedProvidersProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'identity-access.linkedMethods.description']],
    ),
    new Post(
        uriTemplate: '/account/provider-links/{id}/remove',
        status: 204,
        input: ProviderUnlinkInput::class,
        output: false,
        read: false,
        processor: LinkedProvidersProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'identity-access.linkedMethods.description']],
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ProviderLinkActionsResource {}
