<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Relation;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use DateTimeZone;

/** Explicit replacements of named event relations; omitted kinds remain unchanged. */
final readonly class EventRelations
{
    public const array KINDS = ['follow-up', 'substitute'];

    /** @var array<string,list<Identity>> */
    public array $targets;

    /** @param array<array-key,mixed> $targets */
    public function __construct(array $targets)
    {
        if ([] !== array_diff(array_keys($targets), self::KINDS)) {
            throw new InvalidInput('relation.invalid_selection');
        }
        $normalized = [];
        foreach ($targets as $kind => $values) {
            if (!\is_array($values) || !array_is_list($values) || \count($values) > 100) {
                throw new InvalidInput('relation.invalid_selection');
            }
            $ids = [];
            foreach ($values as $id) {
                if (!$id instanceof Identity) {
                    throw new InvalidInput('relation.invalid_selection');
                }
                $ids[(string) $id] = $id;
            }
            ksort($ids, SORT_STRING);
            $normalized[$kind] = array_values($ids);
        }
        ksort($normalized, SORT_STRING);
        $this->targets = $normalized;
    }

    /** Mixed precision is civil ordering in the clocked event's zone, not a new DATE instant. */
    public static function startsLater(
        OccurrenceTime $source,
        OccurrenceTime $target,
        ?string $clockedTimezone = null,
    ): bool {
        if ('zoned' === $source->shape && 'zoned' === $target->shape) {
            return $target->startUtc > $source->startUtc;
        }
        if ('zoned' !== $source->shape && 'zoned' !== $target->shape) {
            return $target->startDate > $source->startDate;
        }
        $zone = (new LocalTimeResolver())->timezone(
            $clockedTimezone ?? throw new OperationFailed('relation.timezone_required'),
        );
        $civil = static fn(OccurrenceTime $time): string
            => 'zoned' === $time->shape
            ? (new DateTimeImmutable((string) $time->startUtc, new DateTimeZone('UTC')))
                ->setTimezone($zone)->format('Y-m-d H:i:s.u')
            : $time->startDate . ' 00:00:00.000000';

        return $civil($target) > $civil($source);
    }

    public static function settings(string $kind): string
    {
        if (!\in_array($kind, self::KINDS, true)) {
            throw new InvalidInput('relation.invalid_kind');
        }

        return '{"schema":"urn:calendify:payload:link-' . $kind . ':1","data":{}}';
    }
}
