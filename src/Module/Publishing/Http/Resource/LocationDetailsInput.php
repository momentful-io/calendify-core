<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;

final readonly class LocationDetailsInput
{
    public function __construct(
        public string $label = '',
        public string $street = '',
        public string $postalCode = '',
        public string $city = '',
        public string $region = '',
        public ?string $country = null,
        public ?string $latitude = null,
        public ?string $longitude = null,
    ) {}

    public function definition(): LocationDetails
    {
        return new LocationDetails(
            $this->label, $this->street, $this->postalCode, $this->city, $this->region,
            null === $this->country ? null : new CountryCode($this->country), $this->latitude, $this->longitude,
        );
    }
}
