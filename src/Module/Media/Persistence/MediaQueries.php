<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Persistence;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Image\ImageInfo;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;
use SensitiveParameter;

/** Media SQL only. Core admits current actor/scope before private payloads or original bytes.
 * @internal
 */
final readonly class MediaQueries
{
    public function __construct(private Connection $connection) {}

    /** @return array<string,mixed>|false */
    public function metadata(Identity $id, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,publisher_id,uploaded_by,state,version,mime_type,byte_size,width,height FROM '
                . Tables::MEDIA_ASSET . ' WHERE public_uuid=? ') . ($write
                ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @return array<string,mixed> */
    public function payload(string $id): array
    {
        return $this->connection->fetchAssociative(
            ('SELECT sha256,storage_key,rights FROM ' . Tables::MEDIA_ASSET
                . ' WHERE id=? AND OCTET_LENGTH(rights)<=32768 ') . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        ) ?: throw new EnvironmentFailure('media.original_unavailable');
    }

    /** @return array<string,mixed> */
    public function blob(string $id): array
    {
        return $this->connection->fetchAssociative(
            ('SELECT sha256,storage_key FROM ' . Tables::MEDIA_ASSET . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$id],
        ) ?: throw new EnvironmentFailure('media.original_unavailable');
    }

    public function uploadedCount(string $account): int
    {
        return (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::MEDIA_ASSET . ' WHERE uploaded_by=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$account],
        );
    }

    /** @return list<array<string,mixed>> */
    public function page(string $account, ?string $publisher, ?Identity $after, int $limit): array
    {
        $where = null === $publisher ? ('(EXISTS (SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN '
            . Tables::OWNERSHIP_MEMBER
            . ' m ON m.scope_id=s.id WHERE s.media_asset_id=a.id AND s.resolved=1 AND m.account_id=?) OR (a.publisher_id IS NULL AND a.uploaded_by=? AND NOT EXISTS (SELECT 1 FROM '
            . Tables::OWNERSHIP_SCOPE . ' s WHERE s.media_asset_id=a.id AND s.resolved=1)))') : 'a.publisher_id=?';
        $parameters = null === $publisher ? [$account, $account] : [$publisher];
        $types = array_fill(0, \count($parameters), ParameterType::STRING);
        $parameters[] = $after?->bytes() ?? str_repeat("\0", 16);
        $types[] = ParameterType::BINARY;

        return $this->connection->fetchAllAssociative(
            ('SELECT a.public_uuid FROM ' . Tables::MEDIA_ASSET . ' a WHERE ') . $where
            . ' AND a.public_uuid>? ORDER BY a.public_uuid LIMIT ' . ($limit + 1) . ' ' . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            $parameters,
            $types,
        );
    }

    public function ready(string $asset): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET
            . ' SET state=\'ready\',version=version+1 WHERE id=? AND state=\'preparing\'',
            [$asset],
        );
    }

    /** @return array<string,mixed>|false */
    public function textRow(string $asset, string $locale): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT locale,alt_text,caption,credit FROM ' . Tables::MEDIA_TEXT . ' WHERE asset_id=? AND locale=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset, $locale],
        );
    }

    public function textCount(string $asset): int
    {
        return (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::MEDIA_TEXT . ' WHERE asset_id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$asset],
        );
    }

    public function provenance(string $asset): string
    {
        $value = $this->connection->fetchOne(
            ('SELECT provenance FROM ' . Tables::MEDIA_ASSET . ' WHERE id=? AND OCTET_LENGTH(provenance)<=32768 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset],
        );
        if (!\is_string($value)) {
            throw new OperationFailed('media.unsupported_payload');
        }

        return $value;
    }

    public function rightsPayload(string $asset): string
    {
        $value = $this->connection->fetchOne(
            ('SELECT rights FROM ' . Tables::MEDIA_ASSET . ' WHERE id=? AND OCTET_LENGTH(rights)<=32768 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset],
        );

        return is_string($value) ? $value : throw new OperationFailed('media.unsupported_payload');
    }

    /** Public presentation reads only its bounded rights/provenance, never original locators.
     * @return array{rights:string,provenance:string}
     */
    public function presentationPayload(string $asset): array
    {
        $row = $this->connection->fetchAssociative(
            ('SELECT rights,provenance FROM ' . Tables::MEDIA_ASSET
                . ' WHERE id=? AND OCTET_LENGTH(rights)<=32768 AND OCTET_LENGTH(provenance)<=32768 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset],
        );
        if (false === $row || !\is_string($row['rights']) || !\is_string($row['provenance'])) {
            throw new OperationFailed('media.unsupported_payload');
        }

        return ['rights' => $row['rights'], 'provenance' => $row['provenance']];
    }

    /** Ready page assets only; no storage locator, digest, uploader or original bytes.
     * @param list<string> $assets
     *
     * @return array<string,array<string,mixed>>
     */
    public function presentationBatch(array $assets): array
    {
        if (\count($assets) > 101) {
            throw new LogicException('reader.invalid_media_scope');
        }
        if ([] === $assets) {
            return [];
        }
        $from = (' FROM ' . Tables::MEDIA_ASSET
                . ' WHERE id IN (?) AND state=\'ready\' AND OCTET_LENGTH(rights)<=32768 AND OCTET_LENGTH(provenance)<=32768 ORDER BY id ')
            . ReaderConnection::shareLock($this->connection) . '';
        $result = [];
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT id,state,width,height,rights,provenance' . $from,
                [$assets],
                [ArrayParameterType::STRING],
            ) as $row
        ) {
            $result[(string) $row['id']] = $row;
        }

        return $result;
    }

    /** Public defaults of admitted, rights-cleared page assets, with byte admission before hydration.
     * @param list<string> $assets
     * @param list<string> $locales
     *
     * @return array<string,array<string,array{alt_text:?string,caption:?string,credit:?string}>>
     */
    public function presentationTexts(array $assets, array $locales): array
    {
        if (\count($assets) > 101 || \count($locales) > 505) {
            throw new LogicException('reader.invalid_media_scope');
        }
        if ([] === $assets || [] === $locales) {
            return [];
        }
        $from = (' FROM ' . Tables::MEDIA_TEXT
                . ' WHERE asset_id IN (?) AND locale IN (?) ORDER BY asset_id,locale LIMIT ') . (\count($assets)
                * \count($locales) + 1) . ' ' . ReaderConnection::shareLock($this->connection) . '';
        $parameters = [$assets, $locales];
        $types = [ArrayParameterType::STRING, ArrayParameterType::STRING];
        $texts = [];
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT asset_id,locale,alt_text,caption,credit' . $from,
                $parameters,
                $types,
            ) as $row
        ) {
            /* @var array{asset_id:int|string,locale:string,alt_text:?string,caption:?string,credit:?string} $row Projected nullable VARCHAR columns. */
            $texts[(string) $row['asset_id']][strtolower((string) $row['locale'])] = [
                'alt_text' => $row['alt_text'],
                'caption' => $row['caption'],
                'credit' => $row['credit'],
            ];
        }

        return $texts;
    }

    public function text(string $asset, MediaText $text): void
    {
        $locale = strtolower($text->locale);
        $exists = false !== $this->connection->fetchOne(
            'SELECT asset_id FROM ' . Tables::MEDIA_TEXT . ' WHERE asset_id=? AND locale=? FOR UPDATE',
            [$asset, $locale],
        );
        $fields = ['alt_text' => $text->alt, 'caption' => $text->caption, 'credit' => $text->credit];
        $exists ? $this->connection->update(Tables::MEDIA_TEXT, $fields, ['asset_id' => $asset, 'locale' => $locale])
            : $this->connection->insert(Tables::MEDIA_TEXT, ['asset_id' => $asset, 'locale' => $locale] + $fields);
    }

    public function insert(
        Identity $id,
        string $key,
        string $digest,
        string $account,
        ?string $publisher,
        ImageInfo $image,
        int $bytes,
        string $provenance,
        #[SensitiveParameter] string $rights,
    ): void {
        $this->connection->insert(Tables::MEDIA_ASSET, [
            'public_uuid' => $id->bytes(),
            'storage_key' => $key,
            'sha256' => $digest,
            'uploaded_by' => $account,
            'publisher_id' => $publisher,
            'state' => 'preparing',
            'mime_type' => $image->mime,
            'width' => $image->width,
            'height' => $image->height,
            'byte_size' => $bytes,
            'provenance' => $provenance,
            'rights' => $rights,
        ], ['public_uuid' => ParameterType::BINARY, 'sha256' => ParameterType::BINARY]);
    }

    /** The caller holds the root lock; related text writes share this single revision. */
    public function edit(string $asset, ?string $rights, ?string $provenance): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET
            . ' SET rights=COALESCE(?,rights),provenance=COALESCE(?,provenance),version=version+1 WHERE id=?',
            [$rights, $provenance, $asset],
        );
    }

    /** @return list<array<string,mixed>> */
    public function texts(string $asset): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT locale,alt_text,caption,credit FROM ' . Tables::MEDIA_TEXT . ' WHERE asset_id=? ORDER BY locale ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset],
        );
    }

    public function invalidateUses(string $asset, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION
            . ' SET version=version+1,updated_at=? WHERE id IN (SELECT publication_id FROM ' . Tables::MEDIA_USE
            . ' WHERE asset_id=?) ORDER BY id',
            [$now->format('Y-m-d H:i:s.u'), $asset],
        );
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET version=version+1 WHERE avatar_asset_id=? ORDER BY id',
            [$asset],
        );
    }

    public function referenced(string $asset): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::MEDIA_USE . ' WHERE asset_id=? LIMIT 1 ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$asset],
        )
            || false !== $this->connection->fetchOne(
                ('SELECT id FROM ' . Tables::ACCOUNT . ' WHERE avatar_asset_id=? LIMIT 1 ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$asset],
            )
            || false !== $this->connection->fetchOne(
                ('SELECT asset_id FROM ' . Tables::MEDIA_PRIVACY_WORK . ' WHERE asset_id=? ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$asset],
            )
            || false !== $this->connection->fetchOne(
                ('SELECT asset_id FROM ' . Tables::MEDIA_DELETION_WORK . ' WHERE asset_id=? ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$asset],
            );
    }

    public function markDeleting(string $asset): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET
            . ' SET state=\'deleting\',version=version+1 WHERE id=? AND state IN (\'preparing\',\'ready\')',
            [$asset],
        );
    }

    /** Explicit maintenance only; account-erasure reservations have their own cleanup participant.
     * @return array<string,mixed>|false
     */
    public function pendingDeletion(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,public_uuid,storage_key FROM ' . Tables::MEDIA_ASSET
            . ' WHERE state=\'deleting\' AND privacy_required=0 ORDER BY id LIMIT 1 FOR UPDATE',
        );
    }

    public function delete(string $asset): void
    {
        $this->connection->delete(Tables::MEDIA_ASSET, ['id' => $asset]);
    }
}
