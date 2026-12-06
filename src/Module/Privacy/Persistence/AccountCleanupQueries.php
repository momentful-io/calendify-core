<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Outstanding host/file cleanup only, inserted atomically with account removal. */
final readonly class AccountCleanupQueries
{
    public function __construct(private Connection $connection) {}

    /** @param list<string> $participants */
    public function enqueue(Identity $account, array $participants, DateTimeImmutable $now): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        foreach ($participants as $key) {
            $this->connection->insert(Tables::ACCOUNT_CLEANUP, [
                'account_uuid' => $account->bytes(),
                'participant_key' => $key,
                'created_at' => $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            ], ['account_uuid' => ParameterType::BINARY]);
        }
    }

    /** @return list<string> */
    public function participants(Identity $account): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT participant_key FROM ' . Tables::ACCOUNT_CLEANUP . ' WHERE account_uuid=? ORDER BY participant_key',
            [$account->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function complete(Identity $account, string $participant): void
    {
        $this->connection->delete(
            Tables::ACCOUNT_CLEANUP,
            ['account_uuid' => $account->bytes(), 'participant_key' => $participant],
            ['account_uuid' => ParameterType::BINARY],
        );
    }

    /** @return list<Identity> */
    public function pending(int $limit): array
    {
        return array_map(
            Identity::fromBytes(...),
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT account_uuid FROM ' . Tables::ACCOUNT_CLEANUP . ' ORDER BY account_uuid LIMIT ?',
                [$limit],
                [ParameterType::INTEGER],
            ),
        );
    }

    /** @param list<string> $uuids
     * @return list<array<string,mixed>>
     */
    public function restored(array $uuids): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT public_uuid,state FROM ' . Tables::ACCOUNT
            . ' WHERE kind=\'user\' AND public_uuid IN (?) ORDER BY public_uuid',
            [array_map(static fn(string $uuid): string => Identity::fromString($uuid)->bytes(), $uuids)],
            [ArrayParameterType::BINARY],
        );
    }
}
