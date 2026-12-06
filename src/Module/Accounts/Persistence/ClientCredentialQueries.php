<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Bounded restricted metadata only. Hashes, account payloads and original secrets are never selected.
 * @internal
 */
final readonly class ClientCredentialQueries
{
    private const COLUMNS = 'c.id,c.public_uuid,a.public_uuid account_uuid,p.public_uuid publisher_uuid,t.public_uuid publication_uuid,c.created_at,c.expires_at,c.revoked_at';
    private const FROM = (' FROM ' . Tables::API_CLIENT_CREDENTIAL . ' c JOIN ' . Tables::ACCOUNT . ' a ON a.id=c.account_id
        LEFT JOIN ' . Tables::ACCOUNT . ' p ON p.id=c.publisher_id LEFT JOIN ' . Tables::PUBLICATION
        . ' t ON t.id=c.publication_id');

    public function __construct(private Connection $connection) {}

    /** @return list<array<string,mixed>> */
    public function page(?Identity $account, ?Identity $after, int $limit): array
    {
        $parameters = [$after?->bytes() ?? str_repeat("\0", 16)];
        $types = [ParameterType::BINARY];
        $where = ' WHERE c.public_uuid>?';
        if (null !== $account) {
            $where .= ' AND a.public_uuid=?';
            $parameters[] = $account->bytes();
            $types[] = ParameterType::BINARY;
        }

        return $this->connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . self::FROM . $where . ' ORDER BY c.public_uuid LIMIT ' . ($limit + 1) . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );
    }

    /** @return array<string,mixed>|false */
    public function one(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . self::FROM . ' WHERE c.public_uuid=? ' . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }
}
