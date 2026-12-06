<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\MasterReferenceQueries;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Selected publisher erasure SQL only. Current plan/consent and the transaction belong to Core.
 * @internal
 */
final readonly class ErasurePublisherQueries
{
    public function __construct(
        private Connection $connection,
        private OperationScope $operationScope,
        private ErasureImportQueries $erasureImportQueries,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** @return array<string,mixed>|false */
    public function resource(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,version,kind FROM ' . Tables::ACCOUNT
            . ' WHERE public_uuid=? AND kind IN (\'user\',\'managed\') FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function soleOwner(string $publisher, Identity $subject): bool
    {
        $scope = $this->connection->fetchAssociative(
            'SELECT id,resolved FROM ' . Tables::OWNERSHIP_SCOPE . ' WHERE publisher_id=? FOR UPDATE',
            [$publisher],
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

    /** Source references must go before selected publication targets; the space itself goes last.
     * @param list<string> $publications
     */
    public function removeImports(string $publisher, array $publications): void
    {
        $this->erasureImportQueries->remove($publisher, $publications);
    }

    /** Delete only after current genuine sole ownership and all reference guards are rechecked. */
    public function remove(string $publisher, bool $keepHumanAccount): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        $recipients = $this->recipients($publisher);
        foreach ($recipients as $account) {
            $this->connection->executeStatement(
                'UPDATE ' . Tables::ACCOUNT . ' SET security_version=security_version+1,version=version+1 WHERE id=?',
                [$account],
            );
        }
        if (!$this->supported($publisher)) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
        $this->connection->delete(Tables::API_CLIENT_CREDENTIAL, ['publisher_id' => $publisher]);
        foreach ([Tables::PERSON, Tables::LOCATION, Tables::FACET] as $table) {
            $this->connection->delete($table, ['publisher_id' => $publisher]);
        }
        $this->connection->delete(Tables::ROLE_ASSIGNMENT, ['publisher_id' => $publisher]);
        $removed = $keepHumanAccount
            ? $this->connection->delete(Tables::OWNERSHIP_SCOPE, ['publisher_id' => $publisher])
            : $this->connection->delete(Tables::ACCOUNT, ['id' => $publisher, 'kind' => 'managed']);
        if (1 !== $removed) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
    }

    /** @return list<mixed> */
    private function recipients(string $publisher): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT account_id FROM ' . Tables::ROLE_ASSIGNMENT
            . ' WHERE publisher_id=? ORDER BY account_id FOR UPDATE',
            [$publisher],
        );
    }

    /** The caller already owns the exclusive publisher lock, fencing new FK children.
     * @param list<string> $deletingPublications
     * @param list<string> $deletingMedia
     */
    public function supported(string $publisher, array $deletingPublications = [], array $deletingMedia = []): bool
    {
        if (!$this->knownReferences() || !$this->credentialsSupported($publisher)
            || !$this->erasureImportQueries->publisherSupported($publisher, $deletingPublications)) {
            return false;
        }
        if ($this->outside(
            'SELECT t.id FROM ' . Tables::MEDIA_ASSET . ' t WHERE t.publisher_id=?',
            't.id',
            $publisher,
            $deletingMedia,
        )) {
            return false;
        }

        if ($this->outside(
            'SELECT t.id FROM ' . Tables::PUBLICATION . ' t WHERE t.publisher_id=?',
            't.id',
            $publisher,
            $deletingPublications,
        )) {
            return false;
        }

        return $this->mastersSupported($publisher, $deletingPublications);
    }

    /** Refuse undeclared restrictive or cascading extension references before durable consent.
     * Known payload-bearing children are checked separately; grants/ownership records are removed.
     */
    public function knownReferences(): bool
    {
        $metadata = $this->operationScope->current();
        $key = 'publisher';
        if (null !== $metadata && array_key_exists($key, $metadata->referenceSchemas)) {
            return $metadata->referenceSchemas[$key];
        }
        $supported = $this->knownReferencesSchema();
        if (null !== $metadata) {
            $metadata->referenceSchemas[$key] = $supported;
        }

        return $supported;
    }

    private function knownReferencesSchema(): bool
    {
        $allowed = [
            Tables::ACCOUNT . '.created_by:' . Tables::ACCOUNT . '.id:SET NULL',
            Tables::ACCOUNT_ACTION . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::API_CLIENT_CREDENTIAL . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::API_CLIENT_CREDENTIAL . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::API_CLIENT_SCOPE . '.credential_id:' . Tables::API_CLIENT_CREDENTIAL . '.id:CASCADE',
            Tables::COLLECTION_SUBSCRIPTION . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::FACET . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::FEED_CREDENTIAL . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::IMPORT_SOURCE . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::LOCATION . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::MEDIA_ASSET . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::MEDIA_ASSET . '.uploaded_by:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::OWNERSHIP_GRANT . '.grant_id:' . Tables::ROLE_ASSIGNMENT . '.id:CASCADE',
            Tables::OWNERSHIP_GRANT . '.scope_id:' . Tables::OWNERSHIP_MEMBER . '.scope_id:CASCADE',
            Tables::OWNERSHIP_GRANT . '.account_id:' . Tables::OWNERSHIP_MEMBER . '.account_id:CASCADE',
            Tables::OWNERSHIP_MEMBER . '.account_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::OWNERSHIP_MEMBER . '.scope_id:' . Tables::OWNERSHIP_SCOPE . '.id:CASCADE',
            Tables::OWNERSHIP_OFFER . '.proposer_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::OWNERSHIP_OFFER . '.recipient_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::OWNERSHIP_OFFER . '.scope_id:' . Tables::OWNERSHIP_SCOPE . '.id:CASCADE',
            Tables::OWNERSHIP_SCOPE . '.publisher_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::PERSON . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::PERSONAL_SELECTION . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::COLLECTION_RUN . '.created_by:' . Tables::ACCOUNT . '.id:SET NULL',
            Tables::PROVIDER_REQUEST . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::PROVIDER_REQUEST . '.reviewed_by:' . Tables::ACCOUNT . '.id:SET NULL',
            Tables::PUBLICATION . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::ROLE_ASSIGNMENT . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
            Tables::ROLE_ASSIGNMENT . '.publisher_id:' . Tables::ACCOUNT . '.id:RESTRICT',
            Tables::SOCIAL_IDENTITY . '.account_id:' . Tables::ACCOUNT . '.id:CASCADE',
        ];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT k.TABLE_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE,r.UPDATE_RULE,(k.TABLE_SCHEMA=DATABASE()) local_table
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.REFERENCED_TABLE_SCHEMA=DATABASE()
            AND k.REFERENCED_TABLE_NAME IN(\'' . Tables::ACCOUNT . '\',\'' . Tables::OWNERSHIP_SCOPE . '\',\''
            . Tables::OWNERSHIP_MEMBER . '\',\'' . Tables::OWNERSHIP_OFFER . '\',\'' . Tables::OWNERSHIP_GRANT . '\',\''
            . Tables::ROLE_ASSIGNMENT . '\',\'' . Tables::API_CLIENT_CREDENTIAL . '\',\'' . Tables::API_CLIENT_SCOPE . '\')
            ORDER BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION LIMIT 65',
        );
        if (\count($rows) > 64) {
            return false;
        }
        foreach ($rows as $row) {
            $key = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'] . ':' . $row['REFERENCED_TABLE_NAME'] . '.'
                . $row['REFERENCED_COLUMN_NAME'] . ':' . $row['DELETE_RULE'];
            if (1 !== (int) $row['local_table'] || !\in_array($row['UPDATE_RULE'], ['NO ACTION', 'RESTRICT'], true)
                || !\in_array($key, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /** Intrinsic access retires with the selected space; never hydrate secrets/selectors/accounts. */
    private function credentialsSupported(string $publisher): bool
    {
        $this->connection
            ->executeQuery(
                'SELECT id FROM ' . Tables::API_CLIENT_CREDENTIAL . ' WHERE publisher_id=? ORDER BY id FOR UPDATE',
                [$publisher],
            )->free();

        return true;
    }

    /** Fixed internal SQL/column identifiers only; values are always bound.
     * @param list<string> $deletingPublications
     */
    private function outside(string $sql, string $column, string $publisher, array $deletingPublications): bool
    {
        $parameters = [$publisher];
        $types = [ParameterType::STRING];
        if ([] !== $deletingPublications) {
            $sql .= ' AND ' . $column . ' NOT IN (?)';
            $parameters[] = $deletingPublications;
            $types[] = ArrayParameterType::STRING;
        }

        return false !== $this->connection->fetchOne($sql . ' LIMIT 1 FOR UPDATE', $parameters, $types);
    }

    /** @param list<string> $deletingPublications */
    private function mastersSupported(string $publisher, array $deletingPublications): bool
    {
        // Lock the actual rows; no payload/schema interpretation is needed for whole-space erasure.
        $present = $this->guardMasters($publisher);
        $references = [
            Tables::LOCATION => [
                [Tables::CONTENT, 'location_id', 'fk_content_location', 'id'],
                [Tables::COLLECTION_LOCATION, 'location_id', 'fk_collection_location_location', 'collection_id'],
            ],
            Tables::PERSON => [[Tables::CONTENT_PERSON, 'person_id', 'fk_content_person_person', 'content_id']],
            Tables::FACET => [[Tables::PUBLICATION_FACET, 'facet_id', 'fk_publication_facet_facet', 'publication_id']],
        ];
        foreach ($references as $target => $dependencies) {
            if (!isset($present[$target])) {
                continue;
            }
            [$table, $column, $constraint] = $dependencies[0];
            $additional = array_map(
                static fn(array $dependency): array => [$dependency[0], $dependency[1], $dependency[2]],
                array_slice($dependencies, 1),
            );
            if ($this->masterReferenceQueries->unmanaged($target, $table, $column, $constraint, $additional)) {
                return false;
            }
            foreach ($dependencies as [$table, $column, , $owner]) {
                if ($this->outside(
                    'SELECT r.' . $owner . ' FROM ' . $target . ' m JOIN ' . $table . ' r ON r.' . $column
                    . '=m.id WHERE m.publisher_id=?',
                    'r.' . $owner,
                    $publisher,
                    $deletingPublications,
                )) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Lock/count actual rows and report present kinds; no unused version/UUID snapshot.
     * @return array<string,true>
     */
    private function guardMasters(string $publisher): array
    {
        $present = [];
        foreach ([Tables::LOCATION, Tables::PERSON, Tables::FACET, Tables::IMPORT_SOURCE] as $table) {
            $ids = $this->connection->fetchFirstColumn(
                'SELECT id FROM ' . $table . ' WHERE publisher_id=? ORDER BY public_uuid FOR UPDATE',
                [$publisher],
            );
            if ([] !== $ids) {
                $present[$table] = true;
            }
        }

        return $present;
    }
}
