<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Definition;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Calendify\Core\Shared\Time\TimeDataVersion;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Shared immutable typed relative definition. Civil days precede elapsed placement seconds. */
final readonly class RelativeTimeDefinition
{
    private function __construct(
        private int $days,
        private string $shape,
        private ?int $duration,
        private ?string $clock = null,
        private string $durationMode = 'wall',
        private FoldPolicy $fold = FoldPolicy::Reject,
        private FoldPolicy $endFold = FoldPolicy::Later,
        private string $gap = 'reject',
    ) {
        if ($days < 0 || $days > 2147483647) {
            throw new InvalidInput('time.invalid_relative_offset');
        }
    }

    /** One-time conversion keeps the same relative/civil/DST rules; no context binding is stored. */
    public function resolveFixed(CivilDate $anchor, string $timezone): FixedTimeDefinition
    {
        $version = (new TimeDataVersion())->current();
        $time = $this->resolve($anchor, $timezone, 0, 0);
        if (null === $time) {
            throw new OperationFailed(
                'time.context_occurrence_unavailable',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'time.context_occurrence_unavailable',
            );
        }
        if ('zoned' !== $time->shape) {
            return FixedTimeDefinition::date((string) $time->startDate, $time->endDate, 'unknown' === $time->shape);
        }
        $zone = (new LocalTimeResolver())->timezone($timezone);
        $start = (new DateTimeImmutable($time->startUtc . ' UTC'))->setTimezone($zone)->format('Y-m-d\TH:i:s.u');
        $end = null === $time->endUtc
            ? null
            : (new DateTimeImmutable($time->endUtc . ' UTC'))
                ->setTimezone($zone)->format('Y-m-d\TH:i:s.u');
        $fixed = FixedTimeDefinition::zoned($start, $end, $timezone, $this->fold, $this->endFold, $this->durationMode);
        if ($version !== $fixed->sourceTimeVersion()) {
            throw new OperationFailed('time.data_changed_during_resolution');
        }

        return $fixed;
    }

    public function resolve(
        CivilDate $anchor,
        string $timezone,
        int $placementDays,
        int $placementSeconds,
    ): ?OccurrenceTime {
        if ($placementDays < 0 || $placementDays > 17179869176 || $placementSeconds < -17179869184
            || $placementSeconds > 17179869176) {
            throw new InvalidInput('time.invalid_anchor');
        }
        $date = $anchor->plusDays($placementDays + $this->days);
        if ('zoned' !== $this->shape) {
            if (0 !== $placementSeconds) {
                throw new OperationFailed('time.date_seconds_unsupported');
            }
            $time = OccurrenceTime::date(
                (string) $date,
                null === $this->duration ? null : (string) $date->plusDays($this->duration),
                'unknown' === $this->shape,
            );
        } else {
            $time = $this->zonedTime($date, $timezone, $placementSeconds);
        }

        return $time;
    }

    public static function date(int $days, ?int $durationDays = 1, bool $unknown = false): self
    {
        if ((null === $durationDays && !$unknown)
            || (null !== $durationDays
                && ($durationDays < 1
                    || $durationDays > 2147483647))) {
            throw new InvalidInput('time.invalid_relative_duration');
        }

        return new self($days, $unknown ? 'unknown' : 'date', $durationDays);
    }

    private function zonedTime(CivilDate $date, string $timezone, int $seconds): ?OccurrenceTime
    {
        $resolver = new LocalTimeResolver();
        try {
            $from = $resolver->resolve((string) $date . 'T' . $this->clock, $timezone, $this->fold);
            $from = $from->modify(sprintf('%+d seconds', $seconds));
            $until = $this->end($from, $timezone, $resolver);

            return OccurrenceTime::utc($from->format('Y-m-d H:i:s.u'), $until?->format('Y-m-d H:i:s.u'));
        } catch (InvalidArgumentException $failure) {
            if ('skip' === $this->gap && 'time.gap' === $failure->getMessage()) {
                return null;
            }
            throw $failure;
        }
    }

    private function end(DateTimeImmutable $from, string $timezone, LocalTimeResolver $resolver): ?DateTimeImmutable
    {
        if (null === $this->duration) {
            return null;
        }
        if ('elapsed' === $this->durationMode) {
            return $from->modify('+' . $this->duration . ' seconds');
        }
        $local = $from->setTimezone($resolver->timezone($timezone))->format('Y-m-d\TH:i:s.u');
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $local, new DateTimeZone('UTC'));
        if (false === $naive) {
            throw new InvalidInput('time.invalid_local');
        }
        $end = $naive->modify('+' . $this->duration . ' seconds')->format('Y-m-d\TH:i:s.u');

        return $resolver->resolve($end, $timezone, $this->endFold);
    }

    public static function zoned(
        int $days,
        string $clock,
        ?int $durationSeconds = null,
        string $durationMode = 'wall',
        FoldPolicy $fold = FoldPolicy::Reject,
        FoldPolicy $endFold = FoldPolicy::Later,
        string $gap = 'reject',
    ): self {
        if (!preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?\z/', $clock)) {
            throw new InvalidInput('time.invalid_relative_clock');
        }
        if (!\in_array($durationMode, ['wall', 'elapsed'], true) || !\in_array($gap, ['skip', 'reject'], true)
            || (null !== $durationSeconds && ($durationSeconds < 1 || $durationSeconds > 4294967295))) {
            throw new InvalidInput('time.invalid_relative_duration');
        }
        $clock = str_contains($clock, '.') ? str_pad($clock, 15, '0') : $clock . '.000000';

        return new self($days, 'zoned', $durationSeconds, $clock, $durationMode, $fold, $endFold, $gap);
    }

    /** No UTC bounds are precomputed; resolution uses the current run zone/time data. */
    public function sourceTimeVersion(): string
    {
        return (new TimeDataVersion())->current();
    }

    public function digest(string $timeDataVersion): string
    {
        return hash('sha256', serialize([$this->columns(), $this->parameters(), $timeDataVersion]), true);
    }

    /** @return array<string,string|null> Shared authoritative relative-rule layout. */
    public function columns(): array
    {
        return [
            'shape' => 'relative',
            'offset_days' => (string) $this->days,
            'duration_seconds' => 'zoned' === $this->shape && null !== $this->duration ? (string) $this->duration
                : null,
            'duration_mode' => $this->durationMode,
            'fold_policy' => $this->fold->value,
            'end_fold_policy' => $this->endFold->value,
            'gap_policy' => $this->gap,
        ];
    }

    public function parameters(): string
    {
        $data = ['shape' => $this->shape];
        if ('zoned' === $this->shape) {
            $data['clock'] = $this->clock;
        } else {
            $data['durationDays'] = $this->duration;
        }

        return json_encode(['schema' => 'urn:calendify:payload:time-relative:1', 'data' => $data],
            \JSON_THROW_ON_ERROR,
        );
    }
}
