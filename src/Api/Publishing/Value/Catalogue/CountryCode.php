<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;
use Stringable;
use Symfony\Component\Intl\Countries;

/** Canonical reference code from installed maintained country data, not an arbitrary label or enum. */
final readonly class CountryCode implements Stringable
{
    public function __construct(public string $value)
    {
        if (!preg_match('/\A[A-Z]{2}\z/', $value) || !Countries::exists($value)) {
            throw new InvalidInput('location.invalid_country');
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
