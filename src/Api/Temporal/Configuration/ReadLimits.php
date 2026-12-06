<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use DateTimeImmutable;

/** Trusted host policy for ordinary Library/REST reads; never request-controlled. */
final readonly class ReadLimits
{
    public int $defaultWindowDays;

    public function __construct(
        public int $maxWindowDays = ReadWindow::DEFAULT_MAX_DAYS,
        int $defaultWindowDays = OccurrenceQuery::DEFAULT_DAYS,
    ) {
        if ($maxWindowDays < 1 || $maxWindowDays > ReadWindow::MAX_DAYS || $defaultWindowDays < 1
            || $defaultWindowDays > ReadWindow::MAX_DAYS) {
            throw new InvalidInput('configuration.invalid_read_limits');
        }
        $this->defaultWindowDays = min($defaultWindowDays, $maxWindowDays);
    }

    public function upcoming(DateTimeImmutable $now, string $timezone = 'UTC', string $locale = 'en'): OccurrenceQuery
    {
        return OccurrenceQuery::upcoming($now, $timezone, $locale, $this->defaultWindowDays);
    }
}
