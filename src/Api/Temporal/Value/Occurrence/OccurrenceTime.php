<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Occurrence;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use DateTimeZone;

/** Common evaluated time shape. DATE truth never becomes a viewer-zone instant. */
final readonly class OccurrenceTime
{
    private function __construct(
        public string $shape,
        public ?string $startDate,
        public ?string $endDate,
        public ?string $startUtc,
        public ?string $endUtc,
    ) {}

    /** @param array<string, string|null> $row */
    public static function fromColumns(array $row): self
    {
        return match ($row['shape']) {
            'date', 'unknown' => self::date(
                $row['start_date'] ?? throw new InvalidInput('time.invalid_shape'),
                $row['end_date'],
                'unknown' === $row['shape'],
            ),
            'zoned' => self::utc($row['start_utc'] ?? throw new InvalidInput('time.invalid_shape'), $row['end_utc']),
            default => throw new OperationFailed('time.unsupported_shape'),
        };
    }

    public static function date(string $start, ?string $end, bool $unknown = false): self
    {
        CivilDate::fromString($start);
        if (null !== $end) {
            CivilDate::fromString($end);
            if ($end <= $start) {
                throw new InvalidInput('time.invalid_bounds');
            }
        }
        if (!$unknown && null === $end) {
            throw new InvalidInput('time.all_day_end_required');
        }

        return new self($unknown ? 'unknown' : 'date', $start, $end, null, null);
    }

    public static function utc(string $start, ?string $end): self
    {
        $start = self::instant($start);
        $end = null === $end ? null : self::instant($end);
        if (null !== $end && $end <= $start) {
            throw new InvalidInput('time.invalid_bounds');
        }

        return new self('zoned', null, null, $start, $end);
    }

    private static function instant(string $value): string
    {
        if (!preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?\z/', $value)) {
            throw new InvalidInput('time.invalid_utc');
        }
        $value = str_contains($value, '.') ? str_pad($value, 26, '0') : $value . '.000000';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d H:i:s.u') !== $value) {
            throw new InvalidInput('time.invalid_utc');
        }

        return $value;
    }

    public function overlaps(ReadWindow $window): bool
    {
        if ('zoned' === $this->shape) {
            $from = $window->utcFrom->format('Y-m-d H:i:s.u');
            $until = $window->utcUntil->format('Y-m-d H:i:s.u');

            return $this->startUtc < $until
                && (null === $this->endUtc
                    ? $this->startUtc >= $from
                    : $this->endUtc > $from);
        }
        $from = (string) $window->dateFrom;
        $until = (string) $window->dateUntil;

        return $this->startDate < $until
            && (null === $this->endDate
                ? $this->startDate >= $from
                : $this->endDate > $from);
    }

    /** Independent DATE/UTC exclusive bounds; null is open in that domain. */
    public function startsBefore(?CivilDate $dateUntil, ?DateTimeImmutable $utcUntil): bool
    {
        return 'zoned' === $this->shape
            ? (null === $utcUntil
                || $this->startUtc < $utcUntil
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'))
            : (null === $dateUntil || $this->startDate < (string) $dateUntil);
    }

    /** Current evaluated facts only; unknown ends never imply an indefinitely live event.
     * @return 'future'|'past'|'live'|'current'|'unknown'
     */
    public function stateAt(DateTimeImmutable $now, string $timezone = 'UTC'): string
    {
        if ('zoned' === $this->shape) {
            $utc = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            if ($this->startUtc > $utc) {
                return 'future';
            }

            return null === $this->endUtc ? 'unknown' : ($this->endUtc <= $utc ? 'past' : 'live');
        }
        $today = $now->setTimezone((new LocalTimeResolver())->timezone($timezone))->format('Y-m-d');
        if ($this->startDate > $today) {
            return 'future';
        }
        if (null !== $this->endDate && $this->endDate <= $today) {
            return 'past';
        }

        return 'date' === $this->shape ? 'current' : 'unknown';
    }

    /** @return array{shape: string, start_date: ?string, end_date: ?string, start_utc: ?string, end_utc: ?string} */
    public function columns(): array
    {
        return [
            'shape' => $this->shape,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'start_utc' => $this->startUtc,
            'end_utc' => $this->endUtc,
        ];
    }
}
