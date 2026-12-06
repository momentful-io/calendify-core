<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use DateTimeImmutable;
use DateTimeZone;

/** Uses PHP's maintained IANA rules; rejects normalization across a local gap. */
final class LocalTimeResolver
{
    /** @var array<string, true>|null Immutable identifiers from this PHP process's installed tzdb. */
    private static ?array $identifiers = null;

    public function resolve(string $local, string $timezone, FoldPolicy $fold = FoldPolicy::Reject): DateTimeImmutable
    {
        $naive = $this->parseLocal($local);
        $zone = $this->timezone($timezone);
        $transitions = $zone->getTransitions($naive->getTimestamp() - 259200, $naive->getTimestamp() + 259200);
        // Fixed-offset IANA compatibility aliases may expose no transitions.
        $offsets = $transitions ? array_unique(array_column($transitions, 'offset')) : [$zone->getOffset($naive)];

        return $this->choose($this->candidates($naive, $zone, $offsets), $fold);
    }

    private function parseLocal(string $local): DateTimeImmutable
    {
        if (!preg_match(
            '/\A([1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?\z/',
            $local,
            $parts,
        )) {
            throw new InvalidInput('time.invalid_local');
        }
        $normalized = $parts[1] . '.' . str_pad($parts[2] ?? '', 6, '0');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $normalized, new DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d\TH:i:s.u') !== $normalized) {
            throw new InvalidInput('time.invalid_local');
        }

        return $date;
    }

    public function timezone(string $name): DateTimeZone
    {
        self::$identifiers ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
        if (!isset(self::$identifiers[$name])) {
            throw new InvalidInput('time.invalid_timezone');
        }

        return new DateTimeZone($name);
    }

    /** @param list<DateTimeImmutable> $candidates */
    private function choose(array $candidates, FoldPolicy $fold): DateTimeImmutable
    {
        if ([] === $candidates) {
            throw new InvalidInput('time.gap');
        }
        if (\count($candidates) > 1 && FoldPolicy::Reject === $fold) {
            throw new InvalidInput('time.ambiguous');
        }

        return FoldPolicy::Later === $fold ? $candidates[\count($candidates) - 1] : $candidates[0];
    }

    /**
     * @param array<array-key, int> $offsets
     *
     * @return list<DateTimeImmutable>
     */
    private function candidates(DateTimeImmutable $naive, DateTimeZone $zone, array $offsets): array
    {
        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = $naive->modify(sprintf('%+d seconds', -$offset));
            if ($candidate->setTimezone($zone)->format('Y-m-d\TH:i:s.u') === $naive->format('Y-m-d\TH:i:s.u')) {
                $candidates[] = $candidate;
            }
        }
        usort($candidates, static fn(DateTimeImmutable $first, DateTimeImmutable $second): int => $first <=> $second);

        return $candidates;
    }

    /** Presentation boundary only; authored local times still reject gaps in resolve(). */
    public function startOfDate(CivilDate $date, DateTimeZone $zone): DateTimeImmutable
    {
        $naive = $this->parseLocal((string) $date . 'T00:00:00');
        $transitions = $zone->getTransitions($naive->getTimestamp() - 259200, $naive->getTimestamp() + 259200);
        $offsets = $transitions ? array_unique(array_column($transitions, 'offset')) : [$zone->getOffset($naive)];
        $candidates = $this->candidates($naive, $zone, $offsets);
        if ([] !== $candidates) {
            return $candidates[0];
        }
        if (!$transitions) {
            throw new OperationFailed('time.boundary_unavailable');
        }

        return $this->gapBoundary($naive->getTimestamp(), $transitions);
    }

    /** @param array<int, array{ts: int, time: string, offset: int, isdst: bool, abbr: string}> $transitions */
    private function gapBoundary(int $naive, array $transitions): DateTimeImmutable
    {
        $previous = $transitions[0]['offset'];
        foreach (\array_slice($transitions, 1) as $transition) {
            $from = $transition['ts'] + $previous;
            $until = $transition['ts'] + $transition['offset'];
            if ($until > $from && $naive >= $from && $naive < $until) {
                return (new DateTimeImmutable('@' . $transition['ts']))->setTimezone(new DateTimeZone('UTC'));
            }
            $previous = $transition['offset'];
        }
        throw new OperationFailed('time.boundary_unavailable');
    }
}
