<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CategoryApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\CategoryPreconditions;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<CategoryResource|CategoryPageResource> */
final readonly class CategoryProvider implements ProviderInterface
{
    public function __construct(
        private CategoryApiInterface $categories,
        private ApiContext $context,
        private CategoryPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CategoryResource
    |CategoryPageResource
    {
        $name = $operation->getName();
        if (\in_array(
            $name,
            [
                'calendify_category_global_catalogue',
                'calendify_category_catalogue',
                'calendify_entry_category_choices',
                'calendify_collection_category_choices',
            ],
            true,
        )) {
            return $this->catalogue((string) $name, $uriVariables);
        }
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        if ('calendify_category_editing' === $operation->getName()) {
            $this->context->unconditional();
            CatalogueQueryInput::query($this->context->request(), []);
        }
        $category = 'calendify_category_editing' === $operation->getName()
            ? $this->categories->editing(
                $this->context->actor(true),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
            )
            : $this->categories->get(
                $this->context->actor(),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
            );
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $this->state->expose($category);

        return CategoryResource::from($category);
    }

    /** @param array<string,mixed> $variables */
    private function catalogue(string $name, array $variables): CategoryPageResource
    {
        [$after, $limit, $global] = $this->paging(
            \in_array($name, ['calendify_entry_category_choices', 'calendify_collection_category_choices'], true),
        );
        $page = match ($name) {
            'calendify_entry_category_choices', 'calendify_collection_category_choices' => $this->categories->forPublication(
                $this->context->actor(true),
                Identity::fromString((string) ($variables['id'] ?? '')),
                $global,
                $after,
                $limit,
                'calendify_entry_category_choices' === $name ? 'entry' : 'collection',
            ),
            'calendify_category_global_catalogue' => $this->categories->catalogue(
                $this->context->actor(),
                null,
                $after,
                $limit,
            ),
            default => $this->categories->catalogue(
                $this->context->actor(true),
                Identity::fromString((string) ($variables['publisher'] ?? '')),
                $after,
                $limit,
            ),
        };

        return CategoryPageResource::from($page);
    }

    /** @return array{?Identity,int,bool} */
    private function paging(bool $choices): array
    {
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), $choices ? ['after', 'limit', 'vocabulary'] : ['after', 'limit'])
            || !\is_string($query['after'] ?? '')
            || !\is_string($query['limit'] ?? '25')
            || !preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '25')) {
            throw new InvalidInput('request.invalid');
        }
        $vocabulary = $query['vocabulary'] ?? 'publisher';
        if (!\in_array($vocabulary, ['publisher', 'global'], true)) {
            throw new InvalidInput('request.invalid');
        }

        return [
            isset($query['after']) ? Identity::fromString($query['after']) : null,
            (int) ($query['limit'] ?? 25),
            'global' === $vocabulary,
        ];
    }
}
