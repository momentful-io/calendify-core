<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class LocationDetailsTest extends TestCase
{
    public function testAddressHasOneAuthorityAndCountryCoordinatesStayTyped(): void
    {
        $details = new LocationDetails(
            'Synthetic hall',
            'Example road 2',
            '01234',
            'Invented city',
            country: new CountryCode('DE'),
            latitude: '-90',
            longitude: '180',
        );
        $address = json_decode($details->address(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('01234', $address['data']['postalCode']);
        self::assertSame('Invented city', $address['data']['city']);
        self::assertArrayNotHasKey('country', $address['data']);
        self::assertSame('-90', $details->latitude);
        self::assertSame('DE', $details->country?->value);
    }

    public function testPostalEqualityKeepsLeadingZeroesPunctuationUnicodeAndCountrySpecificRules(): void
    {
        foreach (
            [
                ['GB', 'sw1a 1aa', 'SW1A1AA'],
                ['GB', ' SW1A  1AA ', 'SW1A1AA'],
                ['GB', 'sw1a-1aa', 'SW1A-1AA'],
                ['DE', '01234', '01234'],
                ['DE', 'a B-2', 'a B-2'],
                ['DE', '界É', '界É'],
                ['DE', ' 01234 ', ' 01234 '],
            ] as [$country, $input, $key]
        ) {
            $details = new LocationDetails(label: '', postalCode: $input, country: new CountryCode($country));
            self::assertSame($key, LocationDetails::postalKey($details->country ?? throw new LogicException(), $input));
            self::assertSame(
                $input,
                json_decode($details->address(), true, flags: JSON_THROW_ON_ERROR)['data']['postalCode'],
            );
        }
        foreach (['', '   ', "a\n", str_repeat('1', 33), 'É1'] as $invalid) {
            try {
                LocationDetails::postalKey(new CountryCode('GB'), $invalid);
                self::fail('Invalid or unsupported postal equality cannot become an empty/wildcard criterion.');
            } catch (InvalidArgumentException $failure) {
                self::assertContains(
                    $failure->getMessage(),
                    [
                        'catalogue.invalid_postal_code',
                        'catalogue.unsupported_postal_normalization',
                        'location.invalid_text',
                    ],
                );
            }
        }
    }

    public function testEmptyMalformedOversizedOrOutOfRangeInputsRefuse(): void
    {
        foreach (
            [
                [],
                ['label' => "a\n"],
                ['city' => str_repeat('界', 129)],
                ['label' => 'X', 'latitude' => '1'],
                ['latitude' => '90.0000001', 'longitude' => '0'],
                ['latitude' => '0', 'longitude' => '181'],
                ['latitude' => 'NaN', 'longitude' => '0'],
                ['latitude' => '1e1', 'longitude' => '0'],
                ['latitude' => '0.12345678', 'longitude' => '0'],
            ] as $input
        ) {
            try {
                new LocationDetails(...($input + ['label' => '']));
                self::fail('Invalid authored location accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringStartsWith('location.', $failure->getMessage());
            }
        }
    }
}
