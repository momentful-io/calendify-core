<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Module\Privacy\ErasureReferenceCursor;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** SQL metadata only; no account JSON, title/body, original bytes, address or other personal state.
 * @internal
 */
final readonly class ErasureReferences
{
    public function __construct(private Connection $connection) {}

    /** @return list<array<string,mixed>> */
    public function page(string $account, string $accountUuid, ?ErasureReferenceCursor $after, int $limit): array
    {
        $membership = ('EXISTS (SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
            . ' m ON m.scope_id=s.id WHERE s.%s=t.id AND m.account_id=?)');
        $queries = [
            ('SELECT \'publisher\' kind,t.id,t.public_uuid,t.version,t.id publisher_id FROM ' . Tables::ACCOUNT
                . ' t WHERE t.kind IN (\'user\',\'managed\') AND (t.created_by=? OR EXISTS (SELECT 1 FROM '
                . Tables::ROLE_ASSIGNMENT . ' r WHERE r.publisher_id=t.id AND r.account_id=?) OR ') . sprintf(
                    $membership,
                    'publisher_id',
                ) . ')',
            ('SELECT \'publication\' kind,t.id,t.public_uuid,t.version,t.publisher_id FROM ' . Tables::PUBLICATION
                    . ' t WHERE EXISTS (SELECT 1 FROM ' . Tables::ROLE_ASSIGNMENT
                    . ' r WHERE r.publication_id=t.id AND r.account_id=?) OR ') . sprintf($membership, 'publication_id'),
            ('SELECT \'media\' kind,t.id,t.public_uuid,t.version,t.publisher_id FROM ' . Tables::MEDIA_ASSET
                    . ' t WHERE t.uploaded_by=? OR (JSON_UNQUOTE(JSON_EXTRACT(t.rights,\'$.schema\'))=\'urn:calendify:payload:media-rights:1\' AND JSON_UNQUOTE(JSON_EXTRACT(t.rights,\'$.data.confirmedBy\'))=?) OR ')
            . sprintf($membership, 'media_asset_id'),
            ('SELECT \'run\' kind,t.id,t.public_uuid,t.version,NULL publisher_id FROM ' . Tables::COLLECTION_RUN
                    . ' t WHERE t.created_by=? OR EXISTS (SELECT 1 FROM ' . Tables::COLLECTION_SUBSCRIPTION
                    . ' c WHERE c.run_id=t.id AND c.account_id=?) OR EXISTS (SELECT 1 FROM ' . Tables::PERSONAL_SELECTION
                    . ' p WHERE p.run_id=t.id AND p.account_id=?) OR ') . sprintf($membership, 'collection_run_id'),
        ];
        $parameters = [
            $account,
            $account,
            $account,
            $account,
            $account,
            $account,
            $accountUuid,
            $account,
            $account,
            $account,
            $account,
            $account,
        ];
        $kind = null === $after ? '' : $after->kind;
        $parameters = [...$parameters, $kind, $kind, $after?->id->bytes() ?? str_repeat("\0", 16)];
        $types = array_fill(0, \count($parameters) - 1, ParameterType::STRING);
        $types[] = ParameterType::BINARY;

        return $this->connection->fetchAllAssociative(
            'SELECT * FROM (' . implode(' UNION ALL ', $queries)
            . ') refs WHERE (kind>? OR (kind=? AND public_uuid>?)) ORDER BY kind,public_uuid LIMIT ' . ($limit + 1),
            $parameters,
            $types,
        );
    }

    public function uploader(string $asset, string $account): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::MEDIA_ASSET . ' WHERE id=? AND uploaded_by=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$asset, $account],
        );
    }
}
