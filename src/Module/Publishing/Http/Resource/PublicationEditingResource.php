<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Publishing\Dto\PublicationEditingContext;
use Calendify\Core\Module\Publishing\Http\State\PublicationEditingProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/editorial/publications/{id}',
        name: 'calendify_editorial_publication',
        provider: PublicationEditingProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['editorial_locale'], 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Current editing context and independently admitted authored preview. Manage authority alone never grants preview fields. Optional locale (default en), field=publication (default) or categories for the explicit category-field admission. ETag conditions the publication PATCH; commands recheck current rights and revision.',
            parameters: [
                new Parameter('field', 'query', schema: ['type' => 'string', 'enum' => ['publication', 'categories'], 'default' => 'publication']),
            ],
        ),
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class PublicationEditingResource
{
    /** @param list<EditorialTypeResource> $creatableChildren
     * @param list<string> $recurrenceFrequencies
     */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $version,
        public ?string $title,
        public ?string $titleLocale,
        public ?string $type,
        public ?string $kind,
        public ?string $visibility,
        public ?string $state,
        public bool $canPublish,
        public ?AuthoredResource $preview,
        public bool $canEditWebsite,
        public bool $canEditLocation,
        public bool $canEditPeople,
        public bool $canEditCategories,
        public bool $canUseCategories,
        public bool $canDelete,
        public array $creatableChildren,
        public bool $canEditRooms,
        public bool $resolveRelativeFromContext,
        public array $recurrenceFrequencies,
        public bool $canEditRelations,
        public bool $canUploadPublisherMedia,
    ) {}

    public static function from(PublicationEditingContext $view): self
    {
        return new self(
            (string) $view->id,
            $view->version,
            $view->title,
            $view->titleLocale,
            $view->type,
            $view->kind?->value,
            $view->visibility,
            $view->state,
            $view->canPublish,
            null === $view->preview ? null : AuthoredResource::from($view->preview),
            $view->canEditWebsite,
            $view->canEditLocation,
            $view->canEditPeople,
            $view->canEditCategories,
            $view->canUseCategories,
            $view->canDelete,
            array_map(EditorialTypeResource::from(...), $view->creatableChildren),
            $view->canEditRooms,
            $view->resolveRelativeFromContext,
            $view->recurrenceFrequencies,
            $view->canEditRelations,
            $view->canUploadPublisherMedia,
        );
    }
}
