<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Definition;

use Calendify\Core\Api\Exception\InvalidInput;
use DateTimeImmutable;
use DateTimeZone;

/** Closed supported RFC5545 subset. Library grammar never enlarges the supported application contract. */
final readonly class RecurrenceRule
{
    public const array FREQUENCIES = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    public function __construct(
        public string $frequency,
        public int $interval = 1,
        public ?int $count = null,
        public ?string $until = null,
    ) {
        if (!\in_array($frequency, self::FREQUENCIES, true) || $interval < 1 || $interval > 366) {
            throw new InvalidInput('time.unsupported_recurrence');
        }
        $this->validateEnd();
    }

    private function validateEnd(): void
    {
        $count = $this->count;
        $until = $this->until;
        if ((null !== $count && null !== $until) || (null !== $count && ($count < 1 || $count > 1000000))) {
            throw new InvalidInput('time.unsupported_recurrence');
        }
        if (null !== $until) {
            $this->untilDate();
        }
    }

    public function untilDate(): ?DateTimeImmutable
    {
        if (null === $this->until) {
            return null;
        }
        $format = 8 === \strlen($this->until) ? 'Ymd' : 'Ymd\THis\Z';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $this->until, new DateTimeZone('UTC'));
        if (false === $date || $date->format($format) !== $this->until || (int) $date->format('Y') < 1000) {
            throw new InvalidInput('time.invalid_recurrence_until');
        }

        return $date;
    }

    public static function fromString(string $rrule): self
    {
        if (\strlen($rrule) > 160) {
            throw new InvalidInput('time.unsupported_recurrence');
        }
        $parts = [];
        foreach (explode(';', $rrule) as $clause) {
            if (!preg_match('/\A(FREQ|INTERVAL|COUNT|UNTIL)=([A-Z0-9]+)\z/', $clause, $match)
                || isset($parts[$match[1]])) {
                throw new InvalidInput('time.unsupported_recurrence');
            }
            $parts[$match[1]] = $match[2];
        }
        foreach (['INTERVAL', 'COUNT'] as $key) {
            if (isset($parts[$key]) && !preg_match('/\A[1-9][0-9]{0,6}\z/', $parts[$key])) {
                throw new InvalidInput('time.unsupported_recurrence');
            }
        }

        return new self(
            $parts['FREQ'] ?? '',
            (int) ($parts['INTERVAL'] ?? 1),
            isset($parts['COUNT']) ? (int) $parts['COUNT'] : null,
            $parts['UNTIL'] ?? null,
        );
    }

    public function value(): string
    {
        return 'FREQ=' . $this->frequency . ';INTERVAL=' . $this->interval
            . (null === $this->count ? '' : ';COUNT=' . $this->count) . (null === $this->until
                ? ''
                : ';UNTIL=' . $this->until);
    }
}
