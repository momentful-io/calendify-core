<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

/** @internal SQL construction from a conservative, application-selected relative window. */
final readonly class RelativeMembershipQuery
{
    /** @param list<string> $providers
     * @param list<array{string,string,string}> $zones
     */
    public function __construct(
        private string $account,
        private ReadWindow $window,
        private array $providers,
        private array $zones,
    ) {}

    /** @return array{string,list<mixed>,list<ParameterType>} */
    public function join(): array
    {
        // A min/max envelope may admit extra rows for widely separated starts;
        // it must never suppress a required run cache_occurrence. Nested use disables
        // pruning below because its inherited anchors/offsets differ.
        $zoneJoin = '';
        $zonedBounds = 'NULL lower_zoned,NULL upper_zoned';
        $parameters = [(string) $this->window->dateFrom, (string) $this->window->dateUntil];
        if ([] !== $this->zones) {
            $zoneJoin = ' LEFT JOIN (' . implode(
                ' UNION ALL ',
                array_fill(0, \count($this->zones), 'SELECT ? zone,? lower_date,? upper_date'),
            ) . ') zone_bounds ON CAST(zone_bounds.zone AS BINARY)=CAST(run.timezone AS BINARY) ';
            $zonedBounds = 'CASE WHEN COUNT(zone_bounds.zone)=COUNT(*) THEN MIN(DATEDIFF(zone_bounds.lower_date,run.anchor_date)) END lower_zoned,
                CASE WHEN COUNT(zone_bounds.zone)=COUNT(*) THEN MAX(DATEDIFF(zone_bounds.upper_date,run.anchor_date)) END upper_zoned';
            foreach ($this->zones as $zone) {
                array_push($parameters, ...$zone);
            }
        }
        $parameters[] = $this->account;
        $sql = " LEFT JOIN (SELECT run.collection_id,\n            MIN(DATEDIFF(?,run.anchor_date)) lower_day,MAX(DATEDIFF(?,run.anchor_date)) upper_day,\n            MIN(DATEDIFF('9999-12-31',run.anchor_date)) maximum_day,\n            MAX(DATEDIFF('1000-01-01',run.anchor_date)) minimum_day,"
            . $zonedBounds . ('
            FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' subscription JOIN ' . Tables::COLLECTION_RUN . ' run ON run.id=subscription.run_id
            ') . $zoneJoin
            . "\n            WHERE subscription.account_id=? AND subscription.state='active'\n            GROUP BY run.collection_id) relative_bounds ON relative_bounds.collection_id=item.collection_id ";

        return [$sql, $parameters, array_fill(0, \count($parameters), ParameterType::STRING)];
    }

    /** @return array{string,list<mixed>,list<ParameterType|ArrayParameterType>} */
    public function predicate(): array
    {
        $offset = '(r.offset_days+COALESCE(item.offset_days,0))';
        $common = "CAST(r.shape AS BINARY)='relative' AND CAST(r.provider_key AS BINARY) IN (?)\n            AND CAST(r.calendar_key AS BINARY)='gregorian' AND CAST(r.variant_key AS BINARY)='default'\n            AND r.rrule IS NULL AND r.timezone IS NULL AND r.parameter_bytes<=65536 AND r.offset_days BETWEEN 0 AND 2147483647";
        $date = "(r.relative_duration_days IS NOT NULL AND r.relative_result_shape IN ('date','unknown')\n                OR r.relative_result_shape='unknown' AND JSON_TYPE(JSON_EXTRACT(r.parameters,'\$.data.durationDays'))='NULL')\n            AND "
            . $offset . ' BETWEEN relative_bounds.minimum_day AND relative_bounds.maximum_day
            AND ' . $offset . '+COALESCE(r.relative_duration_days,0)<=relative_bounds.maximum_day
            AND NOT (' . $offset . '<relative_bounds.upper_day AND
                (r.relative_duration_days IS NULL AND ' . $offset . '>=relative_bounds.lower_day
                    OR r.relative_duration_days IS NOT NULL AND ' . $offset
            . '+r.relative_duration_days>relative_bounds.lower_day))';
        $duration = 'CEILING(COALESCE(r.duration_seconds,0)/86400)';
        $zoned = "r.relative_result_shape='zoned' AND r.relative_start_time IS NOT NULL\n            AND (CAST(r.duration_mode AS BINARY)='elapsed'\n                OR (CAST(r.duration_mode AS BINARY)='wall' AND CAST(r.fold_policy AS BINARY)='earlier' AND CAST(r.end_fold_policy AS BINARY)='later'))\n            AND CAST(r.gap_policy AS BINARY)='skip'\n            AND CAST(r.fold_policy AS BINARY) IN ('earlier','later')\n            AND CAST(r.end_fold_policy AS BINARY) IN ('earlier','later','reject')\n            AND (r.duration_seconds IS NULL OR r.duration_seconds>0)\n            AND "
            . $offset . ' BETWEEN relative_bounds.minimum_day+24858 AND relative_bounds.maximum_day-24858-' . $duration
            . '
            AND NOT (' . $offset . '>=relative_bounds.lower_zoned-' . $duration . '-1 AND ' . $offset
            . '<relative_bounds.upper_zoned)';
        $sql = (' AND (relative_bounds.collection_id IS NULL OR COALESCE(item.offset_seconds,0)<>0
            OR (SELECT 1 FROM ' . Tables::COLLECTION_ITEM . ' incoming WHERE incoming.child_id=item.collection_id LIMIT 1) IS NOT NULL
            OR EXISTS(SELECT 1 FROM ' . Tables::PERSONAL_SELECTION . ' mark WHERE mark.account_id=? AND mark.publication_id=item.child_id)
            OR COALESCE((SELECT MAX(IF((') . $common . ') AND exception_row.id IS NULL
                AND ((' . $date . ') OR (' . $zoned . (')),0,1))
                FROM ' . Tables::TIME_RULE . ' r LEFT JOIN ' . Tables::OCCURRENCE_OVERRIDE . ' exception_row ON exception_row.rule_id=r.id
                WHERE r.content_id=item.child_id),1)=1)');

        return [$sql, [$this->account, $this->providers], [ParameterType::STRING, ArrayParameterType::STRING]];
    }
}
