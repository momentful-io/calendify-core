<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Module\Accounts\Http\State\ClientTokenProcessor;
use SensitiveParameter;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/client-tokens',
        status: 200,
        input: ClientTokenInput::class,
        read: false,
        processor: ClientTokenProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
],
    denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ClientTokenResource
{
    public function __construct(
        #[SensitiveParameter] public string $access_token,
        public string $token_type,
        public string $expires_at,
    ) {}

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
