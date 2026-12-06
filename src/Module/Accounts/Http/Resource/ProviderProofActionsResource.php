<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Accounts\Http\State\ProviderProofProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/provider-proofs', stateless: false, status: 200, input: ProviderProofStartInput::class,
        output: SocialAuthorizationResource::class, read: false, processor: ProviderProofProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Current social-only human bearer and protected browser state required. Supply link, purpose and expectedVersion from own login-methods. A linked identity is rechecked before and after a fresh exchange. Reuses the configured social callback; pending references never authorize mutations. Local-password accounts must use their current password. No entity condition headers/query fields.',
        ),
    ),
],
    denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ProviderProofActionsResource {}
