<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/** Explicit binding only; cannot adopt a local/foreign target or bless a local edit.
 * @internal
 */
final readonly class ImportAliasWorkflow
{
    private ImportMappings $mappings;

    public function __construct(
        Connection $connection,
        private TypeRegistry $types,
        private OperationLog $operationLog,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private Persistence\IdentityQueries $identityQueries,
        ?ImportMappings $mappings = null,
    ) {
        $this->mappings = $mappings ?? new ImportMappings(
            connection: $connection,
            identityQueries: $this->identityQueries,
        );
    }

    /** @param array<string, mixed> $source */
    public function bind(
        array $source,
        Identity $sourceId,
        Identity $target,
        string $version,
        ExternalKey $key,
        DateTimeImmutable $now,
    ): bool {
        $row = $this->publicationAccess->metadata($target, true);
        if (false === $row || (string) $row['publisher_id'] !== (string) $source['publisher_id']) {
            throw new OperationFailed('import.target_conflict');
        }
        $type = $this->types->definition((string) $row['type_key']);
        $this->actionAccess->require(
            $source['authority'],
            $type->manageAction,
            (string) $row['publisher_id'],
            (string) $row['id'],
        );
        $this->publicationAccess->requireVersion($row, $version);
        $mappings = $this->mappings;
        $baseline = $mappings->baseline($source, (string) $row['id']);
        if ($baseline['target_uuid'] !== $target->bytes()) {
            throw new OperationFailed('import.target_conflict');
        }
        if ((string) $baseline['last_target_version'] !== $version) {
            throw new OperationFailed('import.local_edit_conflict', failureCode: 'import.local_edit_conflict');
        }
        $existing = $mappings->find($source, $sourceId, $key);
        if (false !== $existing) {
            if ((string) $existing['publication_id'] !== (string) $row['id']
                || $existing['target_uuid'] !== $target->bytes()) {
                throw new OperationFailed('import.alias_conflict', failureCode: 'import.alias_conflict');
            }

            return false;
        }
        $mappings->insert($source, $sourceId, $key, $target, (string) $row['id'], $baseline);
        $this->operationLog->record(
            'import.alias_bind',
            'success',
            $now,
            $source['authority'],
            $target,
            resourceVersion: $version,
        );

        return true;
    }
}
