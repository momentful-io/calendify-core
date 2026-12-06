<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;

/** Authored address data; country and coordinates remain typed rather than JSON references. */
final readonly class LocationDetails
{
    /** Replace the complete place details with an explicit primary label and optional address values. */
    public function __construct(
        public string $label,
        public string $street = '',
        public string $postalCode = '',
        public string $city = '',
        public string $region = '',
        public ?CountryCode $country = null,
        public ?string $latitude = null,
        public ?string $longitude = null,
    ) {
        foreach ([[$label, 255], [$street, 255], [$postalCode, 32], [$city, 128], [$region, 128]] as [$text, $limit]) {
            self::text($text, $limit);
        }
        if ('' === trim($label . $street . $postalCode . $city . $region) && null === $country && null === $latitude) {
            throw new InvalidInput('location.empty');
        }
        if ((null === $latitude) !== (null === $longitude)) {
            throw new InvalidInput('location.invalid_coordinates');
        }
        $this->coordinate($latitude, 90);
        $this->coordinate($longitude, 180);
    }

    private static function text(string $value, int $limit): void
    {
        if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
            || preg_match(
                '/[\x00-\x1f\x7f]/',
                $value,
            )) {
            throw new InvalidInput('location.invalid_text');
        }
    }

    private function coordinate(?string $value, int $maximum): void
    {
        if (null !== $value
            && (!preg_match('/\A-?(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,7})?\z/', $value)
                || abs(
                    (float) $value,
                ) > $maximum)) {
            throw new InvalidInput('location.invalid_coordinates');
        }
    }

    /** Equality policy 1: GB printable ASCII ignores case/spaces; other countries retain exact UTF-8 bytes. */
    public static function postalKey(CountryCode $country, string $value): string
    {
        self::text($value, 32);
        if ('' === trim($value)) {
            throw new InvalidInput('catalogue.invalid_postal_code');
        }
        if ('GB' !== $country->value) {
            return $value;
        }
        if (!preg_match('/\A[\x20-\x7e]+\z/', $value)) {
            throw new InvalidInput('catalogue.unsupported_postal_normalization');
        }

        return strtoupper(str_replace(' ', '', $value));
    }

    public function address(): string
    {
        return json_encode([
            'schema' => 'urn:calendify:payload:location-address:1',
            'data' => [
                'street' => $this->street,
                'postalCode' => $this->postalCode,
                'city' => $this->city,
                'region' => $this->region,
            ],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }
}
