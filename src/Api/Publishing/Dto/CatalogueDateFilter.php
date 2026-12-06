<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use LogicException;

/** Inclusive day/range or explicit open-from/exclusive-before criterion in the viewer timezone. */
final readonly class CatalogueDateFilter
{
    public function __construct(
        public ?string $from = null,
        public ?string $through = null,
        public string $timezone = 'UTC',
        public string $mode = 'overlap',
        public ?string $before = null,
    ) {
        $this->selection();
        $first = CivilDate::fromString((string) ($from ?? $before));
        if (null !== $through) {
            $days = $first->daysUntil(CivilDate::fromString($through)->plusDays(1));
            if ($days < 1 || $days > ReadWindow::MAX_DAYS) {
                throw new InvalidInput('catalogue.invalid_dates');
            }
        }
        (new LocalTimeResolver())->timezone($timezone);
    }

    private function selection(): void
    {
        if (!\in_array($this->mode, ['overlap', 'starts'], true) || (null === $this->from && null === $this->before)
            || (null !== $this->before && (null !== $this->from || null !== $this->through))) {
            throw new InvalidInput('catalogue.invalid_dates');
        }
    }

    /** Finite source-capture/zone normalization only; never an open criterion's evaluation horizon. */
    public function boundaryWindow(int $maxDays = ReadWindow::MAX_DAYS): ViewerWindow
    {
        if (!$this->oneSided()) {
            return $this->window($maxDays);
        }
        $date = CivilDate::fromString($this->from ?? $this->before ?? '');
        $first = '9999-12-31' === (string) $date ? $date->plusDays(-1) : $date;

        return ViewerWindow::create(
            $first,
            $first->plusDays(1),
            (new LocalTimeResolver())->timezone($this->timezone),
            $maxDays,
        );
    }

    public function oneSided(): bool
    {
        return null === $this->through;
    }

    public function window(int $maxDays = ReadWindow::MAX_DAYS): ViewerWindow
    {
        if ($this->oneSided()) {
            throw new LogicException('catalogue.open_criterion_has_no_finite_window');
        }

        return ViewerWindow::create(
            CivilDate::fromString((string) $this->from),
            CivilDate::fromString((string) $this->through)->plusDays(1),
            (new LocalTimeResolver())->timezone($this->timezone),
            $maxDays,
        );
    }

    public function matches(OccurrenceTime $time, ViewerWindow $window): bool
    {
        if ($this->oneSided()) {
            return $this->openMatch($time, $window);
        }
        if (!$window->contains($time)) {
            return false;
        }
        if ('overlap' === $this->mode) {
            return true;
        }

        return 'zoned' === $time->shape ? $time->startUtc >= $window->utcFrom->format('Y-m-d H:i:s.u')
            : $time->startDate >= $this->from;
    }

    private function openMatch(OccurrenceTime $time, ViewerWindow $window): bool
    {
        $date = $this->from ?? $this->before ?? '';
        $instant = $this->boundaryInstant($window);
        if (null !== $this->before) {
            return $time->startsBefore(CivilDate::fromString($this->before), $instant);
        }
        $zoned = 'zoned' === $time->shape;
        $start = $zoned ? $time->startUtc : $time->startDate;
        $end = $zoned ? $time->endUtc : $time->endDate;
        $from = $zoned ? $instant->format('Y-m-d H:i:s.u') : $date;

        return 'starts' === $this->mode || null === $end ? $start >= $from : $end > $from;
    }

    /** The exact midnight boundary, including the supported model's last civil date. */
    public function boundaryInstant(ViewerWindow $window): DateTimeImmutable
    {
        return (string) $window->evaluation->dateFrom === ($this->from ?? $this->before) ? $window->utcFrom
            : $window->utcUntil;
    }

    /** @return array{?string,?string,string,string,?string} */
    public function context(): array
    {
        return [$this->from, $this->through, $this->timezone, $this->mode, $this->before];
    }
}
