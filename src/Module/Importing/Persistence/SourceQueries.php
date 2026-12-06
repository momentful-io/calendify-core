<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class SourceQueries
{
    public function __construct(private Connection $connection) {}

    /** Recorded source status, including current publisher eligibility, without write locks.
     * @return array<string,mixed>|false
     */
    public function currentSource(Identity $source): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT s.*,p.public_uuid publisher_uuid FROM ' . Tables::IMPORT_SOURCE . ' s JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=s.publisher_id WHERE s.public_uuid=? AND ') . PublisherQueries::eligible('p'),
            [$source->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function registeredSource(mixed $owner, string $key): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT public_uuid,format_key,version FROM ' . Tables::IMPORT_SOURCE
            . ' WHERE publisher_id=? AND source_key=? FOR UPDATE',
            [$owner, $key],
        );
    }

    public function insertSource(Identity $id, mixed $owner, string $key, string $format, string $timestamp): int|string
    {
        return $this->connection->insert(
            Tables::IMPORT_SOURCE,
            [
                'public_uuid' => $id->bytes(),
                'publisher_id' => $owner,
                'source_key' => $key,
                'format_key' => $format,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    public function sourcePublisher(Identity $source): mixed
    {
        return $this->connection->fetchOne(
            'SELECT publisher_id FROM ' . Tables::IMPORT_SOURCE . ' WHERE public_uuid=?',
            [$source->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function lockSourcePublisher(mixed $publisher): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::ACCOUNT . ' WHERE id=? AND ') . PublisherQueries::eligible() . ' FOR UPDATE',
            [$publisher],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockSource(Identity $source): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT s.*,p.public_uuid publisher_uuid FROM ' . Tables::IMPORT_SOURCE . ' s JOIN ' . Tables::ACCOUNT
            . ' p ON p.id=s.publisher_id WHERE s.public_uuid=? FOR UPDATE',
            [$source->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $source
     */
    public function advanceSource(DateTimeImmutable $now, array $source): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::IMPORT_SOURCE . ' SET version=version+1,updated_at=? WHERE id=?',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $source['id'],
            ],
        );
    }

    /**
     * @param array<string,mixed> $source
     */
    public function sourceVersion(array $source): mixed
    {
        return $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::IMPORT_SOURCE . ' WHERE id=?',
            [$source['id']],
        );
    }
}
