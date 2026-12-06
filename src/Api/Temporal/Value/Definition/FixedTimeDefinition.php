<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Definition;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Calendify\Core\Shared\Time\TimeDataVersion;

/** Authoritative absolute base bounds, optionally repeated; no implicit local-time normalization. */
final readonly class FixedTimeDefinition
{
    /** @param array<string, string|null> $columns */
    private function __construct(
        private array $columns,
        private string $sourceTimeVersion,
        public ?RecurrenceRule $recurrence = null,
    ) {}

    /** Inclusive civil-date input; an absent clock is unknown unless wholeDay is explicit. */
    public static function fromCivilInput(
        string $startDate,
        ?string $startTime = null,
        ?string $endDate = null,
        ?string $endTime = null,
        bool $wholeDay = false,
        ?string $timezone = null,
        FoldPolicy $startFold = FoldPolicy::Reject,
        FoldPolicy $endFold = FoldPolicy::Later,
        string $durationMode = 'wall',
    ): self {
        CivilDate::fromString($startDate);
        if ($wholeDay || null === $startTime) {
            return self::civilDates($startDate, $startTime, $endDate, $endTime, $wholeDay, $durationMode);
        }
        if (null !== $endDate && null === $endTime) {
            throw new InvalidInput('time.end_clock_required');
        }
        $end = null === $endTime ? null : ($endDate ?? $startDate) . 'T' . self::clock($endTime);

        return self::zoned(
            $startDate . 'T' . self::clock($startTime),
            $end,
            $timezone ?? throw new InvalidInput('time.timezone_required'),
            $startFold,
            $endFold,
            $durationMode,
        );
    }

    private static function civilDates(
        string $start,
        ?string $startTime,
        ?string $end,
        ?string $endTime,
        bool $wholeDay,
        string $durationMode,
    ): self {
        if (null !== $startTime || null !== $endTime || 'wall' !== $durationMode) {
            throw new InvalidInput('time.conflicting_date_input');
        }
        $exclusive = null === $end ? null : (string) CivilDate::fromString($end)->plusDays(1);
        if (null !== $end && strcmp($end, $start) < 0) {
            throw new InvalidInput('time.invalid_bounds');
        }

        return self::date($start, $exclusive, !$wholeDay);
    }

    public static function date(string $start, ?string $endExclusive = null, bool $unknownTime = false): self
    {
        $first = CivilDate::fromString($start);
        $end = null === $endExclusive ? ($unknownTime ? null : (string) $first->plusDays(1))
            : (string) CivilDate::fromString($endExclusive);
        if (null !== $end && strcmp($end, $start) <= 0) {
            throw new InvalidInput('time.invalid_bounds');
        }

        return new self([
            'shape' => $unknownTime ? 'unknown' : 'date',
            'start_date' => $start,
            'end_date' => $end,
            'duration_mode' => 'wall',
            'fold_policy' => 'reject',
            'end_fold_policy' => 'later',
            'gap_policy' => 'reject',
        ], (new TimeDataVersion())->current());
    }

    private static function clock(string $value): string
    {
        if (!preg_match('/\A[0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]{1,6})?)?\z/', $value)) {
            throw new InvalidInput('time.invalid_clock');
        }

        return 5 === \strlen($value) ? $value . ':00' : $value;
    }

    public static function zoned(
        string $start,
        ?string $end,
        string $timezone,
        FoldPolicy $startFold = FoldPolicy::Reject,
        FoldPolicy $endFold = FoldPolicy::Later,
        string $durationMode = 'wall',
    ): self {
        $version = (new TimeDataVersion())->current();
        if (!\in_array($durationMode, ['wall', 'elapsed'], true)) {
            throw new InvalidInput('time.invalid_duration_mode');
        }
        $resolver = new LocalTimeResolver();
        $from = $resolver->resolve($start, $timezone, $startFold);
        $until = null === $end ? null : $resolver->resolve($end, $timezone, $endFold);
        if (null !== $until && $until <= $from) {
            throw new InvalidInput('time.invalid_bounds');
        }
        $zone = $resolver->timezone($timezone);

        $localStart = $from->setTimezone($zone)->format('Y-m-d H:i:s.u');
        $localEnd = $until?->setTimezone($zone)->format('Y-m-d H:i:s.u');
        if ('wall' === $durationMode && null !== $localEnd && $localEnd <= $localStart) {
            throw new InvalidInput('time.invalid_wall_bounds');
        }
        if ($version !== (new TimeDataVersion())->current()) {
            throw new OperationFailed('time.data_changed_during_resolution');
        }

        return new self([
            'shape' => 'zoned',
            'local_start' => $localStart,
            'local_end' => $until?->setTimezone($zone)->format('Y-m-d H:i:s.u'),
            'timezone' => $timezone,
            'start_utc' => $from->format('Y-m-d H:i:s.u'),
            'end_utc' => $until?->format('Y-m-d H:i:s.u'),
            'duration_mode' => $durationMode,
            'fold_policy' => $startFold->value,
            'end_fold_policy' => $endFold->value,
            'gap_policy' => 'reject',
        ], $version);
    }

    /** Inclusive end-date convenience, resolved once in the authored zone; never a viewer zone. */
    public function repeating(
        string $frequency,
        int $interval = 1,
        ?int $count = null,
        ?string $endDate = null,
        string $gapPolicy = 'skip',
    ): self {
        $until = null;
        if (null !== $endDate) {
            $date = CivilDate::fromString($endDate);
            $until = str_replace('-', '', (string) $date);
            if ('zoned' === $this->columns['shape']) {
                $resolver = new LocalTimeResolver();
                $until = $resolver
                    ->startOfDate($date->plusDays(1), $resolver->timezone((string) $this->columns['timezone']))->modify(
                        '-1 second',
                    )->format('Ymd\THis\Z');
            }
        }

        return $this->withRecurrence(new RecurrenceRule($frequency, $interval, $count, $until), $gapPolicy);
    }

    /** Repeat these resolved absolute bounds; common evaluator owns original keys and exceptions. */
    public function withRecurrence(RecurrenceRule $rule, string $gapPolicy = 'skip'): self
    {
        if (!\in_array($gapPolicy, ['skip', 'reject'], true)) {
            throw new InvalidInput('time.invalid_gap_policy');
        }

        return new self(array_replace($this->columns, ['rrule' => $rule->value(), 'gap_policy' => $gapPolicy]),
            $this->sourceTimeVersion,
            $rule);
    }

    public function parameters(): string
    {
        return '{"schema":"urn:calendify:payload:time-' . (null === $this->recurrence ? 'fixed' : 'recurrence')
            . ':1","data":{}}';
    }

    /** @return array<string, string|null> */
    public function columns(): array
    {
        return $this->columns;
    }

    public function digest(string $timeDataVersion): string
    {
        return hash(
            'sha256',
            json_encode([$this->provider(), '1', $timeDataVersion, $this->columns],
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
            true,
        );
    }

    public function provider(): string
    {
        return null === $this->recurrence ? FixedRuleProvider::KEY : RecurrenceRuleProvider::KEY;
    }

    public function sourceTimeVersion(): string
    {
        return $this->sourceTimeVersion;
    }
}
