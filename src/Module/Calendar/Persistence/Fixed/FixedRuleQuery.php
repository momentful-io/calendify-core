<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence\Fixed;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** One authoritative fixed source and predicate vocabulary; bounded native-domain frontiers.
 * @internal
 */
final readonly class FixedRuleQuery
{
    private const string COLUMNS = 'r.rule_id id,r.content_id,r.series_uuid,p.public_uuid content_uuid,r.shape,r.start_date,r.end_date,r.start_utc,r.end_utc,r.identity_digest,
        p.publisher_id source_publisher_id,p.kind source_kind,p.visibility source_visibility,p.state source_state,
        p.moderation_state source_moderation_state,p.default_locale source_default_locale,p.access_version source_access_version,
        p.type_key source_type_key,c.event_status source_event_status,c.spoken_locale source_spoken_locale,
        r.read_guard source_rule_guard';
    private const string METADATA = (' JOIN ' . Tables::PUBLICATION . ' p ON p.id=r.content_id JOIN ' . Tables::CONTENT
        . ' c ON c.id=p.id ');

    public function __construct(
        private FixedScopeQuery $prepared,
        public int $batchSize = 32,
        private bool $descending = false,
    ) {
        if (!\in_array($batchSize, [32, 128, 500], true)) {
            throw new LogicException('reader.invalid_fixed_batch_size');
        }
    }

    /** @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     * @param array{string,string,string}|null $after
     *
     * @return array{string,list<mixed>,list<ParameterType|ArrayParameterType>}
     */
    public function batch(ReadWindow $window, bool $zoned, ?array $resume, ?array $after): array
    {
        [$scope, $parameters, $types, $members] = $this->prepared->iteratorScope($zoned, 500 === $this->batchSize);
        $domain = $this->domain($window, $zoned);
        [$condition, $values] = $this->condition($domain, $resume, $after);
        $field = $this->sourceOrdered() ? 'content_id' : $domain['field'];
        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->source($members) . self::METADATA . ' WHERE (' . $scope
            . ') AND (' . $this->prepared->sourcePredicate . ') AND ' . $condition
            . ' ORDER BY r.' . $field . ($this->descending ? ' DESC,r.identity_digest DESC,r.rule_id DESC'
                : ',r.identity_digest,r.rule_id') . ' LIMIT ' . $this->batchSize;

        return [$sql, [...$parameters, ...$values], $types];
    }

    /** @return array{field: string, end: string, shape: string, from: string, until: string, resume: string} */
    private function domain(ReadWindow $window, bool $zoned): array
    {
        return [
            'field' => $zoned ? 'start_utc' : 'start_date',
            'end' => $zoned ? 'end_utc' : 'end_date',
            'shape' => $zoned ? "r.shape='zoned'" : "r.shape IN ('date','unknown')",
            'from' => $zoned ? $window->utcFrom->format('Y-m-d H:i:s.u') : (string) $window->dateFrom,
            'until' => $zoned ? $window->utcUntil->format('Y-m-d H:i:s.u') : (string) $window->dateUntil,
            'resume' => $zoned ? 'utc' : 'date',
        ];
    }

    /** @param array{field:string,end:string,shape:string,from:string,until:string,resume:string} $domain
     * @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     * @param array{string,string,string}|null $after
     *
     * @return array{string,list<mixed>}
     */
    private function condition(array $domain, ?array $resume, ?array $after): array
    {
        $sql = $domain['shape'] . ' AND r.' . $domain['field'] . '<? AND (r.' . $domain['end'] . '>? OR (r.'
            . $domain['end'] . ' IS NULL AND r.' . $domain['field'] . '>=?))';
        [$seek, $seekValues] = $this->resumePredicate($domain, $resume);
        [$next, $nextValues] = $this->afterPredicate(
            $this->sourceOrdered() ? 'content_id' : $domain['field'],
            $after,
            $this->descending,
        );

        return [
            $sql . $seek . $next,
            [$domain['until'], $domain['from'], $domain['from'], ...$seekValues, ...$nextValues],
        ];
    }

    /** @param array{field:string,end:string,shape:string,from:string,until:string,resume:string} $domain
     * @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     *
     * @return array{string,list<mixed>}
     */
    private function resumePredicate(array $domain, ?array $resume): array
    {
        $sql = '';
        $parameters = [];
        $field = $domain['field'];
        if (null !== $resume) {
            $sql .= ' AND r.' . $field . '>=?';
            $parameters[] = $resume[$domain['resume']];
            if (isset($resume[$domain['resume'] . '_key'])) {
                $sql .= ' AND (r.' . $field . '>? OR r.identity_digest>=UNHEX(?))';
                array_push($parameters, $resume[$domain['resume']], $resume[$domain['resume'] . '_key']);
            }
        }

        return [$sql, $parameters];
    }

    /** @param array{string,string,string}|null $after
     * @return array{string,list<mixed>}
     */
    private function afterPredicate(string $field, ?array $after, bool $descending = false): array
    {
        $sql = '';
        $parameters = [];
        if (null !== $after) {
            $comparison = $descending ? '<' : '>';
            $sql .= ' AND (r.' . $field . $comparison . '? OR (r.' . $field . '=? AND (r.identity_digest' . $comparison
                . 'UNHEX(?) OR (r.identity_digest=UNHEX(?) AND r.rule_id' . $comparison . '?))))';
            array_push($parameters, $after[0], $after[0], $after[2], $after[2], $after[1]);
        }

        return [$sql, $parameters];
    }

    /** Complete member-led windows need a stable source seek; callers perform final ranking/order. */
    public function sourceOrdered(): bool
    {
        return 500 === $this->batchSize && !$this->descending && $this->prepared->useMemberLeadingUtc;
    }

    private function source(string $members): string
    {
        $index = '' === $members ? '' : ' FORCE INDEX (ix_rule_read_content)';
        $rules = ('(SELECT id rule_id,content_id,public_uuid series_uuid,shape,start_date,end_date,start_utc,end_utc,identity_digest,read_guard FROM '
                . Tables::TIME_RULE) . $index . ' WHERE read_supported=1)';

        return '' === $members
            ? $rules . ' r'
            : $members . ' followed STRAIGHT_JOIN ' . $rules . ' r ON r.content_id=followed.child_id';
    }

    /** Share a followed or explicit selection scan, retaining 32 independent DATE/UTC candidates.
     * Metadata is joined only after ranking; current policy/guards still run before every yield.
     *
     * @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     *
     * @return array{string,list<mixed>,list<ParameterType|ArrayParameterType>}|null
     */
    public function first(ReadWindow $window, ?array $resume): ?array
    {
        [$scope, $parameters, $types, $members] = $this->prepared->iteratorScope();
        if (('' === $members && !$this->prepared->explicitSelection()) || '1' !== $this->prepared->sourcePredicate) {
            return null;
        }
        [$date, $dateValues] = $this->condition($this->domain($window, false), $resume, null);
        [$utc, $utcValues] = $this->condition($this->domain($window, true), $resume, null);
        $order = 'COALESCE(r.start_utc,CAST(r.start_date AS DATETIME(6))),r.identity_digest,r.rule_id';
        $ranked = "SELECT r.*,ROW_NUMBER() OVER(PARTITION BY (r.shape='zoned') ORDER BY " . $order
            . ') native_rank FROM ' . $this->source($members)
            . ' WHERE (' . $scope . ') AND ((' . $date . ') OR (' . $utc . '))';
        $sql = 'SELECT ' . self::COLUMNS . ' FROM (' . $ranked . ') r' . self::METADATA . ' WHERE r.native_rank<='
            . $this->batchSize . " ORDER BY (r.shape='zoned')," . $order;

        return [$sql, [...$parameters, ...$dateValues, ...$utcValues], $types];
    }

    /** Native completed fixed rows, with inclusive cursor frontiers and exact bounded batch ties.
     * @param array{date:string,utc:string}|null $resume
     * @param array{string,string,string}|null $after
     *
     * @return array{string,list<mixed>,list<ParameterType|ArrayParameterType>}
     */
    public function history(bool $zoned, string $until, bool $ascending, ?array $resume, ?array $after): array
    {
        [$scope, $parameters, $types, $members] = $this->prepared->iteratorScope($zoned);
        $field = $zoned ? 'start_utc' : 'start_date';
        $end = $zoned ? 'end_utc' : 'end_date';
        $shape = $zoned ? "r.shape='zoned'" : "r.shape IN ('date','unknown')";
        $condition = $shape . ' AND r.' . $end . '<=?';
        $values = [$until];
        $comparison = $ascending ? '>' : '<';
        if (null !== $resume) {
            $condition .= ' AND r.' . $field . $comparison . '=?';
            $values[] = $resume[$zoned ? 'utc' : 'date'];
        }
        [$next, $nextValues] = $this->afterPredicate($field, $after, !$ascending);
        $direction = $ascending ? ' ASC' : ' DESC';
        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->source($members) . self::METADATA . ' WHERE (' . $scope
            . ') AND (' . $this->prepared->sourcePredicate . ') AND ' . $condition . $next
            . ' ORDER BY r.' . $field . $direction . ',r.identity_digest' . $direction . ',r.rule_id' . $direction
            . ' LIMIT 32';

        return [$sql, [...$parameters, ...$values, ...$nextValues], $types];
    }
}
