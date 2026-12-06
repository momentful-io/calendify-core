<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Persistence;

use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class SelectionQueries
{
    public function __construct(private Connection $connection) {}

    /** @param list<string> $whole
     * @param list<string> $rules
     *
     * @return array{string,list<mixed>,list<ArrayParameterType>} authoritative rule alias r
     */
    public static function sourceScope(array $whole, array $rules): array
    {
        $terms = $parameters = $types = [];
        if ([] !== $whole) {
            $terms[] = 'r.content_id IN (?)';
            $parameters[] = $whole;
            $types[] = ArrayParameterType::STRING;
        }
        if ([] !== $rules) {
            $terms[] = 'r.id IN (?)';
            $parameters[] = $rules;
            $types[] = ArrayParameterType::STRING;
        }

        return [[] === $terms ? '0' : '(' . implode(' OR ', $terms) . ')', $parameters, $types];
    }

    /** Non-identifying aggregate for already admitted content; one active human despite several marks.
     * @param list<string> $publications At most 100 current internal keys
     *
     * @return array<string,int> Prefixed internal content key → distinct active human favorite count
     */
    public function popularity(array $publications): array
    {
        if (\count($publications) > 100) {
            throw new LogicException('reader.invalid_ranking_scope');
        }
        if ([] === $publications) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.publication_id,COUNT(DISTINCT s.account_id) favorites
            FROM ' . Tables::PERSONAL_SELECTION . ' s JOIN ' . Tables::ACCOUNT . ' a ON a.id=s.account_id AND a.kind=\'user\' AND a.state=\'active\'
            WHERE s.publication_id IN (?) AND s.kind IN (\'like\',\'agenda\') GROUP BY s.publication_id',
            [$publications],
            [ArrayParameterType::STRING],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts['p' . $row['publication_id']] = (int) $row['favorites'];
        }

        return $counts;
    }

    /** @param list<string> $whole
     * @param list<string> $rules
     *
     * @return array<string,true>
     */
    public function exceptional(array $whole, array $rules): array
    {
        $exceptional = [];
        // Keep distinct owner and exact-rule keysets on their own indexes; an OR can
        // turn a small restored scope into a full-table scan under stale statistics.
        foreach (
            [
                ['r.content_id', 'ix_rule_read_content', $whole],
                ['r.id', 'PRIMARY', $rules],
            ] as [$column, $index, $keys]
        ) {
            foreach (array_chunk($keys, 500) as $batch) {
                $sql = ('SELECT DISTINCT r.content_id FROM ' . Tables::TIME_RULE . ' r FORCE INDEX (') . $index . (')
                    LEFT JOIN ' . Tables::OCCURRENCE_OVERRIDE
                        . ' o FORCE INDEX (uq_override_key) ON o.rule_id=r.id WHERE ') . $column . ' IN (?) AND
                    (r.read_supported<>1 OR o.id IS NOT NULL)';
                foreach ($this->connection->fetchFirstColumn($sql, [$batch], [ArrayParameterType::STRING]) as $id) {
                    $exceptional['p' . $id] = true;
                }
            }
        }

        return $exceptional;
    }
}
