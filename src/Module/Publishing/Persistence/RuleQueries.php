<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** @internal Concrete SQL; application caller owns policy and transaction. */
final readonly class RuleQueries
{
    public const string AUTHORED_COLUMNS = 'id,public_uuid,content_id,provider_key,version,shape,start_date,end_date,local_start,local_end,timezone,offset_days,duration_seconds,duration_mode,fold_policy,end_fold_policy,gap_policy,rrule,calendar_key,variant_key,parameters,temporal_digest,start_utc,end_utc';

    public function __construct(private Connection $connection) {}

    /** Full authored rule count, including rules outside an export window.
     * @param list<string> $contents
     *
     * @return array<string,int> Internal owner keys, not delivery identifiers
     */
    public function counts(array $contents): array
    {
        if (\count($contents) > 500) {
            throw new LogicException('reader.rule_count_batch_too_large');
        }
        $counts = [];
        if ([] === $contents) {
            return $counts;
        }
        foreach (
            $this->connection->fetchAllAssociative(
                ('SELECT content_id,COUNT(*) total FROM ' . Tables::TIME_RULE
                    . ' WHERE content_id IN (?) GROUP BY content_id ') . ReaderConnection::shareLock($this->connection)
                . '',
                [$contents],
                [ArrayParameterType::STRING],
            ) as $row
        ) {
            $counts['p' . $row['content_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /** @param list<string> $contents
     * @param array{string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function authoredBatchSizes(array $contents, ?array $after, bool $relative): array
    {
        $cursor = null === $after ? '' : ' AND (content_id>? OR (content_id=? AND id>?))';
        $parameters = [$contents];
        if (null !== $after) {
            array_push($parameters, $after[0], $after[0], $after[1]);
        }
        $relativeColumns = !$relative
            ? ''
            : (',offset_days,duration_seconds,
            (CAST(shape AS BINARY)=\'relative\' AND CAST(calendar_key AS BINARY)=\'gregorian\' AND CAST(variant_key AS BINARY)=\'default\' AND rrule IS NULL AND timezone IS NULL) relative_supported,
            (CAST(duration_mode AS BINARY)=\'elapsed\' AND CAST(gap_policy AS BINARY)=\'skip\' AND CAST(fold_policy AS BINARY) IN (\'earlier\',\'later\') AND CAST(end_fold_policy AS BINARY) IN (\'earlier\',\'later\',\'reject\') AND (duration_seconds IS NULL OR duration_seconds>0)) relative_zoned_supported,
            relative_result_shape relative_shape,
            JSON_TYPE(JSON_EXTRACT(parameters,\'$.data.durationDays\')) relative_duration_type,
            relative_duration_days,
            EXISTS(SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE
                . ' relative_override WHERE relative_override.rule_id=tr.id) relative_has_overrides');
        $sizes = $this->connection->fetchAllAssociative(
            'SELECT id,content_id,shape,provider_key,parameter_bytes,COALESCE(OCTET_LENGTH(rrule),0) recurrence_bytes'
            . $relativeColumns . ('
            FROM ' . Tables::TIME_RULE . ' tr FORCE INDEX (ix_rule_content) WHERE content_id IN (?)') . $cursor
            . ' ORDER BY content_id,id LIMIT 500 ' . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            [ArrayParameterType::STRING],
        );

        return $sizes;
    }

    /** @param array<string,array<string,mixed>> $owners
     * @param array{string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function bulkBatchSizes(array $owners, ?array $after, bool $absoluteOnly = false): array
    {
        $cursor = null === $after ? '' : ' AND (content_id>? OR (content_id=? AND id>?))';
        $parameters = [array_column($owners, 'id')];
        $types = [ArrayParameterType::STRING];
        if (null !== $after) {
            $parameters = [...$parameters, $after[0], $after[0], $after[1]];
        }
        $sizes = $this->connection->fetchAllAssociative(
            ('SELECT id,content_id,OCTET_LENGTH(parameters) parameter_bytes,COALESCE(OCTET_LENGTH(rrule),0) recurrence_bytes
                FROM ' . Tables::TIME_RULE . ' tr FORCE INDEX (ix_rule_content) WHERE content_id IN (?)')
            . ($absoluteOnly ? " AND shape<>'relative'" : '') . $cursor . ' ORDER BY content_id,id LIMIT 500 '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );

        return $sizes;
    }

    /** @param list<array<string,mixed>> $rules
     * @param array{string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function overrideSizes(array $rules, ?array $after): array
    {
        $cursor = null === $after ? '' : ' AND (rule_id>? OR (rule_id=? AND original_key>?))';
        $parameters = [array_column($rules, 'id')];
        if (null !== $after) {
            array_push($parameters, $after[0], $after[0], $after[1]);
        }
        $sql = ('SELECT id,rule_id,original_key,OCTET_LENGTH(patch) patch_bytes FROM ' . Tables::OCCURRENCE_OVERRIDE
                . ' WHERE rule_id IN (?)') . $cursor . ' ORDER BY rule_id,original_key LIMIT 500 '
            . ReaderConnection::shareLock($this->connection) . '';
        $sizes = $this->connection->fetchAllAssociative($sql, $parameters, [ArrayParameterType::STRING]);

        return $sizes;
    }

    /**
     * @param list<string> $wanted
     *
     * @return list<array<string,mixed>>
     */
    public function authoredWantedRows(array $wanted): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ' . self::AUTHORED_COLUMNS . (' FROM ' . Tables::TIME_RULE
                . ' FORCE INDEX (PRIMARY) WHERE id IN (?) ORDER BY content_id,id ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$wanted],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<array<string,mixed>> $sizes
     *
     * @return list<array<string,mixed>>
     */
    public function bulkRows(array $sizes): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ' . self::AUTHORED_COLUMNS . (' FROM ' . Tables::TIME_RULE
                . ' FORCE INDEX (PRIMARY) WHERE id IN (?) ORDER BY content_id,id ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [array_column($sizes, 'id')],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $rules
     *
     * @return list<array<string,mixed>>
     */
    public function lockedRuleSizes(array $rules): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id,OCTET_LENGTH(parameters) parameter_bytes,COALESCE(OCTET_LENGTH(rrule),0) recurrence_bytes
            FROM ' . Tables::TIME_RULE . ' FORCE INDEX (PRIMARY) WHERE id IN (?) ORDER BY id FOR UPDATE',
            [$rules],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $rules
     *
     * @return list<array<string,mixed>>
     */
    public function lockedRuleRows(array $rules): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ' . self::AUTHORED_COLUMNS . (' FROM ' . Tables::TIME_RULE
                . ' FORCE INDEX (PRIMARY) WHERE id IN (?) ORDER BY id FOR UPDATE'),
            [$rules],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array<string,mixed>>
     */
    public function lockedRuleOwners(array $ids): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT p.*,
            c.canonical_schedule_id,c.event_status,c.spoken_locale,l.context_content_id FROM ' . Tables::PUBLICATION . ' p
            LEFT JOIN ' . Tables::CONTENT . ' c ON c.id=p.id LEFT JOIN ' . Tables::COLLECTION . ' l ON l.id=p.id
            WHERE p.id IN (?) ORDER BY p.id FOR UPDATE',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $ids
     *
     * @return array<int|string,mixed>
     */
    public function unitGenerations(array $ids): array
    {
        return $this->connection->fetchAllKeyValue(
            ('SELECT unit_id,generation_token FROM ' . Tables::CACHE_EVALUATION_COVERAGE
                . ' WHERE unit_kind=\'series\' AND unit_id IN (?) ') . ReaderConnection::shareLock($this->connection)
            . '',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param array<string,mixed> $publication
     *
     * @return array<string,mixed>|false
     */
    public function singleRuleSize(Identity $series, array $publication, bool $write): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,OCTET_LENGTH(parameters) parameter_bytes,COALESCE(OCTET_LENGTH(rrule),0) recurrence_bytes FROM '
                . Tables::TIME_RULE . ' WHERE public_uuid=? AND content_id=? ') . $this->lock($write),
            [$series->bytes(), $publication['id']],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    private function lock(bool $write): string
    {
        return $write ? 'FOR UPDATE' : '' . ReaderConnection::shareLock($this->connection) . '';
    }

    /**
     * @param array<string,mixed> $row
     */
    public function singleGeneration(array $row): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT generation_token FROM ' . Tables::CACHE_EVALUATION_COVERAGE
                . ' WHERE unit_kind=\'series\' AND unit_id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$row['id']],
        );
    }

    /**
     * @param array<string,mixed> $size
     *
     * @return array<string,mixed>|false
     */
    public function singleRuleRow(array $size, bool $write): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT ' . self::AUTHORED_COLUMNS . (' FROM ' . Tables::TIME_RULE . ' WHERE id=? ') . $this->lock($write),
            [$size['id']],
        );
    }

    /**
     * @param list<array<string,mixed>> $sizes
     *
     * @return list<array<string,mixed>>
     */
    public function overrideRows(array $sizes, bool $temporalOnly = false): array
    {
        $columns = $temporalOnly ? "id,public_uuid,rule_id,original_key,action,replacement_shape,start_date,end_date,start_utc,end_utc,
            JSON_REMOVE(patch,'$.data.texts') patch,version,SHA2(patch,256) patch_guard" : '*';

        return $this->connection->fetchAllAssociative(
            'SELECT ' . $columns . (' FROM ' . Tables::OCCURRENCE_OVERRIDE
                . ' WHERE id IN (?) ORDER BY rule_id,original_key ') . ReaderConnection::shareLock($this->connection)
            . '',
            [array_column($sizes, 'id')],
            [ArrayParameterType::STRING],
        );
    }

    public function insertTimeVersion(): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT time_data_version FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 ')
            . ReaderConnection::shareLock($this->connection) . '',
        );
    }

    public function insertAuthoredRule(
        FixedTimeDefinition|RelativeTimeDefinition $time,
        ?Identity $id,
        string $content,
        string $version,
    ): int|string {
        $relative = $time instanceof RelativeTimeDefinition;

        return $this->connection->insert(
            Tables::TIME_RULE,
            $time->columns() + [
                'public_uuid' => ($id ?? Identity::create())->bytes(),
                'content_id' => $content,
                'provider_key' => $relative ? RelativeRuleProvider::KEY : $time->provider(),
                'calendar_key' => 'gregorian',
                'variant_key' => 'default',
                'parameters' => $time->parameters(),
                'temporal_digest' => $time->digest($version),
            ],
            ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
        );
    }

    public function replaceTimeVersion(): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT time_data_version FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 ')
            . ReaderConnection::shareLock($this->connection) . '',
        );
    }

    /**
     * @param array<string,mixed> $columns
     */
    public function replaceAuthoredRule(
        array $columns,
        FixedTimeDefinition|RelativeTimeDefinition $time,
        string $version,
        string $rule,
    ): int|string {
        return $this->connection->update(
            Tables::TIME_RULE,
            $columns + ['temporal_digest' => $time->digest($version)],
            ['id' => $rule],
            ['temporal_digest' => ParameterType::BINARY],
        );
    }

    public function advanceRule(string $rule): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::TIME_RULE . ' SET version=version+1 WHERE id=?',
            [$rule],
        );
    }

    /** Read the storage-computed eligibility of the rule still locked by the writer. */
    public function readSupportedAfterWrite(string $rule): int
    {
        $supported = $this->connection->fetchOne(
            'SELECT read_supported FROM ' . Tables::TIME_RULE . ' WHERE id=? FOR UPDATE',
            [$rule],
        );
        if (false === $supported) {
            throw new LogicException('time.updated_rule_missing');
        }

        return (int) $supported;
    }

    public function eraseCoverage(string $rule): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' WHERE unit_kind=\'series\' AND unit_id=?',
            [$rule],
        );
    }

    public function eraseOccurrences(string $rule): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::CACHE_OCCURRENCE . ' WHERE series_id=?',
            [$rule],
        );
    }
}
