<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;

/** Canonical derived-row encoding/identity/time validation; no SQL or transaction policy.
 * @internal
 */
final class OccurrenceRows
{
    /** @param array<string, mixed> $row */
    public function decode(array $row, SeriesSnapshot $snapshot): ?OccurrenceSlot
    {
        if ((string) $row['content_id'] !== $snapshot->contentKey || (string) $row['series_id'] !== $snapshot->seriesKey
            || null !== $row['run_id']
            || '' !== $row['placement_path']
            || $row['fingerprint'] !== $snapshot->fingerprint) {
            return null;
        }
        try {
            $target = SelectionTarget::occurrence(
                $snapshot->rule->content,
                $snapshot->rule->series,
                (string) $row['original_key'],
            );
            if ($row['occurrence_key'] !== $target->digest()) {
                return null;
            }
            $normalized = array_map(static fn(mixed $value): ?string => null === $value ? null : (string) $value, $row);

            return new OccurrenceSlot((string) $row['original_key'], OccurrenceTime::fromColumns($normalized));
        } catch (InvalidArgumentException|DomainException) {
            return null;
        }
    }

    /**
     * @param list<OccurrenceSlot> $slots
     *
     * @return array{list<array<string, mixed>>, array<string, mixed>}
     */
    public function encode(SeriesSnapshot $current, array $slots, DateTimeImmutable $now): array
    {
        $generation = Identity::create()->bytes();
        $rows = [];
        foreach ($slots as $slot) {
            if (!$slot->time->overlaps($current->window)) {
                throw new OperationFailed('evaluation.output_outside_window');
            }
            $target = SelectionTarget::occurrence($current->rule->content, $current->rule->series, $slot->originalKey);
            $row = [
                'occurrence_key' => $target->digest(),
                'unit_kind' => 'series',
                'unit_id' => $current->seriesKey,
                'generation_token' => $generation,
                'content_id' => $current->contentKey,
                'series_id' => $current->seriesKey,
                'original_key' => $slot->originalKey,
                'placement_path' => '',
                'fingerprint' => $current->fingerprint,
            ] + $slot->time->columns();
            $rows[] = $row;
        }
        $complete = [
            'unit_kind' => 'series',
            'unit_id' => $current->seriesKey,
            'generation_token' => $generation,
            'preparation_identity' => $current->preparationIdentity,
            'date_from' => (string) $current->window->dateFrom,
            'date_until' => (string) $current->window->dateUntil,
            'utc_from' => $current->window->utcFrom->format('Y-m-d H:i:s.u'),
            'utc_until' => $current->window->utcUntil->format('Y-m-d H:i:s.u'),
            'fingerprint' => $current->fingerprint,
            'expected_row_count' => \count($slots),
            'completed_at' => $now
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ];

        return [$rows, $complete];
    }
}
