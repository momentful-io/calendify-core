<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence\Fixed;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Authoritative native input verification; it never constructs an unused temporal copy.
 * @internal
 */
final readonly class FixedSourceVerification
{
    public function __construct(private Connection $connection) {}

    /**
     * @param list<mixed> $parameters
     * @param list<ParameterType|ArrayParameterType> $types
     *
     * @return array{complete:bool,supported:bool,units:int,maximum_unit_bytes:int}
     */
    public function check(string $where, array $parameters, array $types): array
    {
        $sql = ('SELECT COUNT(*) units,COALESCE(MIN(r.read_supported),1) supported,COALESCE(MAX(r.read_bytes),0) maximum_unit_bytes,
            COALESCE(SUM(EXISTS(SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE
                . ' o WHERE o.rule_id=r.id)),0) overrides FROM ' . Tables::TIME_RULE . ' r
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=r.content_id JOIN ' . Tables::CONTENT
                . ' c ON c.id=p.id LEFT JOIN ' . Tables::COLLECTION . ' l ON l.id=p.id WHERE (') . $where . ')';
        $row = $this->connection->fetchAssociative($sql, $parameters, $types);
        if (false === $row) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }

        return [
            'complete' => true,
            'supported' => (bool) $row['supported'] && 0 === (int) $row['overrides'],
            'units' => (int) $row['units'],
            'maximum_unit_bytes' => (int) $row['maximum_unit_bytes'],
        ];
    }
}
