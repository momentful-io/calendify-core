<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** Catalogue validators never confer authority; Core repeats current permissions and CAS. */
final readonly class CategoryPreconditions
{
    public function __construct(private ApiContext $context) {}

    /** Parse the supplied aggregate revision without reading the catalogue object. */
    public function versionFor(Identity $id): string
    {
        $request = $this->context->request();
        if ([] !== $request->query->all() || $request->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }

        return EntityTags::expectedVersion($request->headers->get('If-Match'), 'category', $id);
    }

    public function expose(Category $category): void
    {
        $request = $this->context->request();
        $request->attributes->set('_calendify_write_etag', $this->tag($category));
        $request->attributes->set('_calendify_resource', (string) $category->id);
    }

    public function tag(Category $category): string
    {
        return EntityTags::aggregateTag('category', $category->id, $category->version);
    }
}
