<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use InvalidArgumentException;

/** Conservative elapsed-unit civil envelopes from the same installed IANA transitions as evaluation.
 * @internal
 */
final class ZonedRelativeWindow
{
    /** @var array<string,array{int,int}|null> */
    private array $envelopes = [];

    public function __construct(private readonly ReadWindow $window) {}

    /** Coarse SQL day envelope; the row-specific duration is subtracted by SQL.
     * Include a wall-duration offset change as well as an unsigned 32-bit duration.
     * This includes historical/date-line offsets without depending on SQL timezone tables.
     *
     * @return array{string,string}|null
     */
    public function sqlDayBounds(string $zone): ?array
    {
        $from = $this->window->utcFrom->getTimestamp();
        $until = $this->window->utcUntil->getTimestamp();
        $timezone = (new LocalTimeResolver())->timezone($zone);
        $transitions = $timezone->getTransitions($from - 8589934590 - 86401, $until + 86401);
        $offsets = [$timezone->getOffset($this->window->utcFrom), $timezone->getOffset($this->window->utcUntil)];
        foreach ($transitions ?: [] as $transition) {
            $offsets[] = (int) $transition['offset'];
        }
        $bounds = $this->civilBounds($from + 2 * min($offsets) - max($offsets), $until + max($offsets));
        if (null === $bounds) {
            return null;
        }

        try {
            return [
                (string) $this->window->dateFrom->plusDays($bounds[0]),
                (string) $this->window->dateFrom->plusDays($bounds[1]),
            ];
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{int,int}|null */
    private function civilBounds(int $minimum, int $maximum): ?array
    {
        try {
            $from = CivilDate::fromString((new DateTimeImmutable('@' . $minimum))->format('Y-m-d'));
            $until = CivilDate::fromString((new DateTimeImmutable('@' . $maximum))->format('Y-m-d'));

            return [$this->window->dateFrom->daysUntil($from), $this->window->dateFrom->daysUntil($until) + 1];
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<string,mixed> $row
     * @param array<string,array{int,int,int,int,string}> $windows
     */
    public function includes(array $row, array $windows): bool
    {
        $source = $this->source($row);
        if (null === $source) {
            return true;
        }
        [$offset, $duration] = $source;
        foreach ($windows as [$from, , $maximum, $minimum, $zone]) {
            // TZif offsets are signed 32-bit seconds. Keep canonical SQL-range validation
            // within that conservative margin at either end, even for an out-of-window unit.
            if ($this->rangeRisk($offset, $duration, $minimum, $maximum)) {
                return true;
            }
            $bounds = $this->envelope($zone, $duration);
            if (null === $bounds || ($offset >= $from + $bounds[0] && $offset < $from + $bounds[1])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $row
     * @return array{int,int}|null
     */
    private function source(array $row): ?array
    {
        if (!(bool) $row['relative_zoned_supported'] || null === $row['offset_days']) {
            return null;
        }
        $offset = (int) $row['offset_days'];
        $duration = null === $row['duration_seconds'] ? 0 : (int) $row['duration_seconds'];
        if ($offset < 0 || $offset > 2147483647 || $duration < 0 || $duration > 4294967295) {
            return null;
        }

        return [$offset, $duration];
    }

    private function rangeRisk(int $offset, int $duration, int $minimum, int $maximum): bool
    {
        return $offset < $minimum + 24858 || $offset + (int) ceil($duration / 86400) + 24858 > $maximum;
    }

    /** @return array{int,int}|null Relative to the requested civil dateFrom; null retains canonical work. */
    private function envelope(string $zone, int $duration): ?array
    {
        $key = $zone . ':' . $duration;
        if (array_key_exists($key, $this->envelopes)) {
            return $this->envelopes[$key];
        }
        $from = $this->window->utcFrom->getTimestamp() - $duration - 1;
        $until = $this->window->utcUntil->getTimestamp() + 1;
        $timezone = (new LocalTimeResolver())->timezone($zone);
        $transitions = $timezone->getTransitions($from, $until);
        $offset = $timezone->getOffset(new DateTimeImmutable('@' . $from));
        $minimum = $from + $offset;
        $maximum = $until + $offset;
        foreach ($transitions ?: [] as $transition) {
            $point = (int) $transition['ts'];
            $next = (int) $transition['offset'];
            $minimum = min($minimum, $point + $offset, $point + $next);
            $maximum = max($maximum, $point + $offset, $point + $next);
            $offset = $next;
        }
        $maximum = max($maximum, $until + $offset);
        $minimum = min($minimum, $until + $offset);
        $bounds = $this->civilBounds($minimum, $maximum);
        if (\count($this->envelopes) < 128) {
            $this->envelopes[$key] = $bounds;
        }

        return $bounds;
    }
}
