<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use DateTimeZone;

/** Maintained parent-visible metadata only; DATE and UTC bounds stay distinct and half open. */
final readonly class CollectionPeriod
{
    public function __construct(
        public bool $complete,
        public ?string $dateFrom = null,
        public ?string $dateUntil = null,
        public ?string $startUtc = null,
        public ?string $endUtc = null,
    ) {}

    /** Viewer civil window from maintained bounds; never converts authored DATE truth into an instant.
     * @return array{string,string}|null Half-open dates, or no complete nonempty envelope
     */
    public function viewerBounds(string $timezone): ?array
    {
        if (!$this->complete) {
            return null;
        }
        $zone = (new LocalTimeResolver())->timezone($timezone);
        $from = array_filter(
            [
                $this->dateFrom,
                null === $this->startUtc
                    ? null
                    : (new DateTimeImmutable($this->startUtc . ' UTC'))
                    ->setTimezone($zone)->format('Y-m-d'),
            ],
        );
        $until = [$this->dateUntil];
        if (null !== $this->endUtc) {
            $last = (new DateTimeImmutable($this->endUtc . ' UTC'))
                ->modify('-1 microsecond')->setTimezone($zone)->format('Y-m-d');
            $until[] = (string) CivilDate::fromString($last)->plusDays(1);
        }
        $until = array_filter($until);

        return [] === $from || [] === $until ? null : [min($from), max($until)];
    }

    /** Overall envelope, including gaps, follows the parent-visible period policy. */
    public function activeAt(DateTimeImmutable $now, string $timezone): bool
    {
        if (!$this->complete) {
            return false;
        }
        $today = $now->setTimezone((new LocalTimeResolver())->timezone($timezone))->format('Y-m-d');
        $utc = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $started = (null !== $this->dateFrom && $this->dateFrom <= $today)
            || (null !== $this->startUtc
                && $this->startUtc <= $utc);
        $notEnded = (null !== $this->dateUntil && $this->dateUntil > $today)
            || (null !== $this->endUtc
                && $this->endUtc > $utc);

        return $started && $notEnded;
    }
}
