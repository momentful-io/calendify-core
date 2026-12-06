<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class PersonalSourceQueries
{
    public function __construct(private Connection $connection) {}

    /** @param list<string> $ids */
    public function unavailableRoot(array $ids): mixed
    {
        if ([] === $ids) {
            return false;
        }

        return $this->connection->fetchOne(
            ('SELECT root_id FROM ' . Tables::CALENDAR_READ_MAINTENANCE
                . ' WHERE root_id IN (?) AND maintenance=1 ORDER BY root_id LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection),
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param array{string, string}|null $after
     *
     * @return list<array<string, mixed>>
     */
    public function selectionBatch(AccountAuthority $owner, string $kind, ?array $after, ?string $run = null): array
    {
        $cursor = null === $after ? '' : ' AND (s.publication_id>? OR (s.publication_id=? AND s.target_key>?))';
        $parameters = [$owner->id, $kind];
        $types = [ParameterType::STRING, ParameterType::STRING];
        if (null !== $after) {
            $parameters = [...$parameters, $after[0], $after[0], $after[1]];
            $types = [...$types, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY];
        }
        $runScope = null === $run ? '' : ' AND (s.run_id IS NULL OR s.run_id=?)';
        if (null !== $run) {
            $parameters[] = $run;
            $types[] = ParameterType::STRING;
        }
        $lock = ReaderConnection::nestedShareLock($this->connection);

        return $this->connection->fetchAllAssociative(
            ('SELECT own.*,p.public_uuid publication_uuid,p.kind publication_kind,r.public_uuid series_uuid,run.public_uuid run_uuid
            FROM (SELECT s.kind,s.publication_id,s.target_key,s.series_id,s.original_key,s.run_id,s.placement_path
                FROM ' . Tables::PERSONAL_SELECTION . ' s WHERE s.account_id=? AND s.kind=?') . $cursor . $runScope . '
                ORDER BY s.publication_id,s.target_key LIMIT 500 ' . $lock . (') own
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=own.publication_id
            LEFT JOIN ' . Tables::TIME_RULE . ' r ON r.id=own.series_id AND r.content_id=own.publication_id
            LEFT JOIN ' . Tables::COLLECTION_RUN . ' run ON run.id=own.run_id
            ORDER BY own.publication_id,own.target_key'),
            $parameters,
            $types,
        );
    }

    /** @return list<array<string,mixed>> */
    public function subscriptionBatch(string $account, ?string $after, ?Identity $run = null): array
    {
        $cursor = null === $after ? '' : ' AND s.id>?';
        $parameters = null === $after ? [$account] : [$account, $after];
        $types = array_fill(0, \count($parameters), ParameterType::STRING);
        $runScope = null === $run
            ? ''
            : (' AND s.run_id=(SELECT id FROM ' . Tables::COLLECTION_RUN . ' WHERE public_uuid=?)');
        if (null !== $run) {
            $parameters[] = $run->bytes();
            $types[] = ParameterType::BINARY;
        }
        $lock = ReaderConnection::nestedShareLock($this->connection);

        return $this->connection->fetchAllAssociative(
            ('SELECT own.id subscription_key,own.run_id,own.state,p.id collection_key,p.public_uuid collection_uuid,
                r.public_uuid run_uuid,r.anchor_date,r.timezone
            FROM (SELECT s.id,s.collection_id,s.run_id,s.state FROM ' . Tables::COLLECTION_SUBSCRIPTION
                . ' s WHERE s.account_id=? AND s.state=\'active\'') . $cursor . $runScope . '
                ORDER BY s.id LIMIT 500 ' . $lock . (') own
            LEFT JOIN ' . Tables::COLLECTION_RUN . ' r ON r.id=own.run_id
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=COALESCE(own.collection_id,r.collection_id)
            ORDER BY own.id ') . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );
    }

    public function personalOwnerKind(AccountAuthority $account): mixed
    {
        return $this->connection->fetchOne('SELECT kind FROM ' . Tables::ACCOUNT . ' WHERE id=?', [$account->id]);
    }

    public function creatorAccountKind(AccountAuthority $account): mixed
    {
        return $this->connection->fetchOne('SELECT kind FROM ' . Tables::ACCOUNT . ' WHERE id=?', [$account->id]);
    }

    /** @param array<string,mixed> $publication
     * @return array<string,mixed>|false
     */
    public function selection(string $account, string $kind, array $publication, SelectionTarget $target): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT s.series_id,s.original_key,s.run_id,s.placement_path,r.public_uuid series_uuid,run.public_uuid run_uuid
            FROM ' . Tables::PERSONAL_SELECTION . ' s LEFT JOIN ' . Tables::TIME_RULE . ' r ON r.id=s.series_id AND r.content_id=s.publication_id
            LEFT JOIN ' . Tables::COLLECTION_RUN . ' run ON run.id=s.run_id
            WHERE s.account_id=? AND s.kind=? AND s.publication_id=? AND s.target_key=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$account, $kind, $publication['id'], $target->digest()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @param array<string,mixed> $publication */
    public function removeSelection(string $account, string $kind, array $publication, SelectionTarget $target): int
    |string
    {
        return $this->connection->delete(
            Tables::PERSONAL_SELECTION,
            [
                'account_id' => $account,
                'kind' => $kind,
                'publication_id' => $publication['id'],
                'target_key' => $target->digest(),
            ],
            ['target_key' => ParameterType::BINARY],
        );
    }

    /** @param array<string,mixed> $publication */
    public function insertSelection(
        string $account,
        string $kind,
        array $publication,
        SelectionTarget $target,
        ?string $series,
        ?string $run,
        DateTimeImmutable $now,
    ): int|string {
        return $this->connection->insert(Tables::PERSONAL_SELECTION, [
            'account_id' => $account,
            'kind' => $kind,
            'publication_id' => $publication['id'],
            'target_key' => $target->digest(),
            'series_id' => $series,
            'original_key' => $target->originalKey,
            'run_id' => $run,
            'placement_path' => null === $target->path ? null : (string) $target->path,
            'created_at' => $now
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ], ['target_key' => ParameterType::BINARY]);
    }

    /** At most 100 page targets plus their distinct whole-publication tuples share one query.
     * @param list<array{string,SelectionTarget}> $targets
     * @param non-empty-list<string> $kinds
     *
     * @return list<array<string,mixed>>
     */
    public function pageSelections(string $account, array $targets, array $kinds): array
    {
        if ([] === $targets) {
            return [];
        }
        if (\count($targets) > 200 || \count($kinds) > 3) {
            throw new LogicException('selection.invalid_batch');
        }
        $pairs = implode(',', array_fill(0, \count($targets), '(?,?)'));
        $parameters = [$account, $kinds];
        $types = [ParameterType::STRING, ArrayParameterType::STRING];
        foreach ($targets as [$publication, $target]) {
            $parameters = [...$parameters, $publication, $target->digest()];
            $types = [...$types, ParameterType::STRING, ParameterType::BINARY];
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT s.publication_id,s.target_key,s.kind,s.series_id,s.original_key,s.run_id,s.placement_path,r.public_uuid series_uuid,run.public_uuid run_uuid,own.id owned_run
            FROM ' . Tables::PERSONAL_SELECTION . ' s LEFT JOIN ' . Tables::TIME_RULE
                . ' r ON r.id=s.series_id AND r.content_id=s.publication_id LEFT JOIN ' . Tables::COLLECTION_RUN
                . ' run ON run.id=s.run_id LEFT JOIN ' . Tables::COLLECTION_SUBSCRIPTION . ' own ON own.run_id=s.run_id AND own.account_id=s.account_id
            WHERE s.account_id=? AND s.kind IN (?) AND (s.publication_id,s.target_key) IN (') . $pairs . ') '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );

        return $rows;
    }
}
