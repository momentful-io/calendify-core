<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Image\ImageInfo;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Account-independent private original work. Caller owns current consent/custody, exclusive
 * transaction fencing and all image/file effects; this adapter owns only SQL.
 *
 * @internal
 */
final readonly class ErasureOriginalQueries
{
    public function __construct(private Connection $connection, private ErasureMediaQueries $erasureMediaQueries) {}

    /** Fixed-size locked keyset; oversized payloads remain explicit null sentinels, never skipped.
     * @return list<array<string,mixed>>
     */
    public function uploadedPage(string $account, ?Identity $after): array
    {
        $parameters = [$account, $after?->bytes() ?? str_repeat("\0", 16)];
        $types = [ParameterType::STRING, ParameterType::BINARY];

        return $this->connection->fetchAllAssociative(
            'SELECT id,public_uuid,publisher_id,uploaded_by,state,sha256,storage_key,version,
            CASE WHEN OCTET_LENGTH(rights)<=32768 THEN rights ELSE NULL END AS rights,
            CASE WHEN OCTET_LENGTH(provenance)<=32768 THEN provenance ELSE NULL END AS provenance
            FROM ' . Tables::MEDIA_ASSET
            . ' a WHERE uploaded_by=? AND public_uuid>? ORDER BY public_uuid LIMIT 50 FOR UPDATE',
            $parameters,
            $types,
        );
    }

    /** No file effect: the target was completely inspected before this reservation is persisted.
     * @param array<string,mixed> $asset Locked current ready original
     */
    public function reserve(
        array $asset,
        Identity $subject,
        string $targetDigest,
        ImageInfo $target,
        int $bytes,
        string $rights,
    ): string {
        $this->writing();
        $this->connection->insert(
            Tables::MEDIA_PRIVACY_WORK,
            [
                'asset_id' => $asset['id'],
                'account_uuid' => $subject->bytes(),
                'expected_sha256' => $asset['sha256'],
                'replacement_sha256' => $targetDigest,
                'mime_type' => $target->mime,
                'byte_size' => $bytes,
                'width' => $target->width,
                'height' => $target->height,
            ],
            [
                'account_uuid' => ParameterType::BINARY,
                'expected_sha256' => ParameterType::BINARY,
                'replacement_sha256' => ParameterType::BINARY,
            ],
        );
        $changed = $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET . ' SET uploaded_by=NULL,rights=?,state=\'privacy\',privacy_required=1,version=version+1
            WHERE id=? AND state=\'ready\' AND sha256=? AND uploaded_by=?',
            [$rights, $asset['id'], $asset['sha256'], $asset['uploaded_by']],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
        if (1 !== $changed) {
            throw new OperationFailed('erasure.original_reservation_conflict');
        }

        return (string) $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::MEDIA_ASSET . ' WHERE id=?',
            [$asset['id']],
        );
    }

    private function writing(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
    }

    /** @return array<string,mixed>|false */
    public function nextWork(Identity $subject): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT w.asset_id,w.account_uuid,w.expected_sha256,w.replacement_sha256,
            w.mime_type AS target_mime,w.byte_size AS target_size,w.width AS target_width,w.height AS target_height,
            a.public_uuid,a.storage_key,a.sha256,a.state,a.privacy_required,a.publisher_id,a.uploaded_by
            FROM ' . Tables::MEDIA_PRIVACY_WORK . ' w JOIN ' . Tables::MEDIA_ASSET
            . ' a ON a.id=w.asset_id WHERE w.account_uuid=? ORDER BY w.asset_id LIMIT 1 FOR UPDATE',
            [$subject->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function hasWork(?Identity $subject = null): bool
    {
        return false !== (null === $subject
                ? $this->connection->fetchOne(
                    ('SELECT asset_id FROM ' . Tables::MEDIA_PRIVACY_WORK . ' LIMIT 1 ') . ReaderConnection::shareLock(
                        $this->connection,
                    ) . '',
                )
                : $this->connection->fetchOne(
                    ('SELECT asset_id FROM ' . Tables::MEDIA_PRIVACY_WORK . ' WHERE account_uuid=? LIMIT 1 ')
                    . ReaderConnection::shareLock($this->connection) . '',
                    [$subject->bytes()],
                    [ParameterType::BINARY],
                ))
            || $this->erasureMediaQueries->hasWork($subject);
    }

    /** Physical target is already durable; atomically promote its catalogue and remove work.
     * @param array<string,mixed> $work Current exclusively locked reservation and original
     */
    public function promote(array $work): string
    {
        $this->writing();
        $changed = $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET . ' SET sha256=?,mime_type=?,byte_size=?,width=?,height=?,state=\'ready\',version=version+1
            WHERE id=? AND state=\'privacy\' AND privacy_required=1 AND sha256=?',
            [
                $work['replacement_sha256'],
                $work['target_mime'],
                $work['target_size'],
                $work['target_width'],
                $work['target_height'],
                $work['asset_id'],
                $work['expected_sha256'],
            ],
            [
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
            ],
        );
        if (1 !== $changed
            || 1 !== $this->connection->executeStatement(
                'DELETE FROM ' . Tables::MEDIA_PRIVACY_WORK . ' WHERE asset_id=?',
                [$work['asset_id']],
            )) {
            throw new OperationFailed('erasure.original_promotion_conflict');
        }

        return (string) $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::MEDIA_ASSET . ' WHERE id=?',
            [$work['asset_id']],
        );
    }
}
