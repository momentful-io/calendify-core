<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/** Applies one source-owned definition under the already locked publisher/source guard.
 * @internal
 */
final readonly class ImportItemWorkflow
{
    private ImportMappings $mappings;

    public function __construct(
        private ImportDefinitions $definitions,
        Connection $connection,
        private TypeRegistry $types,
        private int $maxCollections,
        private OperationLog $operationLog,
        private Persistence\ImportPublicationQueries $importPublicationQueries,
        private Persistence\IdentityQueries $identityQueries,
        ?ImportMappings $mappings = null,
    ) {
        $this->mappings = $mappings ?? new ImportMappings(
            connection: $connection,
            identityQueries: $this->identityQueries,
        );
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string,mixed>|null $context Already locked current canonical parent
     *
     * @return array{id: Identity, internal: string, version: string, changed: bool, warnings:list<string>,timeChanged:bool}
     */
    public function apply(
        AuthenticatedAccount $actor,
        Identity $sourceId,
        array $source,
        ImportPublication $item,
        DateTimeImmutable $now,
        ?string $managedHash = null,
        ?array $context = null,
    ): array {
        if ($source['publisher_uuid'] !== $item->draft->publisher->bytes()) {
            throw new OperationFailed('import.publisher_mismatch', failureCode: 'import.publisher_mismatch');
        }
        $this->types->validatePayload($item->draft->type, $item->draft->payload);
        $hash = $managedHash ?? $item->sourceHash();
        $mappings = $this->mappings;
        $mapping = $this->mapping($source, $sourceId, $item, $mappings);
        $id = false === $mapping
            ? $item->key->initialTarget($sourceId)
            : Identity::fromBytes(
                (string) $mapping['target_uuid'],
            );
        $definitions = $this->definitions;
        $definition = false === $mapping ? $definitions->create(
            $actor,
            $source,
            $item,
            $id,
            $now,
            $this->maxCollections,
            $context,
        ) : $definitions->update($actor, $source, $mapping, $item, $id, $now, $hash);
        $version = $definition['version'];
        $warnings = $definition['warnings'];
        if (false !== $mapping && hash_equals((string) $mapping['last_source_hash'], $hash)) {
            return [
                'id' => $id,
                'internal' => (string) $mapping['publication_id'],
                'version' => $version,
                'changed' => false,
                'warnings' => [],
                'timeChanged' => false,
            ];
        }
        $internal = false === $mapping ? (string) ($this->importPublicationQueries)->mappedPublication($id)
            : (string) $mapping['publication_id'];
        if (false === $mapping) {
            $mappings->insert(
                $source,
                $sourceId,
                $item->key,
                $id,
                $internal,
                ['last_source_hash' => $hash, 'last_target_version' => $version, 'feed_uid' => $item->feedUid],
            );
        } else {
            $mappings->advance($source, $internal, $hash, $version, $item->feedUid);
        }
        $this->operationLog->record(
            'import.item_apply',
            'success',
            $now,
            $source['authority'],
            $id,
            reason: \in_array(
                'visibility.inheritance_skipped',
                $warnings,
                true,
            ) ? 'visibility.inheritance_skipped' : null,
            resourceVersion: $version,
        );

        return [
            'id' => $id,
            'internal' => $internal,
            'version' => $version,
            'changed' => true,
            'warnings' => $warnings,
            'timeChanged' => $definition['timeChanged'],
        ];
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>|false
     */
    private function mapping(
        array $source,
        Identity $sourceId,
        ImportPublication $item,
        ImportMappings $mappings,
    ): array|false {
        $mapping = $mappings->find($source, $sourceId, $item->key);
        if (false !== $mapping) {
            $mappings->baseline($source, (string) $mapping['publication_id']);
            if (null !== $mapping['feed_uid'] && $mapping['feed_uid'] !== $item->feedUid) {
                throw new OperationFailed('import.feed_uid_conflict', failureCode: 'import.feed_uid_conflict');
            }
        }

        return $mapping;
    }
}
