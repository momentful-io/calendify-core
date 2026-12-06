<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Accounts\Http\State\SocialAuthorizationProcessor;
use SensitiveParameter;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/social/{provider}/start',
        requirements: ['provider' => '[a-z][a-z0-9._-]{0,95}'],
        stateless: false,
        status: 200,
        input: SocialStartInput::class,
        read: false,
        name: 'calendify_social_start',
        processor: SocialAuthorizationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
        openapi: new Operation(
            description: 'HTTPS browser-bound social start. Supply the provider-specific start_token and any configured new-account CAPTCHA. Returns a trusted provider authorization URL; no account authority is accepted from input.',
        ),
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class SocialAuthorizationResource
{
    public function __construct(#[SensitiveParameter] public string $authorization_url) {}
}
