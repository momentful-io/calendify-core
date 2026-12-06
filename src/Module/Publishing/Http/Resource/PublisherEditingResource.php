<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\IdentityAccess\Dto\PublisherEditingContext;
use Calendify\Core\Module\Publishing\Http\State\PublisherEditingProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/editorial/publishers/{id}',
        name: 'calendify_editorial_publisher',
        provider: PublisherEditingProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['editorial_type'], 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Current publisher editing context. Optional type selects an explicit creation preflight; context is allowed only with type and carries a public parent UUID. Core validates installed type, current create/context rights and contextual time capabilities.',
            parameters: [
                new Parameter('context', 'query', schema: ['type' => 'string', 'format' => 'uuid']),
            ],
        ),
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class PublisherEditingResource
{
    /** @param list<EditorialTypeResource> $creatable
     * @param list<string> $publishableTypes
     * @param list<string> $linkableTypes
     * @param list<string> $locatableTypes
     * @param array<string,list<string>> $recurrenceFrequencies
     */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public ?string $name,
        public ?string $version,
        public bool $canRename,
        public array $creatable,
        public array $publishableTypes,
        public array $linkableTypes,
        public array $locatableTypes,
        public ?string $contextVersion,
        public bool $resolveRelativeFromContext,
        public bool $derivePeriodFromMembers,
        public array $recurrenceFrequencies,
    ) {}

    public static function from(PublisherEditingContext $view): self
    {
        return new self(
            (string) $view->id,
            $view->name,
            $view->version,
            $view->canRename,
            array_map(EditorialTypeResource::from(...), $view->creatable),
            $view->publishableTypes,
            $view->linkableTypes,
            $view->locatableTypes,
            $view->contextVersion,
            $view->resolveRelativeFromContext,
            $view->derivePeriodFromMembers,
            $view->recurrenceFrequencies,
        );
    }
}
