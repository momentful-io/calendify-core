<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class PublisherQueries
{
    public function __construct(private Connection $connection) {}

    /** Resolve a publishing target without loading profile or account settings. */
    public function key(Identity $id, bool $write = false): ?string
    {
        $key = $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::ACCOUNT . ' WHERE public_uuid=? AND ') . self::eligible() . ($write
                ? ' FOR UPDATE' : ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );

        return false === $key ? null : (string) $key;
    }

    /** Select confirmed humans or managed publishing identities using a trusted SQL alias.
     * @param ''|'p'|'owner'|'d' $alias
     */
    public static function eligible(string $alias = ''): string
    {
        $prefix = '' === $alias ? '' : $alias . '.';

        return '(' . $prefix . "kind='managed' OR (" . $prefix . "kind='user' AND " . $prefix
            . 'activated_at IS NOT NULL))';
    }

    /** @return array<string, mixed>|false */
    public function find(Identity $id, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,profile_visibility visibility,version FROM ' . Tables::ACCOUNT
                . ' WHERE public_uuid=? AND ') . self::eligible() . ' ' . ($write
                ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function name(string $internal): string
    {
        return (string) $this->connection->fetchOne(
            ('SELECT display_name FROM ' . Tables::ACCOUNT . ' WHERE id=? AND ') . self::eligible() . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            [$internal],
        );
    }

    public function ownerRole(string $ownerRole): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::ROLE . ' WHERE role_key=? ') . ReaderConnection::shareLock($this->connection)
            . '',
            [$ownerRole],
        );
    }

    /** Create a managed publishing account without any login identity. */
    public function insertManagedAccount(
        Identity $id,
        string $name,
        string $visibility,
        string $account,
        DateTimeImmutable $now,
    ): void {
        $this->connection->insert(Tables::ACCOUNT, [
            'public_uuid' => $id->bytes(),
            'kind' => 'managed',
            'display_name' => $name,
            'profile_visibility' => $visibility,
            'created_by' => $account,
            'state' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
            'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    public function insertPublisherOwner(string $account, mixed $role, string $internal): Identity
    {
        $id = Identity::create();
        $this->connection->insert(
            Tables::ROLE_ASSIGNMENT,
            [
                'public_uuid' => $id->bytes(),
                'account_id' => $account,
                'role_id' => $role,
                'publisher_id' => $internal,
                'scope_key' => 'publisher:' . $internal,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );

        return $id;
    }

    /**
     * @param list<string> $batch
     * @param array{string,array<string,mixed>,array<string,ParameterType|ArrayParameterType>}|null $read
     *
     * @return list<array<string,mixed>>
     */
    public function pagePublishers(array $batch, ?array $read = null): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT p.id,p.public_uuid,p.profile_visibility visibility,p.version FROM ' . Tables::ACCOUNT
                . ' p WHERE p.id IN (:ids) AND ') . self::eligible('p') . (null === $read
                ? ''
                : ' AND (' . $read[0] . ')') . ' ORDER BY p.id ' . ReaderConnection::shareLock($this->connection) . '',
            ['ids' => $batch] + ($read[1] ?? []),
            ['ids' => ArrayParameterType::STRING] + ($read[2] ?? []),
        );
    }

    /**
     * @param array<string,array<string,mixed>> $wanted Admitted profile metadata
     *
     * @return list<array<string,mixed>>
     */
    public function publisherNames(array $wanted): array
    {
        $groups = [];
        foreach ($wanted as $row) {
            $groups[(string) $row['visibility']][] = (string) $row['id'];
        }
        $clauses = $parameters = [];
        foreach ($groups as $visibility => $ids) {
            $clauses[] = '(profile_visibility=? AND id IN (' . implode(',', array_fill(0, \count($ids), '?')) . '))';
            array_push($parameters, $visibility, ...$ids);
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT id,display_name name FROM ' . Tables::ACCOUNT . ' WHERE (') . ([] === $clauses
                ? '0=1'
                : implode(
                    ' OR ',
                    $clauses,
                )) . ') AND ' . self::eligible() . ' ORDER BY id ' . ReaderConnection::shareLock($this->connection)
            . '',
            $parameters,
        );
    }
}
