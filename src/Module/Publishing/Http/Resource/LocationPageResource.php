<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\LocationPage;
use Calendify\Core\Module\Publishing\Http\State\LocationProcessor;
use Calendify\Core\Module\Publishing\Http\State\LocationProvider;

#[ApiResource(operations: [
    new Get(uriTemplate: '/publishers/{publisher}/locations', uriVariables: [
        'publisher' => new Link(
            parameterName: 'publisher', fromClass: self::class, identifiers: ['publisher'],
        ),
    ], name: 'calendify_location_catalogue', provider: LocationProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Locations of one publisher\'s catalogue, subject to the current account\'s authority. Requires a bearer token.',
        )),
    new Post(
        uriTemplate: '/publishers/{publisher}/locations',
        input: LocationInput::class,
        output: LocationResource::class,
        read: false,
        processor: LocationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/publishers/{publisher}/locations/bulk',
        description: 'Create1..500 entries with required creation UUIDs. Requires current location.manage; existing identities conflict and never update. The whole request commits or rolls back together. Recover uncertain outcomes with currently authorized reads. No query or entity precondition headers. Private/no-store.',
        validationContext: ['groups' => ['catalogue.bulk']],
        input: LocationBulkInput::class,
        output: LocationPageResource::class,
        read: false,
        processor: LocationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class LocationPageResource
{
    /** @param list<LocationResource> $items */
    public function __construct(
        public string $publisher,
        public array $items,
        public ?string $nextAfter,
        public bool $canManage,
    ) {}

    public static function from(LocationPage $page): self
    {
        return new self(
            (string) $page->publisher,
            array_map(LocationResource::from(...), $page->items),
            null === $page->nextAfter ? null : (string) $page->nextAfter,
            $page->canManage,
        );
    }
}
