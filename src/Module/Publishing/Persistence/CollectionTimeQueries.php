<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Generic collection policy/context metadata; callers own independent access and transactions. @internal */
final readonly class CollectionTimeQueries
{
    public function __construct(private Connection $connection) {}

    /** @return array<string,mixed>|false */
    public function context(string $collection): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT c.resolve_relative_from_context,c.derive_period_from_members,p.public_uuid context_uuid
            FROM ' . Tables::COLLECTION . ' c LEFT JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=c.context_content_id WHERE c.id=? ') . ReaderConnection::shareLock($this->connection)
            . '',
            [$collection],
        );
    }

    /** The canonical context wins; an optional main collection is the ordinary-event alternative. */
    public function parent(string $content): ?Identity
    {
        $uuid = $this->connection->fetchOne(
            ('SELECT parent.public_uuid FROM ' . Tables::PUBLICATION . ' child JOIN ' . Tables::CONTENT . ' c ON c.id=child.id
            JOIN ' . Tables::PUBLICATION
                . ' parent ON parent.id=COALESCE(c.canonical_schedule_id,child.main_collection_id) WHERE child.id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$content],
        );

        return false === $uuid ? null : Identity::fromBytes((string) $uuid);
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    public function affected(array $ids, bool $includeSelf = true): array
    {
        if ([] === $ids) {
            return [];
        }
        $self = $includeSelf ? ('SELECT id FROM ' . Tables::PUBLICATION
            . ' WHERE kind=\'collection\' AND id IN (?) UNION ') : '';
        $parameters = $includeSelf ? [$ids, $ids] : [$ids];

        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT c.id FROM (' . $self . ('SELECT collection_id id FROM ' . Tables::COLLECTION_ITEM . ' WHERE child_id IN (?)) affected
            JOIN ' . Tables::COLLECTION
                    . ' c ON c.id=affected.id WHERE c.derive_period_from_members=1 ORDER BY c.id LIMIT 10001 ')
                . ReaderConnection::shareLock($this->connection) . '',
                $parameters,
                array_fill(0, \count($parameters), ArrayParameterType::STRING),
            ),
        );
    }

    /** Normal writes never certify old normalized UTC bounds under a newer runtime. */
    public function timeVersionReady(string $version): bool
    {
        $row = $this->connection->fetchAssociative(
            ('SELECT time_data_version,time_upgrade_target,maintenance FROM ' . Tables::CORE_INSTALLATION
                . ' WHERE id=1 ') . ReaderConnection::shareLock($this->connection) . '',
        );

        return false !== $row
            && ($version === $row['time_data_version']
                || ((bool) $row['maintenance']
                    && $version === $row['time_upgrade_target']));
    }

    /** @return array<string,mixed>|false */
    public function lockPeriod(string $collection): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT derive_period_from_members FROM ' . Tables::COLLECTION . ' WHERE id=? FOR UPDATE',
            [$collection],
        );
    }

    /** Current scalar member metadata only; parent policy deliberately owns this time aggregate.
     * @return list<array<string,mixed>>
     */
    public function periodMembers(string $collection, string $after): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT i.id placement_id,i.offset_days,i.offset_seconds,p.id,p.public_uuid,p.kind
            FROM ' . Tables::COLLECTION_ITEM . ' i JOIN ' . Tables::PUBLICATION . ' p ON p.id=i.child_id
            WHERE i.collection_id=? AND i.id>? ORDER BY i.id LIMIT 500 ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$collection, $after],
        );
    }

    /** @param array{complete:bool,dateFrom:?string,dateUntil:?string,startUtc:?string,endUtc:?string} $period */
    public function storePeriod(string $collection, array $period, string $version): void
    {
        $this->connection->update(Tables::COLLECTION, [
            'derived_period_complete' => (int) $period['complete'],
            'derived_date_from' => $period['dateFrom'],
            'derived_date_until' => $period['dateUntil'],
            'derived_start_utc' => $period['startUtc'],
            'derived_end_utc' => $period['endUtc'],
            'derived_time_version' => $version,
        ], ['id' => $collection]);
    }

    /** Single stored aggregate read; no member scan on an ordinary display.
     * @return array<string,mixed>|false
     */
    public function period(string $collection, ?string $accessVersion = null): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,derive_period_from_members,derived_period_complete,derived_date_from,derived_date_until,derived_start_utc,derived_end_utc,derived_time_version FROM '
                . Tables::COLLECTION . ' co WHERE id=? AND (? IS NULL OR EXISTS(SELECT 1 FROM ' . Tables::PUBLICATION
                . ' p WHERE p.id=co.id AND p.access_version=?)) ') . ReaderConnection::shareLock($this->connection)
            . '',
            [$collection, $accessVersion, $accessVersion],
        );
    }

    /** Minimal authored context-time fields after independent content admission.
     * @return list<array<string,mixed>> at most two rows distinguish a single rule from ambiguity
     */
    public function contextRules(string $content): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT provider_key,shape,timezone FROM ' . Tables::TIME_RULE
                . ' WHERE content_id=? ORDER BY id LIMIT 2 ') . ReaderConnection::shareLock($this->connection) . '',
            [$content],
        );
    }

    public function singleRule(string $content): bool
    {
        return 1 === \count(
            $this->connection->fetchFirstColumn(
                ('SELECT id FROM ' . Tables::TIME_RULE . ' WHERE content_id=? ORDER BY id LIMIT 2 ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$content],
            ),
        );
    }
}
