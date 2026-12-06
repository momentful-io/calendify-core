<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Shared\Time\LocalTimeResolver;

final readonly class TimeInput
{
    public function __construct(
        public string $shape,
        public ?string $startDate = null,
        public ?string $endDate = null,
        public ?string $localStart = null,
        public ?string $localEnd = null,
        public ?string $timezone = null,
        public string $startFold = 'reject',
        public string $endFold = 'later',
        public string $durationMode = 'wall',
        public ?int $offsetDays = null,
        public ?string $relativeShape = null,
        public ?string $clock = null,
        public ?int $durationDays = null,
        public ?int $durationSeconds = null,
        public string $gapPolicy = 'reject',
        public ?string $rrule = null,
    ) {}

    public function definition(): FixedTimeDefinition|RelativeTimeDefinition|ContextTimeInput
    {
        if ('relative' !== $this->shape
            && ([] !== array_filter(
                [
                    $this->offsetDays,
                    $this->relativeShape,
                    $this->clock,
                    $this->durationDays,
                    $this->durationSeconds,
                ],
                static fn(mixed $value): bool => null !== $value,
            )
                || (null === $this->rrule && 'reject' !== $this->gapPolicy))) {
            throw new InvalidInput('time.conflicting_relative_input');
        }

        $time = match ($this->shape) {
            'date' => $this->date(false),
            'unknown' => $this->date(true),
            'zoned' => $this->zoned(),
            'relative' => $this->relative(),
            default => throw new InvalidInput('time.invalid_shape'),
        };
        if (null === $this->rrule) {
            return $time;
        }
        if (!$time instanceof FixedTimeDefinition) {
            throw new InvalidInput('time.recurrence_requires_absolute_input');
        }

        return $time->withRecurrence(RecurrenceRule::fromString($this->rrule), $this->gapPolicy);
    }

    private function date(bool $unknown): FixedTimeDefinition
    {
        if (null === $this->startDate || null !== $this->localStart || null !== $this->localEnd
            || null !== $this->timezone
            || 'reject' !== $this->startFold
            || 'later' !== $this->endFold
            || 'wall' !== $this->durationMode) {
            throw new InvalidInput('time.invalid_shape');
        }

        return FixedTimeDefinition::date($this->startDate, $this->endDate, $unknown);
    }

    private function zoned(): FixedTimeDefinition|ContextTimeInput
    {
        if (null === $this->localStart || null !== $this->startDate || null !== $this->endDate) {
            throw new InvalidInput('time.invalid_shape');
        }

        if (null === $this->timezone) {
            return new ContextTimeInput(
                $this->localStart, $this->localEnd,
                FoldPolicy::tryFrom($this->startFold) ?? throw new InvalidInput('time.invalid_fold'),
                FoldPolicy::tryFrom($this->endFold) ?? throw new InvalidInput('time.invalid_fold'), $this->durationMode,
            );
        }

        return FixedTimeDefinition::zoned(
            $this->localStart,
            $this->localEnd,
            $this->timezone,
            FoldPolicy::tryFrom($this->startFold) ?? throw new InvalidInput('time.invalid_fold'),
            FoldPolicy::tryFrom($this->endFold) ?? throw new InvalidInput('time.invalid_fold'),
            $this->durationMode,
        );
    }

    private function relative(): RelativeTimeDefinition
    {
        if (null === $this->offsetDays || !\in_array($this->relativeShape, ['date', 'unknown', 'zoned'], true)
            || [] !== array_filter([$this->startDate, $this->endDate, $this->localStart, $this->localEnd],
                static fn(?string $value): bool => null !== $value)) {
            throw new InvalidInput('time.invalid_shape');
        }

        if (null !== $this->timezone) {
            (new LocalTimeResolver())->timezone($this->timezone);
            if ('zoned' !== $this->relativeShape) {
                throw new InvalidInput('time.conflicting_relative_input');
            }
        }

        return 'zoned' === $this->relativeShape
            ? $this->relativeZoned($this->offsetDays)
            : $this->relativeDate(
                $this->offsetDays,
            );
    }

    private function relativeZoned(int $days): RelativeTimeDefinition
    {
        if (null === $this->clock || null !== $this->durationDays) {
            throw new InvalidInput('time.invalid_shape');
        }

        return RelativeTimeDefinition::zoned(
            $days,
            $this->clock,
            $this->durationSeconds,
            $this->durationMode,
            FoldPolicy::tryFrom($this->startFold) ?? throw new InvalidInput('time.invalid_fold'),
            FoldPolicy::tryFrom($this->endFold) ?? throw new InvalidInput('time.invalid_fold'),
            $this->gapPolicy,
        );
    }

    private function relativeDate(int $days): RelativeTimeDefinition
    {
        if (null !== $this->clock || null !== $this->durationSeconds || 'wall' !== $this->durationMode
            || 'reject' !== $this->startFold
            || 'later' !== $this->endFold
            || 'reject' !== $this->gapPolicy) {
            throw new InvalidInput('time.invalid_shape');
        }

        return RelativeTimeDefinition::date($days, $this->durationDays, 'unknown' === $this->relativeShape);
    }
}
