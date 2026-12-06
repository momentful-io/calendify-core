<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** Finite authored item envelopes, including moved/included times; no payload or occurrence materialization. @internal */
final readonly class ExportScopeQueries
{
    public function __construct(private Connection $connection) {}

    /** Caller holds the owning publication fence before reading its subordinate native columns.
     * @return array<string,mixed>
     */
    public function bounds(string $content): array
    {
        return $this->connection->fetchAssociative(
            'SELECT COUNT(*) facts,SUM(unsupported) unsupported,
            MIN(start_date) date_from,MAX(COALESCE(end_date,DATE_ADD(start_date,INTERVAL 1 DAY))) date_until,
            MIN(start_utc) utc_from,MAX(COALESCE(end_utc,DATE_ADD(start_utc,INTERVAL 1 MICROSECOND))) utc_until
            FROM (
                SELECT CASE WHEN provider_key=\'calendify.fixed\' AND read_supported=1 AND rrule IS NULL
                    AND shape IN (\'date\',\'unknown\',\'zoned\') THEN 0 ELSE 1 END unsupported,
                    start_date,end_date,start_utc,end_utc FROM ' . Tables::TIME_RULE . ' WHERE content_id=?
                UNION ALL SELECT 0,v.start_date,v.end_date,v.start_utc,v.end_utc
                    FROM ' . Tables::OCCURRENCE_OVERRIDE . ' v JOIN ' . Tables::TIME_RULE . ' r ON r.id=v.rule_id
                    WHERE r.content_id=? AND v.action IN (\'include\',\'move\',\'replace\') AND v.replacement_shape IS NOT NULL
            ) native_times',
            [$content, $content],
        )
            ?: throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
    }
}
