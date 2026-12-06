<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Window;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use DateTimeImmutable;

/** Finite half-open bounds in both time domains; validated before discovery. */
final readonly class ReadWindow
{
    /** Finite supported SQL DATE domain; application readers still supply their own narrower bound. */
    public const int MAX_DAYS = 3287181;
    public const int DEFAULT_MAX_DAYS = 366;

    public function __construct(
        public CivilDate $dateFrom,
        public CivilDate $dateUntil,
        public DateTimeImmutable $utcFrom,
        public DateTimeImmutable $utcUntil,
        int $maxDays = self::DEFAULT_MAX_DAYS,
    ) {
        $days = $dateFrom->daysUntil($dateUntil);
        if ($maxDays < 1 || $maxDays > self::MAX_DAYS || $days < 1 || $days > $maxDays || $utcUntil <= $utcFrom
            || self::exceedsUtcLimit($utcFrom, $utcUntil, ($maxDays + 2) * 86400)) {
            throw new InvalidInput('time.invalid_window', fields: ['dateFrom', 'dateUntil']);
        }
        if ('+00:00' !== $utcFrom->format('P') || '+00:00' !== $utcUntil->format('P')) {
            throw new InvalidInput('time.non_utc_window');
        }
    }

    private static function exceedsUtcLimit(DateTimeImmutable $from, DateTimeImmutable $until, int $limitSeconds): bool
    {
        $seconds = $until->getTimestamp() - $from->getTimestamp();

        return $seconds > $limitSeconds || ($seconds === $limitSeconds && $until->format('u') > $from->format('u'));
    }

    public function contains(self $other): bool
    {
        return strcmp((string) $this->dateFrom, (string) $other->dateFrom) <= 0
            && strcmp((string) $this->dateUntil, (string) $other->dateUntil) >= 0
            && $this->utcFrom <= $other->utcFrom
            && $this->utcUntil >= $other->utcUntil;
    }
}
