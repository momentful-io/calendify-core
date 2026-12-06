<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SensitiveParameter;

/** Account-before-request locking is owned by Core; no external effects here.
 * @internal
 */
final readonly class ProviderRoleRequestQueries
{
    public function __construct(private Connection $connection) {}

    public function target(Identity $request): ?Identity
    {
        $uuid = $this->connection->fetchOne(
            'SELECT a.public_uuid FROM ' . Tables::PROVIDER_REQUEST . ' r JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=r.account_id WHERE r.public_uuid=?',
            [$request->bytes()],
            [ParameterType::BINARY],
        );

        return false === $uuid ? null : Identity::fromBytes((string) $uuid);
    }

    /** @return array<string,mixed>|false */
    public function current(Identity $request, string $account): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT r.*,a.public_uuid AS account_uuid FROM ' . Tables::PROVIDER_REQUEST . ' r JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=r.account_id WHERE r.public_uuid=? AND r.account_id=? FOR UPDATE',
            [$request->bytes(), $account],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /** @return array<string,mixed>|false */
    public function pending(string $account): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT r.*,a.public_uuid AS account_uuid FROM ' . Tables::PROVIDER_REQUEST . ' r JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=r.account_id WHERE r.account_id=? AND r.state=\'pending\' ORDER BY r.id LIMIT 1 FOR UPDATE',
            [$account],
        );
    }

    public function recentCount(string $account, DateTimeImmutable $since): int
    {
        return (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::PROVIDER_REQUEST . ' WHERE account_id=? AND created_at>=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$account, $since->format('Y-m-d H:i:s.u')],
        );
    }

    public function insert(
        Identity $request,
        string $account,
        #[SensitiveParameter] string $reason,
        DateTimeImmutable $now,
    ): void {
        $this->connection->insert(
            Tables::PROVIDER_REQUEST,
            [
                'public_uuid' => $request->bytes(),
                'account_id' => $account,
                'state' => 'pending',
                'reason' => $reason,
                'created_at' => $now->format('Y-m-d H:i:s.u'),
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    /** @return list<array<string,mixed>> */
    public function page(?string $account, ?Identity $after, int $limit): array
    {
        $where = null === $account ? "r.state='pending'" : 'r.account_id=?';
        $values = null === $account ? [] : [$account];
        $types = null === $account ? [] : [ParameterType::STRING];
        if (null !== $after) {
            $where .= ' AND r.public_uuid>?';
            $values[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT r.*,a.public_uuid AS account_uuid FROM ' . Tables::PROVIDER_REQUEST . ' r JOIN ' . Tables::ACCOUNT
                . ' a ON a.id=r.account_id WHERE ') . $where . ' ORDER BY r.public_uuid LIMIT ' . ($limit + 1) . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            $values,
            $types,
        );
    }

    public function decide(Identity $request, string $state, ?string $reviewer, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::PROVIDER_REQUEST
            . ' SET state=?,reviewed_by=?,reviewed_at=? WHERE public_uuid=? AND state=\'pending\'',
            [$state, $reviewer, $now->format('Y-m-d H:i:s.u'), $request->bytes()],
            [
                ParameterType::STRING,
                null === $reviewer ? ParameterType::NULL : ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
            ],
        );
    }
}
