<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Run/subscription SQL only. Current owner, graph and read admission stay in Core. @internal */
final readonly class ProgrammeRunQueries
{
    public function __construct(private Connection $connection, private StorageKeys $storageKeys) {}

    public function exists(Identity $run): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::COLLECTION_RUN . ' WHERE public_uuid=? FOR UPDATE',
            [$run->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @return array<string,mixed>|false */
    public function owned(string $account, Identity $run, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT r.id,r.public_uuid,r.collection_id,r.anchor_date,r.timezone,s.state,s.id subscription_id,p.public_uuid collection_uuid
            FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' s JOIN ' . Tables::COLLECTION_RUN . ' r ON r.id=s.run_id JOIN '
                . Tables::PUBLICATION . ' p ON p.id=r.collection_id
            WHERE s.account_id=? AND r.public_uuid=? ') . ($write
                ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock(
                    $this->connection,
                ) . ''),
            [$account, $run->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @return list<array<string,mixed>> */
    public function page(string $account, ?Identity $after, int $limit, ?string $collection = null): array
    {
        $cursor = null === $after ? '' : ' AND r.public_uuid>?';
        $parameters = null === $after ? [$account] : [$account, $after->bytes()];
        $types = null === $after ? [ParameterType::STRING] : [ParameterType::STRING, ParameterType::BINARY];
        if (null !== $collection) {
            $cursor .= ' AND r.collection_id=?';
            $parameters[] = $collection;
            $types[] = ParameterType::STRING;
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT r.id,r.public_uuid,r.collection_id,r.anchor_date,r.timezone,s.state,p.public_uuid collection_uuid
            FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' s JOIN ' . Tables::COLLECTION_RUN . ' r ON r.id=s.run_id JOIN '
                . Tables::PUBLICATION . ' p ON p.id=r.collection_id
            WHERE s.account_id=? AND s.state=\'active\'') . $cursor . ' ORDER BY r.public_uuid LIMIT ' . ($limit + 1)
            . ' ' . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );
    }

    /** Public aggregate only: one active human per programme, irrespective of independent starts. */
    public function subscribers(string $programme): int
    {
        return $this->subscriberCounts([$programme])['p' . $programme] ?? 0;
    }

    /** Public aggregate over independently admitted collections; no preference/participant identities.
     * @param list<string> $collections
     *
     * @return array<string,int> keys are prefixed internal collection IDs
     */
    public function subscriberCounts(array $collections): array
    {
        if ([] === $collections) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT targets.collection_id,COUNT(DISTINCT targets.account_id) subscribers
            FROM (SELECT collection_id,account_id FROM ' . Tables::COLLECTION_SUBSCRIPTION . '
                  WHERE collection_id IN (:collections) AND state=\'active\'
                  UNION ALL
                  SELECT r.collection_id,s.account_id FROM ' . Tables::COLLECTION_RUN . ' r JOIN '
            . Tables::COLLECTION_SUBSCRIPTION . ' s ON s.run_id=r.id
                  WHERE r.collection_id IN (:collections) AND s.state=\'active\') targets
            JOIN ' . Tables::ACCOUNT . ' a ON a.id=targets.account_id AND a.kind=\'user\' AND a.state=\'active\'
            GROUP BY targets.collection_id',
            ['collections' => $collections],
            ['collections' => ArrayParameterType::STRING],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts['p' . $row['collection_id']] = (int) $row['subscribers'];
        }

        return $counts;
    }

    public function insert(
        string $account,
        Identity $run,
        string $programme,
        string $date,
        string $zone,
        string $now,
    ): string {
        $this->connection->insert(Tables::COLLECTION_RUN, [
            'public_uuid' => $run->bytes(),
            'collection_id' => $programme,
            'created_by' => $account,
            'anchor_date' => $date,
            'timezone' => $zone,
            'created_at' => $now,
        ], ['public_uuid' => ParameterType::BINARY]);
        $internal = $this->storageKeys->inserted();
        $this->connection->insert(
            Tables::COLLECTION_SUBSCRIPTION,
            ['account_id' => $account, 'run_id' => $internal, 'state' => 'active', 'created_at' => $now],
        );

        return $internal;
    }

    public function end(string $account, string $run): void
    {
        $this->connection->update(
            Tables::COLLECTION_SUBSCRIPTION,
            ['state' => 'ended'],
            ['account_id' => $account, 'run_id' => $run],
        );
    }

    /** @param list<string> $publications Independently admitted internal publication keys
     * @param list<string> $locales
     *
     * @return list<array<string,mixed>>
     */
    public function titles(array $publications, array $locales): array
    {
        return [] === $publications
            ? []
            : $this->connection->fetchAllAssociative(
                ('SELECT publication_id,locale,title FROM ' . Tables::PUBLICATION_TEXT
                    . ' WHERE publication_id IN (?) AND locale IN (?) ORDER BY publication_id,locale ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$publications, $locales],
                [ArrayParameterType::STRING, ArrayParameterType::STRING],
            );
    }
}
