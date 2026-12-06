<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;
use SensitiveParameter;

/** Authored publication SQL: subtype creation, maintenance-row initialization and native-index fencing. The caller owns authorization and transaction lifetime.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationQueries
{
    public function __construct(private Connection $connection) {}

    /** Public scalar candidates only; Core still admits current metadata before emitting anything.
     * @param non-empty-list<string> $types
     * @param array{string,string}|null $window
     *
     * @return list<string> Binary public UUIDs
     */
    public function crawlerCandidates(array $types, ?array $window, ?Identity $after): array
    {
        $parameters = [$types, $after?->bytes() ?? str_repeat("\0", 16)];
        $parameterTypes = [ArrayParameterType::STRING, ParameterType::BINARY];
        $datePredicate = '';
        if (null !== $window) {
            $datePredicate = ' AND created_at>=? AND created_at<?';
            array_push($parameters, ...$window);
            array_push($parameterTypes, ParameterType::STRING, ParameterType::STRING);
        }

        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                ('SELECT public_uuid FROM ' . Tables::PUBLICATION . '
            WHERE type_key IN (?) AND public_uuid>? AND state=\'published\' AND visibility=\'public\' AND moderation_state=\'clear\'')
                . $datePredicate . ' ORDER BY public_uuid LIMIT 500',
                $parameters,
                $parameterTypes,
            ),
        );
    }

    public function bySlug(Identity $publisher, string $slug): ?Identity
    {
        $uuid = $this->connection->fetchOne(
            ('SELECT p.public_uuid FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::ACCOUNT
                . ' r ON r.id=p.publisher_id WHERE r.public_uuid=? AND p.slug=? ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$publisher->bytes(), $slug],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        return false === $uuid ? null : Identity::fromBytes((string) $uuid);
    }

    /** Caller holds the current publication write lock; the publisher/slug unique key arbitrates conflicts. */
    public function slug(string $id, string $slug): void
    {
        $this->connection->update(Tables::PUBLICATION, ['slug' => $slug], ['id' => $id]);
    }

    /** @return array<string, mixed>|false */
    public function metadata(
        Identity $id,
        bool $write = false,
        bool $snapshot = false,
        bool $mainConsistency = false,
        bool $registered = false,
    ): array|false {
        $main = $this->mainObservation($mainConsistency, $registered);

        $lock = $snapshot ? '' : ($write ? 'FOR UPDATE' : '' . ReaderConnection::shareLock($this->connection) . '');
        $row = $this->connection->fetchAssociative(
            'SELECT p.*' . $main . (' FROM ' . Tables::PUBLICATION . ' p WHERE p.public_uuid=? ') . $lock,
            [$id->bytes()],
            [ParameterType::BINARY],
        );
        if (false === $row) {
            return false;
        }
        // Lock only the actual subtype. Locking LEFT JOINs to the absent other subtype
        // can retain broad InnoDB gap locks and block unrelated collection/content reads.
        $detail = 'content' === $row['kind']
            ? $this->connection->fetchAssociative(
                ('SELECT canonical_schedule_id,event_status,spoken_locale,website,location_id FROM ' . Tables::CONTENT
                    . ' WHERE id=? ') . $lock,
                [$row['id']],
            )
            : $this->connection->fetchAssociative(
                ('SELECT context_content_id,discovery_eligible FROM ' . Tables::COLLECTION . ' WHERE id=? ') . $lock,
                [$row['id']],
            );
        if (false === $detail) {
            throw new OperationFailed('publication.invalid_structure');
        }

        return $row + $detail + [
            'canonical_schedule_id' => null,
            'event_status' => null,
            'spoken_locale' => null,
            'context_content_id' => null,
        ];
    }

    private function mainObservation(bool $mainConsistency, bool $registered): string
    {
        // This optional editorial consistency observation is not inherited authority.
        // A scalar, nonlocking MVCC parent read must not make a child detail wait
        // for an unrelated parent edit. Current child/account/grant locks remain.
        return $mainConsistency ? ', ' . self::mainAudience($registered) . ' main_audience_ok' : '';
    }

    /** Return the shared item-local main-audience SQL observation for the publication alias p. */
    public static function mainAudience(bool $registered): string
    {
        return "CASE WHEN p.main_collection_id IS NULL OR p.visibility_inheritance='locked' THEN 1\n            ELSE COALESCE((SELECT (main_parent.publisher_id<>p.publisher_id\n                OR (main_parent.propagate_visibility=0 AND p.visibility_inheritance<>'follow_main')\n                OR CAST(main_parent.visibility AS BINARY)='public'\n                OR (CAST(main_parent.visibility AS BINARY)='registered' AND "
            . ($registered ? '1' : '0') . ('=1))
                FROM ' . Tables::PUBLICATION
                . ' main_parent WHERE main_parent.id=p.main_collection_id LIMIT 1),0) END');
    }

    /** Current write metadata, locking the whole publication union in UUID order before subtypes.
     * @param list<string> $uuids Canonical public UUID strings
     *
     * @return array<string,array<string,mixed>>
     */
    public function lockMetadata(array $uuids): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        sort($uuids, \SORT_STRING);
        $rows = $details = [];
        foreach (array_chunk(array_values(array_unique($uuids)), 500) as $chunk) {
            $binary = array_map(static fn(string $uuid): string => Identity::fromString($uuid)->bytes(), $chunk);
            foreach (
                $this->connection->fetchAllAssociative(
                    'SELECT p.* FROM ' . Tables::PUBLICATION
                    . ' p WHERE p.public_uuid IN (?) ORDER BY p.public_uuid FOR UPDATE',
                    [$binary],
                    [ArrayParameterType::BINARY],
                ) as $row
            ) {
                $rows[(string) Identity::fromBytes($row['public_uuid'])] = $row;
            }
        }
        foreach (
            [
                'content' => 'canonical_schedule_id,event_status,spoken_locale,website,location_id',
                'collection' => 'context_content_id,discovery_eligible',
            ] as $kind => $columns
        ) {
            $ids = array_map(
                strval(...),
                array_column(array_filter($rows, static fn(array $row): bool => $kind === $row['kind']), 'id'),
            );
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (
                    $this->connection->fetchAllAssociative(
                        'SELECT id,' . $columns . ' FROM ' . Tables::authoredDetail($kind)
                        . ' WHERE id IN (?) ORDER BY id FOR UPDATE',
                        [$chunk],
                        [ArrayParameterType::STRING],
                    ) as $detail
                ) {
                    $details[$kind . ':' . $detail['id']] = $detail;
                }
            }
        }
        foreach ($rows as &$row) {
            $detail = $details[$row['kind'] . ':' . $row['id']] ?? throw new OperationFailed(
                'publication.invalid_structure',
            );
            $row += $detail + [
                'canonical_schedule_id' => null,
                'event_status' => null,
                'spoken_locale' => null,
                'context_content_id' => null,
            ];
        }

        return $rows;
    }

    /** Scalar read-policy metadata only, with the same optional main observation as a singular read.
     * @param list<string> $uuids Binary public UUIDs selected from a current Core plan
     * @param array{string,array<string,mixed>,array<string,ParameterType|ArrayParameterType>}|null $read Current Core SQL admission
     *
     * @return list<array<string,mixed>>
     */
    public function readMetadata(array $uuids, bool $mainConsistency, bool $registered, ?array $read = null): array
    {
        if ([] === $uuids) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            'SELECT p.id,p.public_uuid,p.publisher_id,p.kind,p.type_key,p.default_locale,p.moderation_state,p.state,p.visibility,p.version,p.access_version,p.created_at,p.updated_at'
            . $this->mainObservation($mainConsistency, $registered) . (' FROM ' . Tables::PUBLICATION . ' p WHERE p.public_uuid IN (:uuids)
                AND ((p.kind=\'content\' AND EXISTS(SELECT 1 FROM ' . Tables::CONTENT . ' c WHERE c.id=p.id))
                    OR (p.kind=\'collection\' AND EXISTS(SELECT 1 FROM ' . Tables::COLLECTION . ' c WHERE c.id=p.id)))
                ') . (null === $read ? '' : ' AND (' . $read[0] . ')') . ' ORDER BY p.public_uuid '
            . ReaderConnection::shareLock($this->connection) . '',
            ['uuids' => $uuids] + ($read[1] ?? []),
            ['uuids' => ArrayParameterType::BINARY] + ($read[2] ?? []),
        );
    }

    /** A known canonical/context reference, before any related title/body/payload hydration.
     * @return array<string,mixed>|false
     */
    public function contextMetadata(string $id, bool $mainConsistency, bool $registered): array|false
    {
        $row = $this->connection->fetchAssociative(
            'SELECT p.*' . $this->mainObservation($mainConsistency, $registered) . (' FROM ' . Tables::PUBLICATION
                . ' p WHERE p.id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        );
        if (false === $row) {
            return false;
        }
        // Lock only existing subtypes: no absent-subtype gap locks.
        $detail = 'content' === $row['kind']
            ? $this->connection->fetchAssociative(
                ('SELECT canonical_schedule_id FROM ' . Tables::CONTENT . ' WHERE id=? ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
                [$id],
            )
            : $this->connection->fetchAssociative(
                ('SELECT context_content_id FROM ' . Tables::COLLECTION . ' WHERE id=? ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
                [$id],
            );
        if (false === $detail) {
            throw new OperationFailed('publication.invalid_structure');
        }

        return $row + $detail + ['canonical_schedule_id' => null, 'context_content_id' => null];
    }

    /** Current admitted link titles only, including field fallback candidates; never bodies/payloads.
     * @param list<string> $ids
     * @param list<string> $locales
     *
     * @return list<array<string,mixed>>
     */
    public function linkTitles(array $ids, array $locales): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT publication_id,locale,title FROM ' . Tables::PUBLICATION_TEXT . '
            WHERE publication_id IN (?) AND locale IN (?) ORDER BY publication_id,locale ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$ids, $locales],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    /** Existing reverse context relation, metadata only; policy precedes title/period hydration.
     * @param list<string> $contents Already admitted source content keys
     *
     * @return list<array<string,mixed>>
     */
    public function contextCollections(
        array $contents,
        ?Identity $after,
        bool $mainConsistency,
        bool $registered,
    ): array {
        $values = [$contents];
        $types = [ArrayParameterType::STRING];
        $keyset = '';
        if (null !== $after) {
            $keyset = ' AND p.public_uuid>?';
            $values[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }

        return $this->connection->fetchAllAssociative(
            'SELECT p.*,l.context_content_id' . $this->mainObservation($mainConsistency, $registered) . ('
            FROM ' . Tables::COLLECTION . ' l JOIN ' . Tables::PUBLICATION . ' p ON p.id=l.id
            WHERE l.context_content_id IN (?)') . $keyset . ' ORDER BY p.public_uuid LIMIT 100 '
            . ReaderConnection::shareLock($this->connection) . '',
            $values,
            $types,
        );
    }

    public function collectionCount(string $publisher): int
    {
        return (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::PUBLICATION . ' WHERE publisher_id=? AND kind=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$publisher, 'collection'],
        );
    }

    public function audience(string $id, string $visibility, string $state): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET visibility=?, state=?, access_version=access_version+1 WHERE id=?',
            [$visibility, $state, $id],
        );
    }

    public function text(string $id, PublicationText $text): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ' . Tables::PUBLICATION_TEXT . '(publication_id,locale,title,summary,body) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE title=VALUES(title),summary=VALUES(summary),body=VALUES(body)',
            [$id, $text->locale, $text->title, $text->summary, $text->body],
        );
    }

    /** Current authored input for validation only; never a delivery or authorization DTO.
     * @return array<string,mixed>|false
     */
    public function validationTime(string $id): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT provider_key,shape,start_date,end_date,local_start,local_end,timezone,fold_policy,end_fold_policy,duration_mode FROM '
                . Tables::TIME_RULE . ' WHERE content_id=? ORDER BY id LIMIT 1 ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$id],
        );
    }

    public function inheritance(string $id, string $mode, bool $propagate): void
    {
        $this->connection->update(
            Tables::PUBLICATION,
            ['visibility_inheritance' => $mode, 'propagate_visibility' => (int) $propagate],
            ['id' => $id],
        );
    }

    public function contentDetails(string $id, ContentDetails $details): void
    {
        $this->connection->update(Tables::CONTENT, $details->columns(), ['id' => $id]);
    }

    /** @param array<string,mixed> $row Current Core-authorized metadata. */
    public function typeData(array $row, #[SensitiveParameter] string $payload): void
    {
        $table = Tables::authoredDetail($row['kind']);
        $field = 'content' === $row['kind'] ? 'attributes' : 'settings';
        $this->connection->update($table, [$field => $payload], ['id' => $row['id']]);
    }

    public function website(string $id, ?string $website): void
    {
        $this->connection->update(Tables::CONTENT, ['website' => $website], ['id' => $id]);
    }

    /** @return list<array<string, mixed>> */
    public function rulesForEdit(string $id): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id,content_id,public_uuid,provider_key,temporal_digest,parameters,rrule,read_supported FROM '
            . Tables::TIME_RULE . ' WHERE content_id=? ORDER BY id LIMIT 2 FOR UPDATE',
            [$id],
        );
    }

    public function timeDataVersion(): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT time_data_version FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 ')
            . ReaderConnection::shareLock($this->connection) . '',
        );
    }

    public function hasOverrides(string $rule): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::OCCURRENCE_OVERRIDE . ' WHERE rule_id=? LIMIT 1 FOR UPDATE',
            [$rule],
        );
    }

    public function attributes(string $id): string
    {
        return (string) $this->connection->fetchOne(
            ('SELECT attributes FROM ' . Tables::CONTENT . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$id],
        );
    }

    /** @return array<string, mixed>|false */
    public function defaultText(string $id, string $locale): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT title,summary,body FROM ' . Tables::PUBLICATION_TEXT . ' WHERE publication_id=? AND locale=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$id, $locale],
        );
    }

    public function advance(string $id, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET version=version+1, updated_at=? WHERE id=?',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $id,
            ],
        );
    }

    public function version(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT version FROM ' . Tables::PUBLICATION . ' WHERE id=?', [$id],
        );
    }

    public function insertPublication(
        Identity $id,
        string $publisher,
        PublicationDraft $draft,
        TypeDefinition $type,
        string $timestamp,
    ): int|string {
        return $this->connection->insert(
            Tables::PUBLICATION,
            [
                'public_uuid' => $id->bytes(),
                'publisher_id' => $publisher,
                'kind' => $type->kind->value,
                'type_key' => $type->key,
                'visibility' => $draft->visibility,
                'state' => $draft->state,
                'default_locale' => $draft->locale,
                'slug' => $draft->slug,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    public function insertedPublication(): int|string
    {
        return $this->connection->lastInsertId();
    }

    public function insertTypedRecord(
        TypeDefinition $type,
        string $internal,
        PublicationDraft $draft,
        ?string $context = null,
    ): int|string {
        $field = PublicationKind::Entry === $type->kind ? 'attributes' : 'settings';
        $details = PublicationKind::Entry === $type->kind ? (($draft->details?->columns() ?? []) + ['website' => $draft->website])
            : [];

        $parent = PublicationKind::Entry === $type->kind ? 'canonical_schedule_id' : 'context_content_id';

        $policy = PublicationKind::Collection === $type->kind ? [
            'resolve_relative_from_context' => (int) $type->resolveRelativeFromContext,
            'derive_period_from_members' => (int) $type->derivePeriodFromMembers,
        ] : [];

        $inserted = $this->connection->insert(
            Tables::authoredDetail($type->kind->value),
            ['id' => $internal, $field => $draft->payload, $parent => null === $type->contextType ? null : $context]
            + $details + $policy,
        );
        if (PublicationKind::Collection === $type->kind) {
            $this->connection->insert(
                Tables::CALENDAR_READ_MAINTENANCE,
                ['root_id' => $internal, 'epoch' => random_bytes(16)],
                ['epoch' => ParameterType::BINARY],
            );
        }

        return $inserted;
    }

    public function insertInitialText(string $internal, PublicationDraft $draft): int|string
    {
        return $this->connection->insert(
            Tables::PUBLICATION_TEXT,
            [
                'publication_id' => $internal,
                'locale' => $draft->locale,
                'title' => $draft->title,
                'summary' => $draft->summary,
                'body' => $draft->body,
            ],
        );
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $chain
     *
     * @return list<array<string,mixed>>
     */
    public function detailTexts(array $row, array $chain): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT locale,title,summary,body FROM ' . Tables::PUBLICATION_TEXT . ' JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=publication_id WHERE publication_id=? AND p.access_version=? AND LOWER(locale) IN (?,?,?) ORDER BY locale ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$row['id'], $row['access_version'], $chain[0], $chain[1] ?? $chain[0], $chain[2] ?? $chain[0]],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function typedPayload(array $row): mixed
    {
        $table = Tables::authoredDetail($row['kind']);
        $field = 'content' === $row['kind'] ? 'attributes' : 'settings';

        return $this->connection->fetchOne(
            'SELECT ' . $field . ' FROM ' . $table . (' owned JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=owned.id WHERE p.id=? AND p.access_version=? ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$row['id'], $row['access_version']],
        );
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $chain
     *
     * @return array<int|string,mixed>
     */
    public function titleTexts(array $row, array $chain): array
    {
        return $this->connection->fetchAllKeyValue(
            ('SELECT LOWER(locale),title FROM ' . Tables::PUBLICATION_TEXT . ' JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=publication_id WHERE publication_id=? AND p.access_version=? AND LOWER(locale) IN (?,?,?) ORDER BY locale ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$row['id'], $row['access_version'], $chain[0], $chain[1] ?? $chain[0], $chain[2] ?? $chain[0]],
        );
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function detailRules(string $content, string $accessVersion): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT public_uuid,provider_key,version,shape,start_date,end_date,local_start,local_end,timezone,start_utc,end_utc,duration_mode,fold_policy,end_fold_policy,offset_days,duration_seconds,gap_policy,calendar_key,variant_key,rrule,CASE WHEN provider_key=\'calendify.relative\' THEN parameters END parameters FROM '
                . Tables::TIME_RULE . ' tr WHERE content_id=? AND EXISTS(SELECT 1 FROM ' . Tables::PUBLICATION
                . ' p WHERE p.id=tr.content_id AND p.access_version=?) ORDER BY id LIMIT 1001 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$content, $accessVersion],
        );
    }

    public function editorialPublisherName(string $publisher, string $version, string $visibility): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT display_name FROM ' . Tables::ACCOUNT
                . ' WHERE id=? AND version=? AND profile_visibility=? AND state=\'active\' ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$publisher, $version, $visibility],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function setModeration(string $state, DateTimeImmutable $now, array $row): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION
            . ' SET moderation_state=?, version=version+1, access_version=access_version+1, updated_at=? WHERE id=?',
            [
                $state,
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $row['id'],
            ],
        );
    }

    public function discoveryEligibility(string $id, bool $eligible): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::COLLECTION . ' SET discovery_eligible=? WHERE id=?',
            [(int) $eligible, $id],
        );
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>|false
     */
    public function moderationVersions(array $row): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT version,access_version FROM ' . Tables::PUBLICATION . ' WHERE id=?',
            [$row['id']],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockInheritancePublication(string $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::PUBLICATION . ' WHERE id=? FOR UPDATE',
            [$id],
        );
    }

    /**
     * @param array<string,mixed> $parent
     *
     * @return list<array<string,mixed>>
     */
    public function inheritingChildren(array $parent, string $after): array
    {
        $filter = (bool) $parent['propagate_visibility'] ? "visibility_inheritance<>'locked'"
            : "visibility_inheritance='follow_main'";

        return $this->connection->fetchAllAssociative(
            ('SELECT * FROM ' . Tables::PUBLICATION . ' WHERE main_collection_id=? AND ') . $filter
            . ' AND id>? ORDER BY id LIMIT 100 FOR UPDATE',
            [$parent['id'], $after],
        );
    }

    /** The root caller owns its final public version and audit. */
    public function copyAudience(string $visibility, string $child): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET visibility=?,access_version=access_version+1 WHERE id=?',
            [$visibility, $child],
        );
    }

    /** All targets were locked and authorized in this transaction.
     * @param list<string> $ids
     *
     * @return list<array<string,mixed>>
     */
    public function copyAudiences(array $ids, string $visibility, DateTimeImmutable $now): array
    {
        if ([] === $ids) {
            return [];
        }
        $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION
            . ' SET visibility=?,access_version=access_version+1,version=version+1,updated_at=? WHERE id IN (?)',
            [
                $visibility,
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $ids,
            ],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING],
        );

        return $this->connection->fetchAllAssociative(
            'SELECT public_uuid,version,access_version FROM ' . Tables::PUBLICATION . ' WHERE id IN (?) ORDER BY id',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }
}
