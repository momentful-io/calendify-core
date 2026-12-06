<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class DeletionQueries
{
    public function __construct(private Connection $connection) {}

    /** @param array<string,array<string,mixed>> $targets Already locked/admitted roots
     * @return DeletionPlan Current dependent revisions, constructed only inside the write transaction
     */
    public function currentPlan(DeletionPlan $selection, array $targets): DeletionPlan
    {
        $parents = [];
        $main = [];
        foreach (array_keys($selection->targets) as $id) {
            $row = $targets[$id];
            foreach ($this->parentVersions((string) $row['id']) as $parent) {
                $key = (string) Identity::fromBytes((string) $parent['public_uuid']);
                if (!isset($selection->targets[$key])) {
                    $parents[$key] = (string) $parent['version'];
                }
            }
            foreach ($this->mainVersions((string) $row['id']) as $child) {
                $key = (string) Identity::fromBytes((string) $child['public_uuid']);
                if (!isset($selection->targets[$key])) {
                    $main[$key] = (string) $child['version'];
                }
            }
        }

        return new DeletionPlan($selection->targets, $parents, $main);
    }

    /** Current root lock fences new FK associations; no title/body/payload is selected.
     * @return list<array<string,mixed>>
     */
    public function parentVersions(string $target): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT DISTINCT p.public_uuid,p.version FROM ' . Tables::COLLECTION_ITEM . ' i JOIN '
                . Tables::PUBLICATION . ' p ON p.id=i.collection_id
            WHERE i.child_id=? AND i.collection_id<>? ORDER BY p.public_uuid ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$target, $target],
        );
    }

    /** @return list<array<string,mixed>> */
    public function mainVersions(string $target): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT public_uuid,version FROM ' . Tables::PUBLICATION . ' WHERE main_collection_id=? AND id<>?
            ORDER BY public_uuid ') . ReaderConnection::shareLock($this->connection) . '',
            [$target, $target],
        );
    }

    /**
     * @param list<string> $targets
     *
     * @return list<mixed>
     */
    public function grantRecipients(array $targets): array
    {
        $slots = $this->slots($targets);

        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT a.public_uuid FROM ' . Tables::ROLE_ASSIGNMENT . ' r JOIN ' . Tables::ACCOUNT
                . ' a ON a.id=r.account_id WHERE r.publication_id IN (') . $slots . ')',
            $targets,
        );
    }

    /** @param list<string> $ids */
    private function slots(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    /**
     * @param list<string> $targets
     *
     * @return list<mixed>
     */
    public function currentGrantRecipients(array $targets): array
    {
        $slots = $this->slots($targets);

        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT account_id FROM ' . Tables::ROLE_ASSIGNMENT . ' WHERE publication_id IN (') . $slots
            . ') ' . ReaderConnection::shareLock($this->connection) . '',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     *
     * @return list<array<string,mixed>>
     */
    public function membershipReferences(array $targets): array
    {
        $slots = $this->slots($targets);

        return $this->connection->fetchAllAssociative(
            ('SELECT collection_id FROM ' . Tables::COLLECTION_ITEM . ' WHERE child_id IN (') . $slots
            . ') OR collection_id IN (' . $slots . ') ' . ReaderConnection::shareLock($this->connection) . '',
            [...$targets, ...$targets],
        );
    }

    /**
     * @param list<string> $targets
     *
     * @return list<mixed>
     */
    public function mainReferences(array $targets): array
    {
        $slots = $this->slots($targets);

        return $this->connection->fetchFirstColumn(
            ('SELECT id FROM ' . Tables::PUBLICATION . ' WHERE main_collection_id IN (') . $slots . ') AND id NOT IN ('
            . $slots . ') ' . ReaderConnection::shareLock($this->connection) . '',
            [...$targets, ...$targets],
        );
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     */
    public function referenceVersion(array $rows, string $id): mixed
    {
        return $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::PUBLICATION . ' WHERE id=?',
            [$rows[$id]['id']],
        );
    }

    /**
     * @param list<string> $chunk
     */
    public function clearMain(array $chunk): int|string
    {
        return $this->connection->executeStatement(
            ('UPDATE ' . Tables::PUBLICATION . ' SET main_collection_id=NULL WHERE id IN (') . implode(
                ',',
                array_fill(0, count($chunk), '?'),
            ) . ')',
            $chunk,
        );
    }

    /**
     * @param list<string> $chunk
     */
    public function advanceRelated(DateTimeImmutable $now, array $chunk): int|string
    {
        $slots = $this->slots($chunk);

        return $this->connection->executeStatement(
            ('UPDATE ' . Tables::PUBLICATION . ' SET version=version+1,updated_at=? WHERE id IN (') . $slots . ')',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                ...$chunk,
            ],
        );
    }

    /**
     * @param list<string> $chunk
     */
    public function invalidateRecipients(array $chunk): int|string
    {
        return $this->connection->executeStatement(
            ('UPDATE ' . Tables::ACCOUNT . ' SET security_version=security_version+1,version=version+1 WHERE id IN (')
            . implode(',', array_fill(0, count($chunk), '?')) . ')',
            $chunk,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeSelections(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::PERSONAL_SELECTION . ' WHERE publication_id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeSubscriptions(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' WHERE collection_id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removePlacements(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::COLLECTION_ITEM . ' WHERE collection_id IN (') . $slots . ') OR child_id IN ('
            . $slots . ')',
            [...$targets, ...$targets],
        );
    }

    /**
     * @param list<string> $targets
     */
    public function clearSchedules(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('UPDATE ' . Tables::CONTENT . ' SET canonical_schedule_id=NULL WHERE id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function clearContexts(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('UPDATE ' . Tables::COLLECTION . ' SET context_content_id=NULL WHERE id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeCredentials(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::API_CLIENT_CREDENTIAL . ' WHERE publication_id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeGrants(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::ROLE_ASSIGNMENT . ' WHERE publication_id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeCoverage(array $targets): int|string
    {
        $ruleQuery = $this->rulesQuery($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' WHERE unit_kind=\'series\' AND unit_id IN (')
            . $ruleQuery . ')',
            $targets,
        );
    }

    /** @param list<string> $ids */
    private function rulesQuery(array $ids): string
    {
        return ('SELECT id FROM ' . Tables::TIME_RULE . ' WHERE content_id IN (') . $this->slots($ids) . ')';
    }

    /**
     * @param list<string> $targets
     */
    public function removeOverrides(array $targets): int|string
    {
        $ruleQuery = $this->rulesQuery($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::OCCURRENCE_OVERRIDE . ' WHERE rule_id IN (') . $ruleQuery . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeOccurrences(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::CACHE_OCCURRENCE . ' WHERE content_id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removeRules(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::TIME_RULE . ' WHERE content_id IN (') . $slots . ')',
            $targets,
        );
    }

    /**
     * @param list<string> $targets
     */
    public function removePublications(array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::PUBLICATION . ' WHERE id IN (') . $slots . ')',
            $targets,
        );
    }

    /** Erasure separately proves imported mappings and selected sole runs; ordinary callers retain both blockers.
     * @param list<string> $targets
     * @param list<string> $deletingRuns Independently validated selected current run IDs
     */
    public function hasBlockingReferences(
        array $targets,
        bool $checkExternalIdentities = true,
        array $deletingRuns = [],
    ): bool {
        $slots = implode(',', array_fill(0, count($targets), '?'));
        $references = $checkExternalIdentities ? [
            Tables::EXTERNAL_IDENTITY . '.publication_id',
            Tables::COLLECTION_RUN . '.collection_id',
        ] : [Tables::COLLECTION_RUN . '.collection_id'];
        foreach ($references as $reference) {
            [$table, $field] = explode('.', $reference);
            $sql = 'SELECT id FROM ' . $table . ' WHERE ' . $field . ' IN (' . $slots . ')';
            $parameters = $targets;
            if (Tables::COLLECTION_RUN === $table && [] !== $deletingRuns) {
                $sql .= ' AND id NOT IN (' . $this->slots($deletingRuns) . ')';
                $parameters = [...$parameters, ...$deletingRuns];
            }
            if (false !== $this->connection->fetchOne(
                $sql . ' LIMIT 1 ' . ReaderConnection::shareLock($this->connection) . '',
                $parameters,
            )) {
                return true;
            }
        }

        return $this->canonicalBlockers($targets);
    }

    /** @param list<string> $targets */
    private function canonicalBlockers(array $targets): bool
    {
        $slots = $this->slots($targets);
        foreach (
            [
                Tables::CONTENT . '.canonical_schedule_id',
                Tables::COLLECTION . '.context_content_id',
            ] as $reference
        ) {
            [$table, $field] = explode('.', $reference);
            $parameters = $targets;
            $types = array_fill(0, count($targets), ParameterType::STRING);
            $remaining = 'x.id NOT IN (' . $slots . ')';
            $parameters = [...$parameters, ...$targets];
            $types = [...$types, ...$types];
            if (false !== $this->connection->fetchOne(
                'SELECT x.id FROM ' . $table . ' x WHERE x.' . $field . ' IN (' . $slots . ') AND ' . $remaining
                . ' LIMIT 1 ' . ReaderConnection::shareLock($this->connection) . '',
                $parameters,
                $types,
            )) {
                return true;
            }
        }

        return false;
    }
}
