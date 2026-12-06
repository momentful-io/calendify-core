<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use DateTimeImmutable;
use DateTimeZone;

/** Trusted operator policy. Explicit dated scopes retain their dates; rolling profiles select their own horizon. */
final readonly class ExportPolicy
{
    /** @var array<string,array<string,?int>> */
    public array $limits;

    /** Format → type key (or default) → maximum logical events. Null removes that operator count limit.
     * @param array<array-key,mixed> $limits
     */
    public function __construct(
        array $limits = [],
        public int $icsPastWeeks = 4,
        public int $icsFutureMonths = 12,
        public int $feedPastMonths = 2,
        public ?int $feedItems = 200,
        public ?int $additionalFormatItems = 1000,
    ) {
        if ($icsPastWeeks < 0 || $icsFutureMonths < 0 || $feedPastMonths < 1 || (null !== $feedItems && $feedItems < 1)
            || (null !== $additionalFormatItems && $additionalFormatItems < 1)) {
            throw new InvalidInput('export.invalid_policy');
        }
        $this->limits = $this->limits($limits);
    }

    /** @param array<array-key,mixed> $limits
     * @return array<string,array<string,?int>>
     */
    private function limits(array $limits): array
    {
        $result = [];
        foreach ($limits as $format => $types) {
            if (!\is_string($format) || !\is_array($types)) {
                throw new InvalidInput('export.invalid_policy');
            }
            $this->format($format);
            $result[$format] = $this->typeLimits($types);
        }

        return $result;
    }

    private function format(string $format): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $format)) {
            throw new InvalidInput('export.unsupported_format');
        }
    }

    /** @param array<array-key,mixed> $types
     * @return array<string,?int>
     */
    private function typeLimits(array $types): array
    {
        $result = [];
        foreach ($types as $type => $limit) {
            if (!\is_string($type) || !preg_match('/\A[a-z][a-z0-9_.-]{0,127}\z/', $type)
                || (null !== $limit && (!\is_int($limit) || $limit < 1))) {
                throw new InvalidInput('export.invalid_policy');
            }
            $result[$type] = $limit;
        }

        return $result;
    }

    /** Count policy applies to complete ICS scopes too; crossing it must refuse, never truncate. */
    public function limit(string $format, string $type, bool $rolling): ?int
    {
        $this->format($format);
        if (isset($this->limits[$format]) && array_key_exists($type, $this->limits[$format])) {
            return $this->limits[$format][$type];
        }
        if (isset($this->limits[$format]) && array_key_exists('default', $this->limits[$format])) {
            return $this->limits[$format]['default'];
        }
        if (\in_array($format, ['rss', 'atom'], true)) {
            return $rolling ? $this->feedItems : null;
        }
        if ('ics' !== $format) {
            return $this->additionalFormatItems;
        }

        return CalendarType::KEY === $type ? 1000 : 1500;
    }

    public function window(OccurrenceQuery $query, DateTimeImmutable $now, string $format): OccurrenceQuery
    {
        $this->format($format);
        if (!$query->rollingExport) {
            return $query;
        }
        $today = CivilDate::fromString($now->setTimezone(new DateTimeZone($query->timezone))->format('Y-m-d'));
        $feed = \in_array($format, ['rss', 'atom'], true);
        $from = $feed ? $today->plusMonths(-$this->feedPastMonths) : $today->plusDays(-7 * $this->icsPastWeeks);
        $until = $feed ? $today->plusDays(1) : $today->plusMonths($this->icsFutureMonths);
        if ((string) $until <= (string) $from) {
            $until = $today->plusDays(1);
        }

        return $query->withExportWindow((string) $from, (string) $until);
    }
}
