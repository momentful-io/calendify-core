<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Persistence;

use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Text\PublicationTexts;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Native prefixes are work batches, never result/traversal caps. Effective translations match independently.
 * @internal
 */
final readonly class NativeSearchQueries
{
    public const int BATCH_SIZE = 512;
    public const int PREFIX_SIZE = 4096;
    private const MAX_FINITE = '1.7976931348623157e308';

    public function __construct(private Connection $connection) {}

    /** @param array<string,true>|null $grants Core-resolved current private-profile grants; null is anonymous
     * @return array{string,array<string,mixed>,array<string,ArrayParameterType>}
     */
    public static function publisherScope(?array $grants): array
    {
        if (null === $grants) {
            return ["p.profile_visibility='public'", [], []];
        }
        if (isset($grants['global'])) {
            return ['1=1', [], []];
        }
        $ids = [];
        foreach (array_keys($grants) as $key) {
            if (str_starts_with($key, 'publisher:')) {
                $ids[] = substr($key, 10);
            }
        }
        $ordinary = "p.profile_visibility IN ('public','registered')";

        return [] === $ids
            ? [$ordinary, [], []]
            : [
                '(' . $ordinary . ' OR p.id IN (:publisherGrants))',
                ['publisherGrants' => $ids],
                ['publisherGrants' => ArrayParameterType::STRING],
            ];
    }

    /** Single broad native initialization, then current SQL admission and best-translation collapse.
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     *
     * @return list<array<string,mixed>>
     */
    public function rankedPrefix(CatalogueQuery $query, string $expression, array $read, int $limit, int $skip): array
    {
        [$where, $parameters, $types] = $this->scope($query, $read, 'publication');
        [$native, $bindings, $nativeTypes] = $this->selection(
            $query,
            $expression,
            null,
            'publication',
            true,
            null,
            $limit,
        );
        $sql = 'SELECT * FROM (SELECT x.publication_id id,x.public_uuid,p.kind,MAX(x.score) score,
            MAX(x.score_infinite) score_infinite,MAX(x.raw_n) raw_n,COUNT(*) OVER() admitted_n
            FROM (SELECT r.*,COUNT(*) OVER() raw_n FROM (' . $native . (') r) x
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=x.publication_id WHERE ') . $where . '
            GROUP BY x.publication_id,x.public_uuid,p.kind) permitted
            ORDER BY score_infinite DESC,score DESC,public_uuid LIMIT ' . ($query->pageSize + 1) . ' OFFSET ' . $skip;

        return $this->restoreScores(
            $this->connection->fetchAllAssociative($sql, $bindings + $parameters, $nativeTypes + $types),
        );
    }

    /** Current access and explicit kind/type restrictions are identical for count and page admission.
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     *
     * @return array{string,array<string,mixed>,array<string,ArrayParameterType>}
     */
    private function scope(CatalogueQuery $query, array $read, string $kind): array
    {
        if ('publisher' === $kind) {
            return [PublisherQueries::eligible('p') . ' AND (' . $read[0] . ')', $read[1], $read[2]];
        }
        $typed = match ($query->kind) {
            'content' => ('p.kind=\'content\' AND EXISTS(SELECT 1 FROM ' . Tables::CONTENT . ' c WHERE c.id=p.id)'),
            'collection' => ('p.kind=\'collection\' AND EXISTS(SELECT 1 FROM ' . Tables::COLLECTION
                . ' c WHERE c.id=p.id)'),
            default => ('(p.kind=\'content\' AND EXISTS(SELECT 1 FROM ' . Tables::CONTENT . ' c WHERE c.id=p.id))
                OR (p.kind=\'collection\' AND EXISTS(SELECT 1 FROM ' . Tables::COLLECTION . ' c WHERE c.id=p.id))'),
        };
        $where = '(' . $read[0] . ') AND (' . $typed . ')';
        $parameters = $read[1];
        if (null !== $query->type) {
            $where .= ' AND p.type_key=:type';
            $parameters['type'] = $query->type;
        }

        return [$where, $parameters, $read[2]];
    }

    /** @param array{score:string,uuid:string,inclusive?:bool}|null $after
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>}|null $read
     *
     * @return array{string,array<string,mixed>,array<string,ParameterType|ArrayParameterType>}
     */
    private function selection(
        CatalogueQuery $query,
        string $expression,
        ?array $after,
        string $kind,
        bool $scan,
        ?array $read,
        int $limit,
    ): array {
        [$source, $id, $identity, $fields] = $this->candidateSource($kind);
        $score = 'MATCH(' . $fields . ') AGAINST(:words IN BOOLEAN MODE)';
        [$source, $where, $parameters, $types] = $this->candidatePlan($query, $kind, $scan, $read, $source);
        $parameters['words'] = $expression;
        $having = $scan ? 'score>0' : '1=1';
        if (!$scan) {
            $where .= ' AND ' . $score;
        }
        if (null !== $after) {
            $infinite = 'inf' === strtolower($after['score']);
            $less = $infinite ? 'score<=' . self::MAX_FINITE : 'score<:score';
            $equal = $infinite ? 'score_infinite>0' : 'score=:score AND score_infinite=0';
            $having .= ' AND (' . $less . ' OR (' . $equal . ' AND ' . $identity . (($after['inclusive'] ?? false)
                    ? '>=' : '>') . ':uuid))';
            $parameters['uuid'] = $after['uuid'];
            if (!$infinite) {
                $parameters['score'] = $after['score'];
            }
            $types['uuid'] = ParameterType::BINARY;
        }

        // The alias shares one native search invocation and captures overflow in the same
        // projection, before materialization. Other access paths keep their existing plan.
        $overflow = $scan ? '(SELECT score>' . self::MAX_FINITE . ')' : '(' . $score . '>' . self::MAX_FINITE . ')';

        return [
            'SELECT ' . $id . ' publication_id,' . $identity . ' public_uuid,' . $score . ' score,' . $overflow
            . ' score_infinite FROM ' . $source
            . ' WHERE ' . $where . ' HAVING ' . $having . ' ORDER BY score DESC,' . $identity . ' ASC,d.id ASC LIMIT '
            . $limit,
            $parameters,
            $types,
        ];
    }

    /** @return array{string,string,string,string} Fixed native table/field choices only. */
    private function candidateSource(string $kind): array
    {
        return 'publisher' === $kind ? ['account d', 'd.id', 'd.public_uuid', 'd.display_name']
            : ['publication_search_document d', 'd.publication_id', 'd.publication_uuid', 'd.title,d.summary,d.body'];
    }

    /** @param array{string,array<string,mixed>,array<string,ArrayParameterType>}|null $read
     * @return array{string,string,array<string,mixed>,array<string,ArrayParameterType>}
     */
    private function candidatePlan(CatalogueQuery $query, string $kind, bool $scan, ?array $read, string $source): array
    {
        if (null === $read || 'publisher' === $kind) {
            return [$source, 'publisher' === $kind ? PublisherQueries::eligible('d') : '1=1', [], []];
        }
        [$where, $parameters, $types] = $this->scope($query, $read, $kind);
        $source = $scan ? ('publication p JOIN ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' d ON d.publication_id=p.id')
            : ('publication_search_document d JOIN ' . Tables::PUBLICATION . ' p ON p.id=d.publication_id');

        return [$source, $where, $parameters, $types];
    }

    /** SQL temporary tables may saturate a native +INF double. Preserve that exact native value
     * with its separately selected overflow bit; no score is recomputed or replaced.
     *
     * @param list<array<string,mixed>> $rows
     *
     * @return list<array<string,mixed>>
     */
    private function restoreScores(array $rows): array
    {
        foreach ($rows as &$row) {
            if ((bool) ($row['score_infinite'] ?? false)) {
                $row['score'] = INF;
            }
            if ((bool) ($row['last_infinite'] ?? false)) {
                $row['last_score'] = INF;
            }
        }

        return $rows;
    }

    /** @param array{score:string,uuid:string,inclusive?:bool}|null $after Binary immutable identity tie
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>}|null $read
     *
     * @return list<array<string,mixed>>
     */
    public function candidates(
        CatalogueQuery $query,
        string $expression,
        ?array $after,
        string $kind,
        bool $scan = false,
        ?array $read = null,
        bool $sameScore = false,
    ): array {
        if ($sameScore) {
            return $this->tiedCandidates(
                $expression,
                $after ?? throw new LogicException('reader.native_frontier_required'),
            );
        }
        [$sql, $parameters, $types] = $this->selection(
            $query,
            $expression,
            $after,
            $kind,
            $scan,
            $read,
            self::BATCH_SIZE,
        );

        return $this->restoreScores($this->connection->fetchAllAssociative($sql, $parameters, $types));
    }

    /** A broad continuation can seek the current native score through the existing UUID index.
     * Best-translation and current admission checks remain with the ordinary caller.
     *
     * @param array{score:string,uuid:string,inclusive?:bool} $after
     *
     * @return list<array<string,mixed>>
     */
    private function tiedCandidates(string $expression, array $after): array
    {
        $score = 'MATCH(d.title,d.summary,d.body) AGAINST(:words IN BOOLEAN MODE)';
        $test = 'inf' === strtolower($after['score']) ? 'score_infinite>0' : 'score=:score AND score_infinite=0';
        $parameters = ['words' => $expression, 'uuid' => $after['uuid']];
        if ('inf' !== strtolower($after['score'])) {
            $parameters['score'] = $after['score'];
        }
        // Maintained UUIDs identify one publication, so the index keeps every translation
        // together before the bounded publication frontier; no translation ceiling applies.
        $upper = $this->connection->fetchOne(
            ('SELECT MAX(publication_uuid) FROM
            (SELECT publication_uuid FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' FORCE INDEX FOR GROUP BY(ix_search_identity)
            WHERE publication_uuid>=:uuid GROUP BY publication_uuid ORDER BY publication_uuid LIMIT ')
            . self::PREFIX_SIZE . ') bounded',
            ['uuid' => $after['uuid']],
            ['uuid' => ParameterType::BINARY],
        );
        if (null === $upper || false === $upper) {
            return [];
        }
        $parameters['upper'] = $upper;
        // Every translation of these UUIDs remains in the range. The existing caller always
        // tries ordinary refill if this one bounded tie probe cannot fill the requested page.
        $sql = 'SELECT MAX(scored.publication_id) publication_id,scored.public_uuid,MAX(scored.score) score,MAX(scored.score_infinite) score_infinite
            FROM (SELECT d.publication_id,d.publication_uuid public_uuid,' . $score . ' score,(SELECT score>'
            . self::MAX_FINITE . (') score_infinite
            FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' d
            WHERE d.publication_uuid>=:uuid AND d.publication_uuid<=:upper) scored
            GROUP BY scored.public_uuid HAVING ') . $test . ' ORDER BY scored.public_uuid LIMIT ' . self::BATCH_SIZE;

        return $this->restoreScores(
            $this->connection->fetchAllAssociative(
                $sql,
                $parameters,
                ['uuid' => ParameterType::BINARY, 'upper' => ParameterType::BINARY],
            ),
        );
    }

    /** First/numbered-page prefix: one native ranking, SQL translation collapse and window diagnostics.
     * All eligible prefix identities are returned until page/count needs are proved; exhausted prefixes refill.
     *
     * @param array{score:string,uuid:string,inclusive?:bool}|null $after
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>}|null $scope
     * @param list<string> $seen
     *
     * @return list<array<string,mixed>>
     */
    public function prefix(
        CatalogueQuery $query,
        string $expression,
        ?array $after,
        string $kind,
        bool $scan,
        array $read,
        ?array $scope,
        array $seen,
        int $needed,
        int $limit = self::PREFIX_SIZE,
        int $skip = 0,
    ): array {
        [$where, $parameters, $types] = $this->scope($query, $read, $kind);
        if ([] !== $seen) {
            $where .= ' AND p.id NOT IN (:seen)';
            $parameters['seen'] = $seen;
            $types['seen'] = ArrayParameterType::STRING;
            if (null !== $scope) {
                $scope = [
                    $scope[0] . ' AND p.id NOT IN (:seen)',
                    $scope[1] + ['seen' => $seen],
                    $scope[2] + ['seen' => ArrayParameterType::STRING],
                ];
            }
        }
        [$native, $nativeParameters, $nativeTypes] = $this->selection(
            $query,
            $expression,
            $after,
            $kind,
            $scan,
            $scope,
            $limit,
        );
        $publisher = 'publisher' === $kind;
        $kindField = $publisher ? "MAX(CASE WHEN p.id IS NOT NULL THEN 'publisher' END)" : 'MAX(p.kind)';
        $number = $skip > 0 ? ',ROW_NUMBER() OVER(ORDER BY admitted DESC,score DESC,public_uuid ASC) native_rank' : '';
        $sql = 'SELECT collapsed.*' . $number . ',SUM(admitted) OVER() admitted_count,SUM(translations) OVER() raw_documents,
            FIRST_VALUE(lowest_score) OVER(ORDER BY lowest_score ASC,public_uuid DESC) last_score,
            FIRST_VALUE(lowest_infinite) OVER(ORDER BY lowest_score ASC,public_uuid DESC) last_infinite,
            FIRST_VALUE(public_uuid) OVER(ORDER BY lowest_score ASC,public_uuid DESC) last_uuid
            FROM (SELECT batch.publication_id,batch.public_uuid,MAX(batch.score) score,MAX(batch.score_infinite) score_infinite,MIN(batch.score) lowest_score,MIN(batch.score_infinite) lowest_infinite,COUNT(*) translations,
                MAX(CASE WHEN p.id IS NOT NULL THEN 1 ELSE 0 END) admitted,' . $kindField . ' kind
                FROM (' . $native . ') batch LEFT JOIN ' . ($publisher ? Tables::ACCOUNT : Tables::PUBLICATION)
            . ' p ON p.id=batch.publication_id AND (' . $where . ')
                GROUP BY batch.publication_id,batch.public_uuid) collapsed ORDER BY admitted DESC,score DESC,public_uuid ASC LIMIT '
            . $needed;

        // Keep one diagnostic row even when the requested numbered page is empty.
        if ($skip > 0) {
            $sql = 'SELECT * FROM (' . $sql . ') numbered WHERE native_rank=1 OR native_rank>' . $skip
                . ' ORDER BY native_rank';
        }

        return $this->restoreScores(
            $this->connection->fetchAllAssociative($sql, $nativeParameters + $parameters, $nativeTypes + $types),
        );
    }

    /** Cost signal only: a bounded text sample may choose either complete native SQL plan.
     * It never defines matching, admission, count, score or a result cap.
     */
    public function broad(CatalogueQuery $query, string $kind = 'publication'): bool
    {
        if ('publisher' === $kind) {
            return false;
        }
        $bounds = $this->connection->fetchAssociative(
            'SELECT MIN(id) lo,MAX(id) hi FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT,
        );
        if (false === $bounds || null === $bounds['lo']) {
            return false;
        }
        $lo = (int) $bounds['lo'];
        $hi = (int) $bounds['hi'];
        $keys = [];
        foreach (range(0, 15) as $index) {
            $keys[] = (string) ($lo + (int) floor(($hi - $lo) * $index / 15));
        }
        // Native document IDs legitimately contain large holes after ordinary edits/rebuilds.
        // Seek real existing keys; requiring sampled points themselves to exist sampled only two
        // boundary rows on the retained corpus and chose the wrong broad-count plan.
        // Sample publication hits across every translation; periodic first-locale rows can
        // all miss a term that matches the other translation of every sampled publication.
        $points = implode(
            ' UNION ALL ',
            array_fill(
                0,
                \count($keys),
                '(SELECT publication_id FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT
                . ' WHERE id>=? ORDER BY id LIMIT 1)',
            ),
        );
        $keys = array_values(array_unique(array_map(strval(...), $this->connection->fetchFirstColumn($points, $keys))));
        // An approximate, all-translation cost signal chooses a complete physical plan only.
        // LIKE never determines a result, score, count or admission; MATCH remains authoritative.
        $terms = $bindings = [];
        foreach (array_filter(explode(' ', $this->expression($query))) as $index => $prefix) {
            $name = 'hint' . $index;
            $terms[] = "(title LIKE :$name ESCAPE '=' OR summary LIKE :$name ESCAPE '=' OR body LIKE :$name ESCAPE '=')";
            $bindings[$name] = '%' . str_replace(['=', '_', '%'], ['==', '=_', '=%'], rtrim(ltrim($prefix, '+'), '*'))
                . '%';
        }
        if ([] === $terms) {
            return false;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) sampled,COALESCE(SUM(matched),0) hits FROM
            (SELECT publication_id,MAX(' . implode(' AND ', $terms) . (') matched
                FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT
                . ' WHERE publication_id IN (:keys) GROUP BY publication_id) sample'),
            $bindings + ['keys' => $keys],
            ['keys' => ArrayParameterType::STRING],
        );

        return false !== $row && (int) $row['sampled'] > 0 && 4 * (int) $row['hits'] > (int) $row['sampled'];
    }

    public function expression(CatalogueQuery $query): string
    {
        return PublicationTexts::nativeQuery($query->text);
    }

    /** Native UUID groups already contain every translation at their exact native maximum.
     * A single effective document also supplies its exact native maximum.
     * Only actual multi-translation groups need another native aggregate after a cursor seek.
     *
     * @param list<array<string,mixed>> $candidates
     *
     * @return array<string,array<string,mixed>>
     */
    public function bestRanks(array $candidates, string $expression, bool $publisher, bool $collapsed = false): array
    {
        $ranks = [];
        foreach ($candidates as $candidate) {
            $id = (string) $candidate['publication_id'];
            if (!isset($ranks[$id]) || (float) $candidate['score'] > (float) $ranks[$id]['score']) {
                $ranks[$id] = ['id' => $id, 'score' => $candidate['score']];
            }
        }
        if ($publisher || $collapsed || [] === $ranks) {
            return $ranks;
        }
        $multiple = array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT publication_id FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . '
            WHERE publication_id IN (?) GROUP BY publication_id HAVING COUNT(*)>1',
                [array_map(strval(...), array_keys($ranks))],
                [ArrayParameterType::STRING],
            ),
        );
        $best = $this->ranks($multiple, $expression);
        foreach ($multiple as $id) {
            if (isset($best[$id])) {
                $ranks[$id] = $best[$id];
            } else {
                unset($ranks[$id]);
            }
        }

        return $ranks;
    }

    /** A bounded candidate's lower-scoring translation cannot reintroduce an earlier publication.
     * @param list<string> $ids
     *
     * @return array<string,array<string,mixed>>
     */
    public function ranks(array $ids, string $expression, bool $publisher = false): array
    {
        if ([] === $ids) {
            return [];
        }
        $id = $publisher ? 'd.id' : 'd.publication_id';
        $fields = $publisher ? 'd.display_name' : 'd.title,d.summary,d.body';
        $source = $publisher ? 'account d' : 'publication_search_document d';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . $id . ' id,MAX(MATCH(' . $fields . ') AGAINST(:words IN BOOLEAN MODE)) score,
            MAX(MATCH(' . $fields . ') AGAINST(:words IN BOOLEAN MODE)>' . self::MAX_FINITE . ') score_infinite
            FROM ' . $source . ' WHERE ' . $id . ' IN (:ids) GROUP BY ' . $id . ' HAVING score>0',
            ['ids' => $ids, 'words' => $expression],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_column($this->restoreScores($rows), null, 'id');
    }

    /** @param list<string> $publications
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     *
     * @return list<array<string,mixed>>
     */
    public function admitted(CatalogueQuery $query, array $publications, array $read, string $kind): array
    {
        if ([] === $publications) {
            return [];
        }
        [$where, $parameters, $types] = $this->scope($query, $read, $kind);
        $publisher = 'publisher' === $kind;
        $fields = $publisher ? "p.id,p.public_uuid,'publisher' kind" : 'p.id,p.public_uuid,p.kind';

        return $this->connection->fetchAllAssociative(
            'SELECT ' . $fields . ' FROM ' . ($publisher ? Tables::ACCOUNT : Tables::PUBLICATION)
            . ' p WHERE p.id IN (:ids) AND ' . $where,
            $parameters + ['ids' => $publications],
            $types + ['ids' => ArrayParameterType::STRING],
        );
    }
}
