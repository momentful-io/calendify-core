<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Module\Publishing\Http\State\LocationProcessor;
use Calendify\Core\Module\Publishing\Http\State\LocationProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/locations/{id}/editing',
        name: 'calendify_location_editing',
        provider: LocationProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.editorial.vocabulary', 'append' => 'publishing.editorial.privateRead']],
    ),
    new Get(uriTemplate: '/locations/{id}', name: 'calendify_location', provider: LocationProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'One publisher-owned location, subject to current authority. Requires a bearer token.',
        )),
    new Patch(
        uriTemplate: '/locations/{id}',
        input: LocationInput::class,
        read: false,
        processor: LocationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'location']],
    ),
    new Delete(uriTemplate: '/locations/{id}', input: false, read: false, processor: LocationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'location', 'description' => 'publishing.catalogue.delete.description']]),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class LocationResource
{
    public function __construct(
        public string $id,
        public string $publisher,
        public string $version,
        public LocationDetailsInput $address,
    ) {}

    public static function from(Location $location): self
    {
        $details = $location->details;

        return new self(
            (string) $location->id, (string) $location->publisher, $location->version,
            new LocationDetailsInput(
                $details->label,
                $details->street,
                $details->postalCode,
                $details->city,
                $details->region,
                $details->country?->value,
                $details->latitude,
                $details->longitude,
            ),
        );
    }
}
