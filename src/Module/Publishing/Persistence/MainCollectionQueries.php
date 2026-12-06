<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Scalar relationship identities only. Application policy precedes optional title reads.
 * @internal
 */
final readonly class MainCollectionQueries
{
    public function __construct(private Connection $connection) {}

    /** @return list<string> Binary public UUIDs, including unreadable metadata not for delivery */
    public function parents(string $child, ?Identity $after, int $limit): array
    {
        $parameters = [$child];
        $types = [ParameterType::STRING];
        $keyset = '';
        if (null !== $after) {
            $keyset = ' AND p.public_uuid>?';
            $parameters[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }

        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT p.public_uuid FROM ' . Tables::COLLECTION_ITEM . ' item
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.collection_id JOIN ' . Tables::COLLECTION . ' c ON c.id=p.id
            WHERE item.child_id=?') . $keyset . ' ORDER BY p.public_uuid LIMIT ' . $limit . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );
    }

    public function identity(string $internal): ?Identity
    {
        $uuid = $this->connection->fetchOne(
            ('SELECT public_uuid FROM ' . Tables::PUBLICATION . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$internal],
        );

        return false === $uuid ? null : Identity::fromBytes((string) $uuid);
    }

    /** @param list<string> $children Already admitted and locked page identities
     * @return array<string,string> Child internal key to main collection binary UUID; not admitted for delivery
     */
    public function assigned(array $children): array
    {
        if ([] === $children) {
            return [];
        }

        return $this->connection->fetchAllKeyValue(
            ('SELECT child.id,parent.public_uuid FROM ' . Tables::PUBLICATION . ' child
            JOIN ' . Tables::PUBLICATION . ' parent ON parent.id=child.main_collection_id JOIN ' . Tables::COLLECTION . ' c ON c.id=parent.id
            WHERE child.id IN (?) ORDER BY child.id ') . ReaderConnection::shareLock($this->connection) . '',
            [$children],
            [ArrayParameterType::STRING],
        );
    }

    /** @param list<string> $children Root plus independently admitted canonical/context references
     * @return list<string> Distinct binary collection UUIDs; policy must precede display/page sizing
     */
    public function containing(array $children, ?Identity $after, int $limit): array
    {
        $parameters = [$children];
        $types = [ArrayParameterType::STRING];
        $keyset = '';
        if (null !== $after) {
            $keyset = ' AND p.public_uuid>?';
            $parameters[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }

        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT p.public_uuid FROM ' . Tables::COLLECTION_ITEM . ' item
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.collection_id JOIN ' . Tables::COLLECTION . ' c ON c.id=p.id
            WHERE item.child_id IN (?)') . $keyset . ' ORDER BY p.public_uuid LIMIT ' . $limit . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );
    }
}
