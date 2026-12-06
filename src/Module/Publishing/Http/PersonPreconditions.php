<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** Catalogue validators never confer authority; Core repeats current permissions and CAS. */
final readonly class PersonPreconditions
{
    public function __construct(private ApiContext $context) {}

    /** Parse the supplied aggregate revision without reading the catalogue object. */
    public function versionFor(Identity $id): string
    {
        $request = $this->context->request();
        if ([] !== $request->query->all() || $request->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }

        return EntityTags::expectedVersion($request->headers->get('If-Match'), 'person', $id);
    }

    public function expose(Person $person): void
    {
        $request = $this->context->request();
        $request->attributes->set('_calendify_write_etag', $this->tag($person));
        $request->attributes->set('_calendify_resource', (string) $person->id);
    }

    public function tag(Person $person): string
    {
        return EntityTags::aggregateTag('person', $person->id, $person->version);
    }
}
