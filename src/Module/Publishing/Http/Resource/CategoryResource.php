<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Module\Publishing\Http\State\CategoryProcessor;
use Calendify\Core\Module\Publishing\Http\State\CategoryProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/categories/{id}/editing',
        name: 'calendify_category_editing',
        provider: CategoryProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.editorial.vocabulary', 'append' => 'publishing.editorial.privateRead']],
    ),
    new Get(uriTemplate: '/categories/{id}', name: 'calendify_category', provider: CategoryProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
        openapi: new Operation(
            description: 'One category, subject to current read permission.',
        )),
    new Patch(
        uriTemplate: '/categories/{id}',
        input: CategoryInput::class,
        read: false,
        processor: CategoryProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'category']],
    ),
    new Delete(uriTemplate: '/categories/{id}', input: false, read: false, processor: CategoryProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'category', 'description' => 'publishing.catalogue.delete.description']]),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class CategoryResource
{
    public function __construct(
        public string $id,
        public ?string $publisher,
        public string $version,
        public CategoryDetailsInput $details,
    ) {}

    public static function from(Category $category): self
    {
        return new self(
            (string) $category->id,
            null === $category->publisher ? null : (string) $category->publisher,
            $category->version,
            new CategoryDetailsInput($category->details->key, $category->details->label, $category->details->labels),
        );
    }
}
