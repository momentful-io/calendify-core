<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Intl\Countries;

final class CountryCodeTest extends TestCase
{
    public function testCanonicalCountriesAndLocalizedReferenceLabelsUseInstalledData(): void
    {
        foreach (['DE', 'PT', 'JP'] as $code) {
            self::assertSame($code, (string) new CountryCode($code));
        }
        self::assertSame('Germany', Countries::getName('DE', 'en'));
        self::assertSame('Deutschland', Countries::getName('DE', 'de'));
    }

    public function testUnknownMalformedOrNoncanonicalCountryNeverBecomesAnInventedReference(): void
    {
        foreach (['', 'de', 'DEU', 'ZZ', 'EU', '日本', 'D E'] as $invalid) {
            try {
                new CountryCode($invalid);
                self::fail('Unknown or malformed code must fail.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('location.invalid_country', $failure->getMessage());
            }
        }
    }
}
