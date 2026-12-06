<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Civil;

use Calendify\Core\Api\Exception\InvalidInput;
use DateTimeImmutable;
use DateTimeZone;
use Stringable;

/** Gregorian DATE, independent of viewer timezone. Supported SQL range 1000..9999. */
final readonly class CivilDate implements Stringable
{
    private function __construct(private DateTimeImmutable $value) {}

    public function plusDays(int $days): self
    {
        return self::fromString($this->value->modify(sprintf('%+d days', $days))->format('Y-m-d'));
    }

    public static function fromString(string $value): self
    {
        if (!preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value)) {
            throw new InvalidInput('time.invalid_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new InvalidInput('time.invalid_date');
        }

        return new self($date);
    }

    /** Calendar months clamp to the destination month's last day, preserving DATE truth. */
    public function plusMonths(int $months): self
    {
        $month = $this->value->modify('first day of this month')->modify(sprintf('%+d months', $months));
        $day = min((int) $this->value->format('d'), (int) $month->format('t'));

        return self::fromString($month->format('Y-m-') . sprintf('%02d', $day));
    }

    public function daysUntil(self $until): int
    {
        return (int) $this->value->diff($until->value)->format('%r%a');
    }

    public function __toString(): string
    {
        return $this->value->format('Y-m-d');
    }
}
