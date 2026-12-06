<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\PublicationState;
use Calendify\Core\Module\Publishing\Http\State\PublicationStateProvider;

#[ApiResource(shortName: 'Publication', operations: [
    new Get(
        uriTemplate: '/publications/{id}',
        openapi: new Operation(
            summary: 'Read visibility and release state',
            description: 'The existing entry/collection UUID identifies its publication state; there is no separate entity. Ordinary current read rights apply. No text, type payload or relationship is returned. No query or GET body is supported.',
        ),
        name: 'calendify_publication_read',
        provider: PublicationStateProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class PublicationResource
{
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $version,
        public string $visibility,
        public string $state,
    ) {}

    public static function from(PublicationState $state): self
    {
        return new self((string) $state->id, $state->version, $state->visibility, $state->state);
    }
}
