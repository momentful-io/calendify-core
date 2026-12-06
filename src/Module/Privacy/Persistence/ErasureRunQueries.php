<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Candidate private starts are locked before account cascades remove their last reference.
 * Automatic orphan cleanup preserves any surviving creator, owner, participation or exact mark;
 * explicit sole-owned deletion has separate current Core admission and does not infer creator rights.
 *
 * @internal
 */
final readonly class ErasureRunQueries
{
    public function __construct(
        private Connection $connection,
        private DeletionReferenceQueries $deletionReferenceQueries,
    ) {}

    /** @return array<string,mixed>|false */
    public function resource(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,public_uuid,version,collection_id FROM ' . Tables::COLLECTION_RUN
            . ' WHERE public_uuid=? FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function account(Identity $subject): string|false
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE public_uuid=? FOR UPDATE',
            [$subject->bytes()],
            [ParameterType::BINARY],
        );

        return false === $id ? false : (string) $id;
    }

    public function soleOwner(string $run, Identity $subject): bool
    {
        $scope = $this->connection->fetchAssociative(
            'SELECT id,resolved FROM ' . Tables::OWNERSHIP_SCOPE . ' WHERE collection_run_id=? FOR UPDATE',
            [$run],
        );
        if (false === $scope || 1 !== (int) $scope['resolved']) {
            return false;
        }
        $owners = $this->connection->fetchFirstColumn(
            'SELECT a.public_uuid FROM ' . Tables::OWNERSHIP_MEMBER . ' m JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=m.account_id WHERE m.scope_id=? ORDER BY a.public_uuid LIMIT 2 FOR UPDATE',
            [$scope['id']],
        );

        return [$subject->bytes()] === $owners;
    }

    public function otherAssociation(string $run, string $account): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' WHERE run_id=? AND account_id<>? LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$run, $account],
        )
            || false !== $this->connection->fetchOne(
                ('SELECT account_id FROM ' . Tables::PERSONAL_SELECTION . ' WHERE run_id=? AND account_id<>? LIMIT 1 ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$run, $account],
            );
    }

    /** Prospective post-account-removal orphan rule, applied after protected intent in the same transaction. */
    public function cleanupForAccount(string $account): void
    {
        $after = '0';
        do {
            $candidates = $this->candidatePage($account, $after);
            if ([] !== $candidates) {
                $after = (string) end($candidates);
            }
            $orphans = $this->removable($candidates, $account);
            $this->removeOwnAssociations($orphans, $account);
            $this->erase($orphans);
        } while (100 === count($candidates));
    }

    /** Same candidate identity rule with a fixed keyset, before account references disappear.
     * @return list<string>
     */
    public function candidatePage(string $account, string $after = '0'): array
    {
        $this->transaction();
        $rows = $this->connection->fetchFirstColumn(
            'SELECT r.id FROM ' . Tables::COLLECTION_RUN . ' r WHERE r.id>? AND (r.created_by=?
            OR EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' s WHERE s.run_id=r.id AND s.account_id=?)
            OR EXISTS(SELECT 1 FROM ' . Tables::PERSONAL_SELECTION
            . ' p WHERE p.run_id=r.id AND p.account_id=?)) ORDER BY r.id LIMIT 100 FOR UPDATE',
            [$after, $account, $account, $account],
        );

        return array_map(strval(...), $rows);
    }

    private function transaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
    }

    /** Exact current or prospective post-account-removal orphan IDs; no private mark fields.
     * @param list<string> $candidates
     *
     * @return list<string>
     */
    public function removable(array $candidates, ?string $account = null): array
    {
        $this->transaction();
        $result = [];
        foreach (array_chunk($candidates, 500) as $chunk) {
            $creator = null === $account ? 'r.created_by IS NULL' : '(r.created_by IS NULL OR r.created_by=?)';
            $other = null === $account ? '' : ' AND %s.account_id<>?';
            $parameters = null === $account ? [$chunk] : [$chunk, $account, $account, $account, $account];
            $types = null === $account
                ? [ArrayParameterType::STRING]
                : [
                    ArrayParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                ];
            $rows = $this->connection->fetchFirstColumn(
                ('SELECT r.id FROM ' . Tables::COLLECTION_RUN . ' r WHERE r.id IN (?) AND ') . $creator . ('
                AND NOT EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' o JOIN ' . Tables::OWNERSHIP_MEMBER
                    . ' m ON m.scope_id=o.id WHERE o.collection_run_id=r.id') . sprintf($other, 'm') . (')
                AND NOT EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' s WHERE s.run_id=r.id') . sprintf(
                        $other,
                        's',
                    ) . (')
                AND NOT EXISTS(SELECT 1 FROM ' . Tables::PERSONAL_SELECTION . ' p WHERE p.run_id=r.id') . sprintf(
                        $other,
                        'p',
                    ) . ') ORDER BY r.id FOR UPDATE',
                $parameters,
                $types,
            );
            $result = [...$result, ...array_map(strval(...), $rows)];
        }

        return $result;
    }

    /** @param list<string> $runs */
    public function removeOwnAssociations(array $runs, string $account): void
    {
        $this->transaction();
        foreach (array_chunk($runs, 500) as $chunk) {
            foreach ([Tables::COLLECTION_SUBSCRIPTION, Tables::PERSONAL_SELECTION] as $table) {
                $this->connection->executeStatement(
                    'DELETE FROM ' . $table . ' WHERE run_id IN (?) AND account_id=?',
                    [$chunk, $account],
                    [ArrayParameterType::STRING, ParameterType::STRING],
                );
            }
        }
    }

    /** Caller proves selected sole custody or exact current orphan status in the same transaction.
     * @param list<string> $runs
     */
    public function erase(array $runs): void
    {
        $this->transaction();
        if ([] === $runs) {
            return;
        }
        if (!$this->deletionReferenceQueries->runs()) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
        foreach (array_chunk($runs, 500) as $chunk) {
            $this->connection->executeStatement(
                'DELETE FROM ' . Tables::COLLECTION_RUN . ' WHERE id IN (?)',
                [$chunk],
                [ArrayParameterType::STRING],
            );
            // Occurrences have their run FK cascade; coverage units deliberately have no FK.
            $this->connection->executeStatement(
                'DELETE e FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' e WHERE e.unit_kind=\'run\' AND e.unit_id IN (?)
                AND NOT EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_RUN . ' r WHERE r.id=e.unit_id)',
                [$chunk],
                [ArrayParameterType::STRING],
            );
        }
    }
}
