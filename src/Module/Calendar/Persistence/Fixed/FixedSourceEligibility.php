<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence\Fixed;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\SchemaTables as Tables;
use LogicException;

/** One partition predicate for the native fixed stream and the canonical general remainder.
 * @internal
 */
final class FixedSourceEligibility
{
    public static function content(string $column): string
    {
        if (!\in_array($column, ['item.child_id', 'r.content_id'], true)) {
            throw new LogicException('reader.invalid_fixed_scope');
        }

        // A scalar aggregate stays correlated to this content. EXISTS/NOT EXISTS
        // let MariaDB materialize all rules/overrides in the installation twice per
        // membership batch. Empty, unsupported or overridden units stay canonical.
        return ('COALESCE((SELECT MIN(IF(fixed_rule.read_supported=1 AND fixed_override.id IS NULL,1,0))
            FROM ' . Tables::TIME_RULE . ' fixed_rule LEFT JOIN ' . Tables::OCCURRENCE_OVERRIDE . ' fixed_override ON fixed_override.rule_id=fixed_rule.id
            WHERE fixed_rule.content_id=') . $column . '),0)=1';
    }

    /** Conservative leaf pruning before membership hydration. Collections, missing/unsupported
     * rules and any override remain in the ordinary authorized graph/evaluator path.
     * Caller must establish maintained source and the installed fixed preparation identity.
     *
     * @return array{string,list<string>}
     */
    public static function possibleInWindow(ReadWindow $window, string $mode): array
    {
        if (!\in_array($mode, ['overlap', 'starts'], true)) {
            throw new LogicException('catalogue.invalid_temporal_scope');
        }
        $date = "(r.shape IN ('date','unknown') AND r.start_date<? AND (r.end_date>? OR (r.end_date IS NULL AND r.start_date>=?))";
        $parameters = [(string) $window->dateUntil, (string) $window->dateFrom, (string) $window->dateFrom];
        if ('starts' === $mode) {
            $date .= ' AND r.start_date>=?';
            $parameters[] = (string) $window->dateFrom;
        }
        $utc = "(r.shape='zoned' AND r.start_utc<? AND (r.end_utc>? OR (r.end_utc IS NULL AND r.start_utc>=?))";
        $from = $window->utcFrom->format('Y-m-d H:i:s.u');
        array_push($parameters, $window->utcUntil->format('Y-m-d H:i:s.u'), $from, $from);
        if ('starts' === $mode) {
            $utc .= ' AND r.start_utc>=?';
            $parameters[] = $from;
        }

        return [
            ' AND COALESCE((SELECT MAX(IF(r.read_supported=1 AND o.id IS NULL
                AND NOT (' . $date . ') OR ' . $utc . (')),0,1))
            FROM ' . Tables::TIME_RULE . ' r LEFT JOIN ' . Tables::OCCURRENCE_OVERRIDE . ' o ON o.rule_id=r.id
            WHERE r.content_id=item.child_id),1)=1'),
            $parameters,
        ];
    }
}
