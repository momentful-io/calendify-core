<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\CategoryPage;
use Calendify\Core\Module\Publishing\Http\State\CategoryProcessor;
use Calendify\Core\Module\Publishing\Http\State\CategoryProvider;

#[ApiResource(operations: [
    new Get(uriTemplate: '/categories', name: 'calendify_category_global_catalogue', provider: CategoryProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
        openapi: new Operation(
            description: 'Public installation vocabulary of categories. Anonymous access is allowed.',
        )),
    new Post(
        uriTemplate: '/categories',
        input: CategoryInput::class,
        output: CategoryResource::class,
        read: false,
        name: 'calendify_category_global_create',
        processor: CategoryProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Get(
        uriTemplate: '/publishers/{publisher}/categories',
        name: 'calendify_category_catalogue',
        provider: CategoryProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Categories of one publisher\'s vocabulary, subject to the current account\'s authority. Requires a bearer token.',
        ),
    ),
    new Post(
        uriTemplate: '/publishers/{publisher}/categories',
        input: CategoryInput::class,
        output: CategoryResource::class,
        read: false,
        processor: CategoryProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class CategoryPageResource
{
    /** @param list<CategoryResource> $items
     */
    public function __construct(
        public ?string $publisher,
        public array $items,
        public ?string $nextAfter,
        public bool $canManage,
    ) {}

    public static function from(CategoryPage $page): self
    {
        return new self(
            null === $page->publisher ? null : (string) $page->publisher,
            array_map(CategoryResource::from(...), $page->items),
            null === $page->nextAfter ? null : (string) $page->nextAfter,
            $page->canManage,
        );
    }
}
