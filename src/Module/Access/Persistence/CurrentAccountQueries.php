<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Current-principal rows, with the caller's existing read/write locking semantics. @internal */
final readonly class CurrentAccountQueries
{
    public function __construct(private Connection $connection) {}

    /** @return array<string, mixed>|false */
    public function currentByUuid(Identity $id, bool $write = true): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,kind,state,activated_at,security_version FROM ' . Tables::ACCOUNT
                . ' WHERE public_uuid=? ') . ($write
                ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock(
                    $this->connection,
                ) . ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }
}
