<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\ChronologicalTimeRule;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use Sabre\VObject\Recur\RRuleIterator;

/** Immutable rule with a fresh library iterator per read. Library UTC dates express civil intent; Core resolves IANA gaps, folds and wall or elapsed ends, preserving fractional clocks.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class RecurrenceRulePlan implements ChronologicalTimeRule
{
    private DateTimeImmutable $start;
    private ?DateInterval $duration;

    private function __construct(
        private FixedTimeDefinition $base,
        public RecurrenceRule $rule,
        private string $gapPolicy,
    ) {
        $fields = $base->columns();
        $zoned = 'zoned' === $fields['shape'];
        $this->start = new DateTimeImmutable(
            (string) ($zoned ? $fields['local_start'] : $fields['start_date']),
            new DateTimeZone('UTC'),
        );
        $this->duration = $this->duration($fields, $zoned);
        $this->validateUntil($fields, $zoned);
    }

    /** @param array<string,string|null> $fields */
    private function duration(array $fields, bool $zoned): ?DateInterval
    {
        $end = $zoned ? $fields['local_end'] : $fields['end_date'];
        $from = 'elapsed' === $fields['duration_mode'] ? $fields['start_utc'] : $this->start->format('Y-m-d H:i:s.u');
        $until = 'elapsed' === $fields['duration_mode'] ? $fields['end_utc'] : $end;

        return null === $until
            ? null
            : (new DateTimeImmutable((string) $from, new DateTimeZone('UTC')))->diff(
                new DateTimeImmutable($until, new DateTimeZone('UTC')),
            );
    }

    /** @param array<string,string|null> $fields */
    private function validateUntil(array $fields, bool $zoned): void
    {
        if (null !== $this->rule->until && $zoned === (8 === \strlen($this->rule->until))) {
            throw new InvalidInput('time.invalid_recurrence_until_shape');
        }
        if (null !== $this->rule->until && $this->afterUntil(OccurrenceTime::fromColumns($fields))) {
            throw new InvalidInput('time.recurrence_until_before_start');
        }
    }

    private function afterUntil(OccurrenceTime $time): bool
    {
        $until = $this->rule->untilDate();
        if (null === $until) {
            return false;
        }

        return 'zoned' === $time->shape ? substr((string) $time->startUtc, 0, 19) > $until->format('Y-m-d H:i:s')
            : $time->startDate > $until->format('Y-m-d');
    }

    /** @param array<string,string|null> $fields */
    public static function fromFields(array $fields): self
    {
        if ('gregorian' !== ($fields['calendar_key'] ?? null) || 'default' !== ($fields['variant_key'] ?? null)
            || null !== ($fields['offset_days'] ?? null)
            || null !== ($fields['duration_seconds'] ?? null)
            || !\in_array($fields['gap_policy'] ?? null, ['skip', 'reject'], true)) {
            throw new OperationFailed('time.unsupported_recurrence_definition');
        }
        $base = match ($fields['shape'] ?? null) {
            'date', 'unknown' => FixedTimeDefinition::date(
                (string) $fields['start_date'],
                $fields['end_date'],
                'unknown' === $fields['shape'],
            ),
            'zoned' => FixedTimeDefinition::zoned(
                str_replace(' ', 'T', (string) $fields['local_start']),
                null === $fields['local_end'] ? null : str_replace(' ', 'T', $fields['local_end']),
                (string) $fields['timezone'],
                FoldPolicy::from((string) $fields['fold_policy']),
                FoldPolicy::from((string) $fields['end_fold_policy']),
                (string) $fields['duration_mode'],
            ),
            default => throw new OperationFailed('time.unsupported_shape'),
        };

        return new self($base, RecurrenceRule::fromString($fields['rrule'] ?? ''), (string) $fields['gap_policy']);
    }

    public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation
    {
        $this->anchor($anchor);
        $slots = (function () use ($window): Generator {
            foreach ($this->originalsBefore(null, $window->dateUntil, $window->utcUntil) as $slot) {
                if ($slot->time->overlaps($window)) {
                    yield $slot;
                }
            }
        })();

        return new RuleEvaluation($window, $slots, true);
    }

    private function anchor(?RuleAnchor $anchor): void
    {
        if (null !== $anchor && (0 !== $anchor->offsetDays || 0 !== $anchor->offsetSeconds)) {
            throw new OperationFailed(
                'time.fixed_anchor_offset_unsupported',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    public function originalsBefore(?RuleAnchor $anchor, ?CivilDate $dateUntil, ?DateTimeImmutable $utcUntil): iterable
    {
        $this->anchor($anchor);
        $fields = $this->base->columns();
        $zoned = 'zoned' === $fields['shape'];
        $day = $zoned ? $utcUntil?->setTimezone(new DateTimeZone((string) $fields['timezone']))->format('Y-m-d')
            : $dateUntil?->__toString();
        $stop = null === $day ? (new DateTimeImmutable('9999-12-31T00:00:00Z'))->modify('+1 day')
            : new DateTimeImmutable($day, new DateTimeZone('UTC'));
        // A zoned upper instant can lie inside the last candidate's authored civil day.
        if ($zoned && null !== $day) {
            $stop = $stop->modify('+1 day');
        }
        yield from $this->slots($stop, $utcUntil);
    }

    /** @return Generator<int,OccurrenceSlot> */
    private function slots(DateTimeImmutable $stop, ?DateTimeImmutable $utcStop = null): Generator
    {
        [$stop, $utcStop] = $this->cutoff($stop, $utcStop);
        $emitted = 0;
        foreach ($this->candidates($stop) as $candidate) {
            if (null !== $this->rule->count && $emitted >= $this->rule->count) {
                return;
            }
            $time = $this->time($candidate, $utcStop);
            if (null === $time) {
                continue;
            }
            if ($this->afterUntil($time)) {
                return;
            }
            $key = $candidate == $this->start
                ? 'unit'
                : ('zoned' === $time->shape ? 'local:' . $candidate->format(
                    'Y-m-d\TH:i:s.u',
                ) : 'date:' . $candidate->format('Y-m-d'));
            ++$emitted;
            yield new OccurrenceSlot($key, $time);
        }
    }

    /** @return array{DateTimeImmutable,?DateTimeImmutable} */
    private function cutoff(DateTimeImmutable $stop, ?DateTimeImmutable $utcStop): array
    {
        $until = $this->rule->untilDate();
        if (null === $until) {
            return [$stop, $utcStop];
        }
        $fields = $this->base->columns();
        $zoned = 'zoned' === $fields['shape'];
        $boundary = $zoned ? $until->setTimezone(new DateTimeZone((string) $fields['timezone'])) : $until;
        $lastDay = (new DateTimeImmutable($boundary->format('Y-m-d'), new DateTimeZone('UTC')))->modify('+1 day');
        if ($zoned) {
            $utcStop = null === $utcStop ? $until->modify('+1 second') : min($utcStop, $until->modify('+1 second'));
        }

        return [min($stop, $lastDay), $utcStop];
    }

    /** @return Generator<int,DateTimeImmutable> */
    private function candidates(DateTimeImmutable $stop): Generator
    {
        $iterator = new RRuleIterator(
            'FREQ=' . $this->rule->frequency . ';INTERVAL=' . $this->rule->interval,
            $this->start,
        );
        while ($iterator->valid()) {
            $current = $iterator->current();
            if (null === $current) {
                throw new OperationFailed('time.invalid_recurrence_result');
            }
            $candidate = DateTimeImmutable::createFromInterface($current)->setTime(
                (int) $this->start->format('H'),
                (int) $this->start->format('i'),
                (int) $this->start->format('s'),
                (int) $this->start->format('u'),
            );
            if ($candidate >= $stop) {
                return;
            }
            yield $candidate;
            $iterator->next();
        }
    }

    private function time(DateTimeImmutable $candidate, ?DateTimeImmutable $utcStop): ?OccurrenceTime
    {
        $fields = $this->base->columns();
        if ('zoned' !== $fields['shape']) {
            return OccurrenceTime::date(
                $candidate->format('Y-m-d'),
                null === $this->duration
                    ? null
                    : $candidate
                    ->add($this->duration)->format('Y-m-d'),
                'unknown' === $fields['shape'],
            );
        }
        $resolver = new LocalTimeResolver();
        try {
            $start = $resolver->resolve(
                $candidate->format('Y-m-d\TH:i:s.u'),
                (string) $fields['timezone'],
                FoldPolicy::from((string) $fields['fold_policy']),
            );
            if (null !== $utcStop && $start >= $utcStop) {
                return null;
            }
            $end = $this->end($start, $candidate);
        } catch (InvalidArgumentException $failure) {
            if ($this->ignoreGap($failure, $candidate, $utcStop)) {
                return null;
            }
            throw $failure;
        }

        return OccurrenceTime::utc($start->format('Y-m-d H:i:s.u'), $end?->format('Y-m-d H:i:s.u'));
    }

    private function end(DateTimeImmutable $start, DateTimeImmutable $candidate): ?DateTimeImmutable
    {
        if (null === $this->duration) {
            return null;
        }
        $fields = $this->base->columns();
        if ('elapsed' === $fields['duration_mode']) {
            return $start->add($this->duration);
        }

        return (new LocalTimeResolver())->resolve(
            $candidate
                ->add($this->duration)->format('Y-m-d\TH:i:s.u'),
            (string) $fields['timezone'],
            FoldPolicy::from((string) $fields['end_fold_policy']),
        );
    }

    private function ignoreGap(
        InvalidArgumentException $failure,
        DateTimeImmutable $candidate,
        ?DateTimeImmutable $utcStop,
    ): bool {
        if ('time.gap' !== $failure->getMessage()) {
            return false;
        }
        if ('skip' === $this->gapPolicy) {
            return true;
        }
        // A nonexistent clock after the last requested/rule instant cannot affect this output.
        $fields = $this->base->columns();

        return null !== $utcStop
            && $candidate->format('Y-m-d H:i:s.u') >= $utcStop
                ->setTimezone(new DateTimeZone((string) $fields['timezone']))->format('Y-m-d H:i:s.u');
    }

    public function original(?RuleAnchor $anchor, string $originalKey): ?OccurrenceTime
    {
        $this->anchor($anchor);
        if ('unit' === $originalKey) {
            return OccurrenceTime::fromColumns($this->base->columns());
        }
        if (!preg_match(
            '/\A(?:date:|local:)([1-9][0-9]{3}-[0-9]{2}-[0-9]{2})(?:T[0-9:.]+)?\z/',
            $originalKey,
            $match,
        )) {
            return null;
        }
        $date = CivilDate::fromString($match[1]);
        $stop = (new DateTimeImmutable((string) $date, new DateTimeZone('UTC')))->modify('+1 day');
        foreach ($this->slots($stop) as $slot) {
            if ($originalKey === $slot->originalKey) {
                return $slot->time;
            }
        }

        return null;
    }
}
