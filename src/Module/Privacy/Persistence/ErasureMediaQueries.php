<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Selected sole-media metadata and minimal pending deletion only; Core owns all policy/effects.
 * @internal
 */
final readonly class ErasureMediaQueries
{
    public function __construct(private Connection $connection) {}

    /** @return array<string,mixed>|false */
    public function resource(Identity $asset, bool $locator = false): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,public_uuid,publisher_id,uploaded_by,state,version,privacy_required' . ($locator ? ',storage_key'
                : '') . (' FROM ' . Tables::MEDIA_ASSET . ' WHERE public_uuid=? FOR UPDATE'),
            [$asset->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function soleOwner(string $asset, Identity $subject): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT a.id FROM ' . Tables::MEDIA_ASSET . ' a JOIN ' . Tables::OWNERSHIP_SCOPE . ' own ON own.media_asset_id=a.id AND own.resolved=1
            WHERE a.id=? AND NOT EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_MEMBER . ' other JOIN ' . Tables::ACCOUNT . ' x ON x.id=other.account_id WHERE other.scope_id=own.id AND x.public_uuid<>?)
            AND ((a.publisher_id IS NULL AND EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_MEMBER . ' mine JOIN '
            . Tables::ACCOUNT . ' x ON x.id=mine.account_id WHERE mine.scope_id=own.id AND x.public_uuid=?))
                OR EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' parent JOIN ' . Tables::OWNERSHIP_MEMBER
            . ' mine ON mine.scope_id=parent.id JOIN ' . Tables::ACCOUNT . ' x ON x.id=mine.account_id
                    WHERE parent.publisher_id=a.publisher_id AND parent.resolved=1 AND x.public_uuid=?
                    AND NOT EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_MEMBER
            . ' other WHERE other.scope_id=parent.id AND other.account_id<>mine.account_id))) FOR UPDATE',
            [$asset, $subject->bytes(), $subject->bytes(), $subject->bytes()],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /** Necessary internal reference metadata only, never another account's fields.
     * @param list<string> $publications
     */
    public function referencesSupported(string $asset, Identity $subject, array $publications): bool
    {
        $uses = $this->connection->fetchAllAssociative(
            'SELECT id,publication_id FROM ' . Tables::MEDIA_USE . ' WHERE asset_id=? ORDER BY id FOR UPDATE',
            [$asset],
        );
        foreach ($uses as $use) {
            if (!\in_array((string) $use['publication_id'], $publications, true)) {
                return false;
            }
        }

        return false === $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ACCOUNT
            . ' WHERE kind<>\'managed\' AND avatar_asset_id=? AND public_uuid<>? LIMIT 1 FOR UPDATE',
            [$asset, $subject->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        )
            && false === $this->connection->fetchOne(
                'SELECT p.id FROM ' . Tables::ACCOUNT . ' p JOIN ' . Tables::MEDIA_ASSET
                . ' a ON a.id=p.avatar_asset_id WHERE p.kind=\'managed\' AND a.id=? AND (a.publisher_id IS NULL OR p.id<>a.publisher_id) LIMIT 1 FOR UPDATE',
                [$asset],
            );
    }

    public function hasReservation(string $asset): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT asset_id FROM ' . Tables::MEDIA_PRIVACY_WORK . ' WHERE asset_id=? FOR UPDATE',
            [$asset],
        )
            || false !== $this->connection->fetchOne(
                'SELECT asset_id FROM ' . Tables::MEDIA_DELETION_WORK . ' WHERE asset_id=? FOR UPDATE',
                [$asset],
            );
    }

    /** @return array<string,mixed>|false */
    public function pending(string $asset, Identity $subject): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT asset_uuid,storage_key,asset_version FROM ' . Tables::MEDIA_DELETION_WORK
            . ' WHERE asset_id=? AND account_uuid=? FOR UPDATE',
            [$asset, $subject->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @param array<string,mixed> $asset Current exclusively locked sole asset without surviving uses */
    public function reserve(array $asset, Identity $subject, string $rights, string $provenance): void
    {
        $this->writing();
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET avatar_asset_id=NULL WHERE public_uuid=? AND avatar_asset_id=?',
            [$subject->bytes(), $asset['id']],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET avatar_asset_id=NULL WHERE id=? AND avatar_asset_id=?',
            [$asset['publisher_id'], $asset['id']],
        );
        $this->connection->delete(Tables::MEDIA_TEXT, ['asset_id' => $asset['id']]);
        $this->connection->delete(Tables::OWNERSHIP_SCOPE, ['media_asset_id' => $asset['id']]);
        if (1 !== $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET . ' SET publisher_id=NULL,uploaded_by=NULL,state=\'deleting\',privacy_required=1,
            rights=?,provenance=?,sha256=?,mime_type=\'application/octet-stream\',byte_size=1,width=1,height=1,version=version+1 WHERE id=? AND version=? AND state=\'ready\'',
            [$rights, $provenance, str_repeat("\0", 32), $asset['id'], $asset['version']],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
            ],
        )) {
            throw new OperationFailed('erasure.media_reservation_conflict');
        }
        $version = (string) $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::MEDIA_ASSET . ' WHERE id=?',
            [$asset['id']],
        );
        $this->connection->insert(Tables::MEDIA_DELETION_WORK, [
            'asset_id' => $asset['id'],
            'asset_uuid' => $asset['public_uuid'],
            'account_uuid' => $subject->bytes(),
            'storage_key' => $asset['storage_key'],
            'asset_version' => $version,
        ], ['asset_uuid' => ParameterType::BINARY, 'account_uuid' => ParameterType::BINARY]);
    }

    private function writing(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
    }

    /** @return array<string,mixed>|false */
    public function next(?Identity $subject): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT w.asset_id,w.asset_uuid,w.account_uuid,w.storage_key expected_key,w.asset_version,
            a.public_uuid,a.storage_key,a.version,a.state,a.privacy_required,a.publisher_id,a.uploaded_by
            FROM ' . Tables::MEDIA_DELETION_WORK . ' w JOIN ' . Tables::MEDIA_ASSET . ' a ON a.id=w.asset_id') . (null
            === $subject ? '' : ' WHERE w.account_uuid=?') . ' ORDER BY w.asset_id LIMIT 1 FOR UPDATE',
            null === $subject ? [] : [$subject->bytes()],
            null === $subject ? [] : [ParameterType::BINARY],
        );
    }

    public function hasWork(?Identity $subject = null): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT asset_id FROM ' . Tables::MEDIA_DELETION_WORK) . (null === $subject ? ''
                : ' WHERE account_uuid=?') . ' LIMIT 1 ' . ReaderConnection::shareLock($this->connection) . '',
            null === $subject ? [] : [$subject->bytes()],
            null === $subject ? [] : [ParameterType::BINARY],
        );
    }

    public function unused(string $asset): bool
    {
        foreach (
            [
                Tables::MEDIA_USE . '.asset_id',
                Tables::ACCOUNT . '.avatar_asset_id',
                Tables::OWNERSHIP_SCOPE . '.media_asset_id',
                Tables::MEDIA_PRIVACY_WORK . '.asset_id',
            ] as $reference
        ) {
            [$table, $column] = explode('.', $reference);
            $key = Tables::MEDIA_PRIVACY_WORK === $table ? 'asset_id' : 'id';
            if (false !== $this->connection->fetchOne(
                'SELECT ' . $key . ' FROM ' . $table . ' WHERE ' . $column . '=? LIMIT 1 FOR UPDATE',
                [$asset],
            )) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $work Already checked current locator; file removal has succeeded */
    public function complete(array $work): void
    {
        $this->writing();
        if (1 !== $this->connection->executeStatement(
            'DELETE FROM ' . Tables::MEDIA_DELETION_WORK
            . ' WHERE asset_id=? AND asset_uuid=? AND account_uuid=? AND storage_key=? AND asset_version=?',
            [
                $work['asset_id'],
                $work['asset_uuid'],
                $work['account_uuid'],
                $work['expected_key'],
                $work['asset_version'],
            ],
            [
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
            ],
        )
            || 1 !== $this->connection->executeStatement(
                'DELETE FROM ' . Tables::MEDIA_ASSET
                . ' WHERE id=? AND public_uuid=? AND version=? AND state=\'deleting\' AND publisher_id IS NULL AND uploaded_by IS NULL',
                [$work['asset_id'], $work['asset_uuid'], $work['asset_version']],
                [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
            )) {
            throw new OperationFailed('erasure.media_deletion_conflict');
        }
    }
}
