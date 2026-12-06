<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use DateTimeImmutable;
use DateTimeZone;

/** One request's operation-local DATE map; authored DATE values never become UTC truth. */
final class ViewerOrder
{
    /** @var array<string, DateTimeImmutable> */
    private array $dates = [];

    public function __construct(private readonly DateTimeZone $zone) {}

    /** @return array{int, int, string} Exact seconds, microseconds and civil-date tie */
    public function key(OccurrenceTime $time): array
    {
        if ('zoned' === $time->shape) {
            $instant = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i:s.u',
                $time->startUtc ?? '',
                new DateTimeZone('UTC'),
            );
            if (false === $instant) {
                throw new OperationFailed(
                    'time.invalid_utc',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'request.invalid',
                );
            }

            return [
                $instant->getTimestamp(),
                (int) $instant->format('u'),
                $instant
                    ->setTimezone($this->zone)->format('Y-m-d'),
            ];
        }
        $date = $time->startDate ?? throw new OperationFailed(
            'time.invalid_shape',
            failureKind: FailureKind::InvalidInput,
            failureCode: 'request.invalid',
        );
        if (!isset($this->dates[$date])) {
            $this->dates[$date] = (new LocalTimeResolver())->startOfDate(CivilDate::fromString($date), $this->zone);
        }

        return [$this->dates[$date]->getTimestamp(), 0, $date];
    }
}
