<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Persistence;

use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class RunQueries
{
    public function __construct(private Connection $connection) {}

    /** Last committed checkpoint; no claim that an in-flight advance has finished.
     * @param array<string,mixed> $source
     *
     * @return array<string,mixed>|false
     */
    public function current(Identity $run, array $source): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::IMPORT_RUN . ' WHERE public_uuid=? AND import_source_id=?',
            [$run->bytes(), $source['id']],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>|false
     */
    public function find(Identity $run, array $source): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::IMPORT_RUN . ' WHERE public_uuid=? AND import_source_id=? FOR UPDATE',
            [$run->bytes(), $source['id']],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /**
     * @param array<string,mixed> $source
     */
    public function insertRun(
        Identity $run,
        array $source,
        ImportPlan $plan,
        string $encoded,
        DateTimeImmutable $now,
    ): int|string {
        return $this->connection->insert(
            Tables::IMPORT_RUN,
            [
                'public_uuid' => $run->bytes(),
                'import_source_id' => $source['id'],
                'source_key' => $source['source_key'],
                'manifest_hash' => $plan->manifestHash,
                'state' => 'running',
                'checkpoint' => $encoded,
                'started_at' => $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            ],
            ['public_uuid' => ParameterType::BINARY, 'manifest_hash' => ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function advanceRun(string $encoded, array $row): int|string
    {
        return $this->connection->update(Tables::IMPORT_RUN, ['checkpoint' => $encoded], ['id' => $row['id']]);
    }

    /**
     * @param array<string,mixed> $source
     */
    public function completeSource(ImportPlan $plan, string $timestamp, array $source): int|string
    {
        return $this->connection->update(
            Tables::IMPORT_SOURCE,
            ['last_complete_hash' => $plan->manifestHash, 'last_completed_at' => $timestamp],
            ['id' => $source['id']],
            ['last_complete_hash' => ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function completeRun(string $encoded, string $timestamp, array $row): int|string
    {
        return $this->connection->update(
            Tables::IMPORT_RUN,
            ['state' => 'complete', 'checkpoint' => $encoded, 'finished_at' => $timestamp],
            ['id' => $row['id']],
        );
    }
}
