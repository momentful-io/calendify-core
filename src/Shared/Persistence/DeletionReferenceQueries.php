<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Persistence;

use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** Admission for the actual Core-owned deletion graph, including cascading subordinate rows.
 * Known Core reference signatures are declared below; undeclared references need an explicit lifecycle.
 * No unknown row/payload is read. This is not a general schema validator or extension registry.
 *
 * @internal
 */
final readonly class DeletionReferenceQueries
{
    private const array PUBLICATION = [
        Tables::PUBLICATION,
        Tables::CONTENT,
        Tables::COLLECTION,
        Tables::TIME_RULE,
        Tables::OCCURRENCE_OVERRIDE,
        Tables::CACHE_OCCURRENCE,
        Tables::CACHE_COLLECTION_ORDER,
        Tables::PERSONAL_SELECTION,
        Tables::COLLECTION_SUBSCRIPTION,
        Tables::COLLECTION_ITEM,
        Tables::MEDIA_USE,
        Tables::CONTENT_PERSON,
        Tables::COLLECTION_LOCATION,
        Tables::PUBLICATION_FACET,
        Tables::PUBLICATION_TEXT,
        Tables::PUBLICATION_SEARCH_DOCUMENT,
        Tables::PUBLICATION_SEARCH_TITLE,
        Tables::PUBLICATION_LINK,
        Tables::CACHE_COLLECTION_READ_METADATA,
        Tables::CALENDAR_READ_MAINTENANCE,
        Tables::FEED_CREDENTIAL,
        Tables::API_CLIENT_CREDENTIAL,
        Tables::API_CLIENT_SCOPE,
        Tables::ROLE_ASSIGNMENT,
        Tables::OWNERSHIP_SCOPE,
        Tables::OWNERSHIP_MEMBER,
        Tables::OWNERSHIP_OFFER,
        Tables::OWNERSHIP_GRANT,
    ];
    private const array MEDIA = [
        Tables::MEDIA_ASSET,
        Tables::MEDIA_DELETION_WORK,
        Tables::MEDIA_TEXT,
        Tables::OWNERSHIP_SCOPE,
        Tables::OWNERSHIP_MEMBER,
        Tables::OWNERSHIP_OFFER,
        Tables::OWNERSHIP_GRANT,
    ];
    private const array RUN = [
        Tables::COLLECTION_RUN,
        Tables::FEED_CREDENTIAL,
        Tables::CACHE_OCCURRENCE,
        Tables::CACHE_COLLECTION_ORDER,
        Tables::CACHE_EVALUATION_COVERAGE,
        Tables::COLLECTION_SUBSCRIPTION,
        Tables::PERSONAL_SELECTION,
        Tables::OWNERSHIP_SCOPE,
        Tables::OWNERSHIP_MEMBER,
        Tables::OWNERSHIP_OFFER,
        Tables::OWNERSHIP_GRANT,
    ];
    private const array REFERENCES = [
        Tables::CACHE_COLLECTION_ORDER . '.root_id>' . Tables::COLLECTION . '.id:CASCADE',
        Tables::CACHE_COLLECTION_ORDER . '.content_id>' . Tables::CONTENT . '.id:CASCADE',
        Tables::CACHE_COLLECTION_ORDER . '.rule_id>' . Tables::TIME_RULE . '.id:CASCADE',
        Tables::CACHE_COLLECTION_ORDER . '.cached_occurrence_key>' . Tables::CACHE_OCCURRENCE
        . '.occurrence_key:CASCADE',
        Tables::CACHE_COLLECTION_ORDER . '.run_id>' . Tables::COLLECTION_RUN . '.id:CASCADE',
        'account_erasure_cleanup.job_id>account_erasure.id:CASCADE',
        'account_erasure_selection.job_id>account_erasure.id:CASCADE',
        'account_erasure_resource.job_id>account_erasure_selection.job_id:CASCADE',
        Tables::ACCOUNT . '.avatar_asset_id>' . Tables::MEDIA_ASSET . '.id:SET NULL',
        Tables::FEED_CREDENTIAL . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::FEED_CREDENTIAL . '.run_id>' . Tables::COLLECTION_RUN . '.id:CASCADE',
        Tables::FEED_CREDENTIAL . '.context_collection_id>' . Tables::COLLECTION . '.id:CASCADE',
        Tables::API_CLIENT_CREDENTIAL . '.publication_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::API_CLIENT_SCOPE . '.credential_id>' . Tables::API_CLIENT_CREDENTIAL . '.id:CASCADE',
        Tables::CALENDAR_READ_MAINTENANCE . '.root_id>' . Tables::COLLECTION . '.id:CASCADE',
        Tables::COLLECTION . '.id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::COLLECTION . '.kind>' . Tables::PUBLICATION . '.kind:CASCADE',
        Tables::COLLECTION . '.context_content_id>' . Tables::CONTENT . '.id:RESTRICT',
        Tables::COLLECTION_ITEM . '.collection_id>' . Tables::COLLECTION . '.id:RESTRICT',
        Tables::COLLECTION_ITEM . '.child_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::CACHE_COLLECTION_READ_METADATA . '.root_id>' . Tables::COLLECTION . '.id:CASCADE',
        Tables::COLLECTION_SUBSCRIPTION . '.collection_id>' . Tables::COLLECTION . '.id:RESTRICT',
        Tables::COLLECTION_SUBSCRIPTION . '.run_id>' . Tables::COLLECTION_RUN . '.id:RESTRICT',
        Tables::CONTENT . '.id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::CONTENT . '.kind>' . Tables::PUBLICATION . '.kind:CASCADE',
        Tables::CONTENT . '.canonical_schedule_id>' . Tables::COLLECTION . '.id:RESTRICT',
        Tables::CONTENT_PERSON . '.content_id>' . Tables::CONTENT . '.id:CASCADE',
        Tables::COLLECTION_LOCATION . '.collection_id>' . Tables::COLLECTION . '.id:CASCADE',
        Tables::EXTERNAL_IDENTITY . '.publication_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::MEDIA_PRIVACY_WORK . '.asset_id>' . Tables::MEDIA_ASSET . '.id:RESTRICT',
        Tables::MEDIA_DELETION_WORK . '.asset_id>' . Tables::MEDIA_ASSET . '.id:RESTRICT',
        Tables::CACHE_OCCURRENCE . '.run_id>' . Tables::COLLECTION_RUN . '.id:CASCADE',
        Tables::MEDIA_TEXT . '.asset_id>' . Tables::MEDIA_ASSET . '.id:CASCADE',
        Tables::MEDIA_USE . '.asset_id>' . Tables::MEDIA_ASSET . '.id:RESTRICT',
        Tables::MEDIA_USE . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::CACHE_OCCURRENCE . '.content_id>' . Tables::CONTENT . '.id:CASCADE',
        Tables::OCCURRENCE_OVERRIDE . '.rule_id>' . Tables::TIME_RULE . '.id:RESTRICT',
        Tables::OWNERSHIP_GRANT . '.grant_id>' . Tables::ROLE_ASSIGNMENT . '.id:CASCADE',
        Tables::OWNERSHIP_GRANT . '.scope_id>' . Tables::OWNERSHIP_MEMBER . '.scope_id:CASCADE',
        Tables::OWNERSHIP_GRANT . '.account_id>' . Tables::OWNERSHIP_MEMBER . '.account_id:CASCADE',
        Tables::OWNERSHIP_MEMBER . '.scope_id>' . Tables::OWNERSHIP_SCOPE . '.id:CASCADE',
        Tables::OWNERSHIP_OFFER . '.scope_id>' . Tables::OWNERSHIP_SCOPE . '.id:CASCADE',
        Tables::OWNERSHIP_SCOPE . '.media_asset_id>' . Tables::MEDIA_ASSET . '.id:CASCADE',
        Tables::OWNERSHIP_SCOPE . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::OWNERSHIP_SCOPE . '.collection_run_id>' . Tables::COLLECTION_RUN . '.id:CASCADE',
        Tables::PERSONAL_SELECTION . '.publication_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::PERSONAL_SELECTION . '.run_id>' . Tables::COLLECTION_RUN . '.id:RESTRICT',
        Tables::PERSONAL_SELECTION . '.series_id>' . Tables::TIME_RULE . '.id:RESTRICT',
        Tables::PERSONAL_SELECTION . '.publication_id>' . Tables::TIME_RULE . '.content_id:RESTRICT',
        Tables::COLLECTION_RUN . '.collection_id>' . Tables::COLLECTION . '.id:RESTRICT',
        Tables::PUBLICATION . '.main_collection_id>' . Tables::COLLECTION . '.id:RESTRICT',
        Tables::PUBLICATION_FACET . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::PUBLICATION_TEXT . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::PUBLICATION_SEARCH_DOCUMENT . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::PUBLICATION_SEARCH_TITLE . '.publication_id>' . Tables::PUBLICATION . '.id:CASCADE',
        Tables::PUBLICATION_LINK . '.from_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::PUBLICATION_LINK . '.to_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::ROLE_ASSIGNMENT . '.publication_id>' . Tables::PUBLICATION . '.id:RESTRICT',
        Tables::TIME_RULE . '.content_id>' . Tables::CONTENT . '.id:RESTRICT',
    ];

    public function __construct(private Connection $connection, private OperationScope $operationScope) {}

    public function publications(): bool
    {
        return $this->supported(self::PUBLICATION);
    }

    /** @param list<string> $tables */
    private function supported(array $tables): bool
    {
        $metadata = $this->operationScope->current();
        $key = 'deletion:' . implode(',', $tables);
        if (null !== $metadata && array_key_exists($key, $metadata->referenceSchemas)) {
            return $metadata->referenceSchemas[$key];
        }
        $supported = $this->supportedSchema($tables);
        if (null !== $metadata) {
            $metadata->referenceSchemas[$key] = $supported;
        }

        return $supported;
    }

    /** @param list<string> $tables */
    private function supportedSchema(array $tables): bool
    {
        $slots = implode(',', array_fill(0, \count($tables), '?'));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT k.TABLE_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,
            (k.TABLE_SCHEMA=DATABASE()) local_table,r.DELETE_RULE,r.UPDATE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
            ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME IN (' . $slots . ')
            ORDER BY k.TABLE_SCHEMA,k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION LIMIT 129',
            $tables,
        );
        if (\count($rows) > 128) {
            return false;
        }
        foreach ($rows as $row) {
            $key = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'] . '>' . $row['REFERENCED_TABLE_NAME'] . '.'
                . $row['REFERENCED_COLUMN_NAME'] . ':' . $row['DELETE_RULE'];
            if (1 !== (int) $row['local_table'] || !\in_array($row['UPDATE_RULE'], ['NO ACTION', 'RESTRICT'], true)
                || !\in_array($key, self::REFERENCES, true)) {
                return false;
            }
        }

        return true;
    }

    public function media(): bool
    {
        return $this->supported(self::MEDIA);
    }

    public function runs(): bool
    {
        return $this->supported(self::RUN);
    }
}
