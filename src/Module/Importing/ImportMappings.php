<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Shared\Json\PayloadValidator;
use Doctrine\DBAL\Connection;
use LogicException;

/** Retained source-key bindings and one shared managed baseline per source/target.
 * @internal
 */
final class ImportMappings
{
    private readonly PayloadValidator $tuples;
    /** @var array<string,array<string,mixed>|false>|null One locked atomic unit only; never permissions. */
    private ?array $prefetched = null;
    /** @var array<string,array<string,true>> */
    private array $byPublication = [];
    /** @var array<string,array<string,mixed>> Validated locked alias sets within this atomic unit only. */
    private array $baselines = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Persistence\IdentityQueries $identityQueries,
    ) {
        $this->tuples = new PayloadValidator(
            [(string) file_get_contents(\dirname(__DIR__, 3) . '/resources/schema/external-source-tuple-1.schema.json')],
        );
    }

    /** All declared primary, alias, parent and context identities for this atomic unit.
     * @param list<ImportGraph> $graphs
     */
    public function prefetchGraphs(Identity $source, array $graphs): void
    {
        $keys = [];
        foreach ($graphs as $graph) {
            $keys[] = $graph->item->key;
            array_push($keys, ...$graph->aliases);
            foreach ($graph->parents as $parent) {
                $keys[] = $parent->collection;
            }
            if (null !== $graph->context) {
                $keys[] = $graph->context;
            }
            if (null !== $graph->main) {
                $keys[] = $graph->main;
            }
        }
        $this->prefetch($source, $keys);
    }

    /** One set-based locked lookup; this object belongs only to the caller's atomic unit.
     * @param list<ExternalKey> $keys
     */
    public function prefetch(Identity $sourceId, array $keys): void
    {
        if (!$this->connection->isTransactionActive() || null !== $this->prefetched) {
            throw new LogicException('import.invalid_mapping_batch');
        }
        $hashes = [];
        foreach ($keys as $key) {
            $hash = $key->hash($sourceId);
            $hashes[bin2hex($hash)] = $hash;
        }
        $this->prefetched = array_fill_keys(array_keys($hashes), false);
        foreach (array_chunk(array_values($hashes), 500) as $chunk) {
            foreach (($this->identityQueries)->mappings($chunk) as $row) {
                $this->remember(bin2hex((string) $row['scope_hash']), $row);
            }
        }
    }

    /** @param array<string,mixed>|false $row */
    private function remember(string $hash, array|false $row): void
    {
        if (null === $this->prefetched) {
            return;
        }
        $this->prefetched[$hash] = $row;
        if (false !== $row && null !== $row['publication_id']) {
            $this->byPublication['p' . $row['publication_id']][$hash] = true;
        }
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>|false
     */
    public function find(array $source, Identity $sourceId, ExternalKey $key): array|false
    {
        $hash = bin2hex($key->hash($sourceId));
        $mapping = null !== $this->prefetched && array_key_exists($hash, $this->prefetched)
            ? $this->prefetched[$hash] : ($this->identityQueries)->mapping($key, $sourceId);
        $this->remember($hash, $mapping);
        if (false === $mapping) {
            return false;
        }
        $this->tuples->validate((string) $mapping['source_tuple'], 'urn:calendify:payload:external-source-tuple:1');
        if (!$this->sameTuple((string) $mapping['source_tuple'], $key->document($sourceId))
            || (string) $mapping['import_source_id'] !== (string) $source['id']) {
            throw new OperationFailed('import.identity_collision');
        }
        if (null !== $mapping['retired_at'] || null === $mapping['publication_id']) {
            throw new OperationFailed('import.retired_identity_requires_resolution');
        }

        return $mapping;
    }

    private function sameTuple(string $stored, string $expected): bool
    {
        $left = json_decode($stored, true, 8, \JSON_THROW_ON_ERROR);
        $right = json_decode($expected, true, 8, \JSON_THROW_ON_ERROR);
        foreach (['source', 'entityKind', 'scope', 'externalId'] as $field) {
            if ($left['data'][$field] !== $right['data'][$field]) {
                return false;
            }
        }

        return $left['schema'] === $right['schema'];
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    public function baseline(array $source, string $publication): array
    {
        $key = $source['id'] . ':' . $publication;
        if (null !== $this->prefetched && isset($this->baselines[$key])) {
            return $this->baselines[$key];
        }
        $baseline = $this->validatedBaseline($this->identityQueries->aliasBaselines($source, $publication));
        if (null !== $this->prefetched) {
            $this->baselines[$key] = $baseline;
        }

        return $baseline;
    }

    /** @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function validatedBaseline(array $rows): array
    {
        if ([] === $rows || null === $rows[0]['last_source_hash'] || null === $rows[0]['last_target_version']) {
            throw new OperationFailed('import.unmanaged_target');
        }
        if (\count($rows) > 1000) {
            throw new OperationFailed('import.alias_limit');
        }
        foreach ($rows as $row) {
            foreach (['target_uuid', 'last_source_hash', 'last_target_version', 'feed_uid'] as $field) {
                if ($row[$field] !== $rows[0][$field]) {
                    throw new OperationFailed('import.alias_baseline_conflict');
                }
            }
        }

        return $rows[0];
    }

    /** @param array<string,mixed> $source
     * @param list<string> $ids
     */
    public function prefetchBaselines(array $source, array $ids): void
    {
        if (!$this->connection->isTransactionActive() || null === $this->prefetched) {
            throw new LogicException('import.invalid_mapping_batch');
        }
        sort($ids, \SORT_STRING);
        $store = $this->identityQueries;
        foreach (array_chunk(array_values(array_unique($ids)), 64) as $chunk) {
            $group = [];
            foreach ($store->baselineBatch($source, $chunk) as $row) {
                $id = (string) $row['publication_id'];
                if ([] !== $group && $id !== (string) $group[0]['publication_id']) {
                    $this->baselines[$source['id'] . ':' . $group[0]['publication_id']] = $this->validatedBaseline(
                        $group,
                    );
                    $group = [];
                }
                $group[] = $row;
                if (\count($group) > 1000) {
                    throw new OperationFailed('import.alias_limit');
                }
            }
            if ([] !== $group) {
                $this->baselines[$source['id'] . ':' . $group[0]['publication_id']] = $this->validatedBaseline($group);
            }
        }
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $baseline
     */
    public function insert(
        array $source,
        Identity $sourceId,
        ExternalKey $key,
        Identity $target,
        string $publication,
        array $baseline,
    ): void {
        if ((int) $this->identityQueries->aliasCount($source, $publication) >= 1000) {
            throw new OperationFailed('import.alias_limit');
        }
        $this->identityQueries->insertMapping($publication, $source, $target, $key, $sourceId, $baseline);
        unset($this->prefetched[bin2hex($key->hash($sourceId))], $this->baselines[$source['id'] . ':' . $publication]);
    }

    /** @param array<string, mixed> $source */
    public function advance(
        array $source,
        string $publication,
        string $sourceHash,
        string $version,
        ?string $feedUid,
    ): void {
        $this->identityQueries->advanceAliases($sourceHash, $version, $feedUid, $source, $publication);
        $fields = ['last_source_hash' => $sourceHash, 'last_target_version' => $version, 'feed_uid' => $feedUid];
        foreach (array_keys($this->byPublication['p' . $publication] ?? []) as $hash) {
            $row = $this->prefetched[$hash] ?? false;
            if (false !== $row && (string) $row['import_source_id'] === (string) $source['id']) {
                $this->prefetched[$hash] = array_replace($row, $fields);
            }
        }
        $key = $source['id'] . ':' . $publication;
        if (isset($this->baselines[$key])) {
            $this->baselines[$key] = array_replace($this->baselines[$key], $fields);
        }
    }
}
