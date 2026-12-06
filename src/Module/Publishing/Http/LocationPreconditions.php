<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** One catalogue aggregate write revision; Core checks current authority, CAS and references. */
final readonly class LocationPreconditions
{
    public function __construct(private ApiContext $context) {}

    /** Parse the supplied aggregate revision without reading the catalogue object. */
    public function versionFor(Identity $id): string
    {
        $request = $this->context->request();
        if ([] !== $request->query->all() || $request->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }

        return EntityTags::expectedVersion($request->headers->get('If-Match'), 'location', $id);
    }

    public function expose(Location $location): void
    {
        $request = $this->context->request();
        $request->attributes->set('_calendify_write_etag', $this->tag($location));
        $request->attributes->set('_calendify_resource', (string) $location->id);
    }

    public function tag(Location $location): string
    {
        return EntityTags::aggregateTag('location', $location->id, $location->version);
    }
}
