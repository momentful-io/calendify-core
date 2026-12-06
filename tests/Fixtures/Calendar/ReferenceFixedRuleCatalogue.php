<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Calendar;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use DomainException;
use Generator;
use InvalidArgumentException;
use LogicException;

/** Exhaustive fixed-rule comparison in the caller's ordinary view or explicit writer fence. */
final readonly class ReferenceFixedRuleCatalogue
{
    public function __construct(private Connection $connection, private RuleRegistry $providers) {}

    public function requireProvider(): void
    {
        $provider = $this->providers->require('calendify.fixed');
        $definition = $provider->describe();
        if (!$provider instanceof FixedRuleProvider || '1' !== $definition->version
            || '0.1' !== $definition->contractVersion
            || 'urn:calendify:payload:time-fixed:1' !== $definition->payloadSchema) {
            throw new DomainException('time.fixed_reader_unavailable');
        }
    }

    /**
     * @param list<array<string, mixed>> $owners Authorized owners, at most 500
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function batches(array $owners, bool $lookAhead = false): Generator
    {
        if (\count($owners) > 500) {
            throw new LogicException('reader.invalid_fixed_scope');
        }
        if ([] === $owners) {
            return;
        }
        $after = null;
        do {
            [$rows, $more] = $this->classifiedPage($owners, $after, $lookAhead);
            if ([] !== $rows) {
                yield $rows;
            }
            $last = end($rows);
            $after = false === $last ? null : [(string) $last['content_id'], (string) $last['id']];
        } while ($more);
    }

    /**
     * @param list<array<string, mixed>> $owners
     * @param array{string, string}|null $after
     *
     * @return array{list<array<string, mixed>>, bool}
     */
    private function classifiedPage(array $owners, ?array $after, bool $lookAhead): array
    {
        $cursor = null === $after ? '' : ' AND (content_id>? OR (content_id=? AND id>?))';
        $parameters = [array_column($owners, 'id')];
        if (null !== $after) {
            array_push($parameters, $after[0], $after[0], $after[1]);
        }
        $limit = $lookAhead ? 501 : 500;
        // The bounded lookahead is charged/validated now, then fetched again under its original unit budget.
        $input = 'SELECT id,content_id,public_uuid,' . $this->preimage() . ' hash_preimage,COALESCE(('
            . $this->supported() . '),0) supported,
            COALESCE((' . $this->parameters() . '),0) parameters_supported,LOCATE(CHAR(92),parameters) escaped_parameters,
            OCTET_LENGTH(parameters) parameter_bytes FROM time_rule WHERE content_id IN (?)' . $cursor
            . ' ORDER BY content_id,id LIMIT ' . $limit . ' ' . ReaderConnection::nestedShareLock($this->connection);
        $sql = 'SELECT id,content_id,public_uuid,UNHEX(SHA2(hash_preimage,256)) source_guard,OCTET_LENGTH(hash_preimage) hash_input_bytes,
            supported,parameters_supported,escaped_parameters,parameter_bytes FROM (' . $input
            . ') classified ORDER BY content_id,id';
        $rows = $this->connection->fetchAllAssociative($sql, $parameters, [ArrayParameterType::STRING]);
        $this->validateRows($rows);
        $more = $lookAhead ? \count($rows) > 500 : 500 === \count($rows);
        if ($lookAhead && $more) {
            array_pop($rows);
        }

        return [$rows, $more];
    }

    private function preimage(): string
    {
        $fields = [
            'id',
            'content_id',
            'provider_key',
            'version',
            'shape',
            'start_date',
            'end_date',
            'local_start',
            'local_end',
            'timezone',
            'offset_days',
            'duration_seconds',
            'duration_mode',
            'fold_policy',
            'end_fold_policy',
            'gap_policy',
            'rrule',
            'calendar_key',
            'variant_key',
            'CAST(parameters AS CHAR)',
            'start_utc',
            'end_utc',
        ];

        // The final 48 bytes have fixed width (UUID16 + digest32), so no binary JSON/hex copy is needed.
        return 'CONCAT(CAST(JSON_ARRAY(' . implode(',', $fields) . ') AS BINARY),public_uuid,temporal_digest)';
    }

    private function supported(): string
    {
        return "CAST(provider_key AS BINARY)='calendify.fixed' AND CAST(shape AS BINARY) IN ('date','unknown','zoned')
            AND CAST(calendar_key AS BINARY)='gregorian' AND CAST(variant_key AS BINARY)='default' AND rrule IS NULL AND offset_days IS NULL
            AND OCTET_LENGTH(parameters)<=65536 AND " . $this->bounds();
    }

    private function bounds(): string
    {
        return "((shape IN ('date','unknown') AND " . $this->date('start_date') . "
            AND (shape='unknown' OR end_date IS NOT NULL)
            AND (end_date IS NULL OR (" . $this->date('end_date') . " AND end_date>start_date)))
            OR (shape='zoned' AND " . $this->date('start_utc') . '
            AND (end_utc IS NULL OR (' . $this->date('end_utc') . ' AND end_utc>start_utc))))';
    }

    private function date(string $field): string
    {
        return '(YEAR(' . $field . ') BETWEEN 1000 AND 9999 AND MONTH(' . $field . ') BETWEEN 1 AND 12
            AND DAYOFMONTH(' . $field . ') BETWEEN 1 AND DAYOFMONTH(LAST_DAY(' . $field . ')))';
    }

    private function parameters(): string
    {
        return "JSON_TYPE(parameters)='OBJECT' AND JSON_LENGTH(parameters)=2
            AND JSON_TYPE(JSON_EXTRACT(parameters,'$.schema'))='STRING'
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(parameters,'$.schema')) AS BINARY)=CAST('urn:calendify:payload:time-fixed:1' AS BINARY)
            AND JSON_TYPE(JSON_EXTRACT(parameters,'$.data'))='OBJECT' AND JSON_LENGTH(JSON_EXTRACT(parameters,'$.data'))=0";
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function validateRows(array $rows): void
    {
        $fallback = [];
        foreach ($rows as $row) {
            if (1 !== (int) $row['supported'] || 32 !== \strlen((string) $row['source_guard'])) {
                throw new DomainException('time.fixed_reader_unsupported');
            }
            if (1 !== (int) $row['parameters_supported'] || 0 !== (int) $row['escaped_parameters']) {
                $fallback[] = (string) $row['id'];
            }
        }
        $this->validateParameterRows($fallback);
    }

    /**
     * @param list<string> $ids Already admitted parameter bytes, no more than 500 rows
     */
    private function validateParameterRows(array $ids): void
    {
        if ([] === $ids) {
            return;
        }
        foreach (array_chunk($ids, 500) as $batch) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id,parameters FROM time_rule WHERE id IN (?) ORDER BY id ' . ReaderConnection::shareLock(
                    $this->connection,
                ),
                [$batch],
                [ArrayParameterType::STRING],
            );
            if (\count($rows) !== \count($batch)) {
                throw new DomainException('evaluation.context_changed');
            }
            foreach ($rows as $row) {
                try {
                    $this->providers->validateParameters('calendify.fixed', (string) $row['parameters']);
                } catch (InvalidArgumentException) {
                    throw new DomainException('time.fixed_reader_unsupported');
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rules Classified complete batch
     *
     * @return array<string, array<string, mixed>> Rule key → original unit bounds
     */
    public function originals(array $rules, ReadWindow $window): array
    {
        $parameters = [
            array_column($rules, 'id'),
            (string) $window->dateUntil,
            (string) $window->dateFrom,
            (string) $window->dateFrom,
            $window->utcUntil->format('Y-m-d H:i:s.u'),
            $window->utcFrom->format('Y-m-d H:i:s.u'),
            $window->utcFrom->format('Y-m-d H:i:s.u'),
        ];
        $sql = "SELECT id,shape,start_date,end_date,start_utc,end_utc FROM time_rule WHERE provider_key='calendify.fixed' AND id IN (?) AND
            ((shape IN ('date','unknown') AND start_date<? AND (end_date>? OR (end_date IS NULL AND start_date>=?)))
            OR (shape='zoned' AND start_utc<? AND (end_utc>? OR (end_utc IS NULL AND start_utc>=?)))) ORDER BY id "
            . ReaderConnection::shareLock($this->connection);
        $originals = [];
        foreach ($this->connection->fetchAllAssociative($sql, $parameters, [ArrayParameterType::STRING]) as $row) {
            $originals['r' . $row['id']] = $row;
        }

        return $originals;
    }
}
