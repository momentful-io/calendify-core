<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Window;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use DateTimeZone;

/** Requested viewer dates, exact UTC domain and a bounded positive cache-coverage domain. */
final readonly class ViewerWindow
{
    private function __construct(
        public ReadWindow $evaluation,
        public DateTimeZone $zone,
        public DateTimeImmutable $utcFrom,
        public DateTimeImmutable $utcUntil,
    ) {}

    public static function create(
        CivilDate $from,
        CivilDate $until,
        DateTimeZone $zone,
        int $maxDays = ReadWindow::DEFAULT_MAX_DAYS,
    ): self {
        $days = $from->daysUntil($until);
        if ($maxDays < 1 || $maxDays > ReadWindow::MAX_DAYS || $days < 1 || $days > $maxDays) {
            throw new InvalidInput('time.invalid_window', fields: ['dateFrom', 'dateUntil']);
        }
        $resolver = new LocalTimeResolver();
        $first = $resolver->startOfDate($from, $zone);
        $last = $resolver->startOfDate($until, $zone);
        if ($last < $first) {
            throw new OperationFailed('time.invalid_viewer_window');
        }
        $minimum = new DateTimeImmutable('1000-01-01T00:00:00Z');
        $maximum = new DateTimeImmutable('9999-12-31T23:59:59.999999Z');
        $cacheFrom = max($minimum, min($first, $maximum->modify('-1 microsecond')));
        $cacheUntil = max($minimum, min($last, $maximum));
        if ($cacheUntil <= $cacheFrom) {
            // A wholly skipped civil date still has DATE truth, but no UTC events.
            $cacheUntil = $cacheFrom->modify('+1 microsecond');
        }

        return new self(new ReadWindow($from, $until, $cacheFrom, $cacheUntil, $maxDays), $zone, $first, $last);
    }

    /**
     * Native DATE and UTC lower bounds at one viewer-order position, including skipped civil dates.
     * No cursor or selection identity enters the temporal model.
     *
     * @return array{date:string,dateTied:bool,utcTied:bool}
     */
    public function seekBoundary(DateTimeImmutable $instant, int $microseconds, string $date): array
    {
        $start = (new LocalTimeResolver())->startOfDate(CivilDate::fromString($date), $this->zone);
        $dateTied = !([$start->getTimestamp(), 0] < [$instant->getTimestamp(), $microseconds]);
        $dateFrom = $dateTied
            ? $date
            : (new DateTimeImmutable($date, new DateTimeZone('UTC')))
                ->modify('+1 day')->format('Y-m-d');

        return [
            'date' => $dateFrom,
            'dateTied' => $dateTied,
            'utcTied' => $instant->setTimezone($this->zone)->format('Y-m-d') === $date,
        ];
    }

    /** Start inside the same half-open viewer window, without changing overlap's default. */
    public function containsStart(OccurrenceTime $time): bool
    {
        return $this->contains($time)
            && ('zoned' === $time->shape
                ? $time->startUtc >= $this->utcFrom->format('Y-m-d H:i:s.u')
                : $time->startDate >= (string) $this->evaluation->dateFrom);
    }

    public function contains(OccurrenceTime $time): bool
    {
        if ('zoned' !== $time->shape) {
            return $time->overlaps($this->evaluation);
        }
        if ($this->utcUntil <= $this->utcFrom) {
            return false;
        }
        $from = $this->utcFrom->format('Y-m-d H:i:s.u');
        $until = $this->utcUntil->format('Y-m-d H:i:s.u');

        return $time->startUtc < $until && (null === $time->endUtc ? $time->startUtc >= $from : $time->endUtc > $from);
    }
}
