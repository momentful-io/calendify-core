<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Accounts\Http\State\SocialProvidersProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/social/providers',
        stateless: false,
        name: 'calendify_social_providers',
        provider: SocialProvidersProvider::class,
        extraProperties: ['documentation' => ['security' => 'public']],
        openapi: new Operation(
            description: 'Configured public provider/signup policy and browser-bound start CSRF tokens. HTTPS and protected anonymous browser state required; no account/session authority. Private/no-store.',
        ),
    ),
], paginationEnabled: false)]
final readonly class SocialProvidersResource
{
    /** @param list<SocialProviderResource> $providers */
    public function __construct(public array $providers) {}
}
