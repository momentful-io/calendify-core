<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Source;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Doctrine\DBAL\Connection;
use LogicException;

/** One read's authorized metadata; page consumers may defer display fields until selection.
 * @internal
 */
final class CalendarReadMetadata
{
    /** @var array<string, array{id:string,public_uuid:string,access_version:string}> Public bytes to admitted access revisions */
    private array $keys = [];
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    public function __construct(
        private readonly OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private readonly ?Connection $connection = null,
    ) {}

    /** @param array<string, mixed> $row Currently admitted metadata, without text/payloads */
    public function record(array $row): void
    {
        $uuid = (string) $row['public_uuid'];
        if (null !== $this->connection) {
            $this->keys[$uuid] = [
                'id' => (string) $row['id'],
                'public_uuid' => $uuid,
                'access_version' => (string) $row['access_version'],
            ];

            return;
        }
        $kept = array_intersect_key($row, array_flip([
            'id',
            'public_uuid',
            'publisher_id',
            'kind',
            'type_key',
            'version',
            'default_locale',
            'visibility',
            'access_version',
            'event_status',
            'spoken_locale',
        ]));
        $this->rows[$uuid] = $kept;
    }

    /** Release a consumed fallback batch; retained page metadata belongs to the outer context. */
    public function clear(): void
    {
        $this->keys = $this->rows = [];
    }

    /** Retain an admitted native export row without copying its field projection.
     * @param array<string,mixed> $row
     */
    public function retain(array $row): void
    {
        if (null !== $this->connection) {
            throw new LogicException('reader.deferred_metadata_cannot_retain');
        }
        $uuid = (string) $row['public_uuid'];
        if (isset($this->rows[$uuid])) {
            foreach (array_intersect_key($this->rows[$uuid], $row) as $field => $value) {
                if ($value !== $row[$field]) {
                    throw new OperationFailed(
                        'evaluation.context_changed',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
            }
            $this->rows[$uuid] = array_replace($this->rows[$uuid], $row);

            return;
        }
        $this->rows[$uuid] = $row;
    }

    /** @param list<Identity> $publications Root and accepted page only; keys confer no authority */
    public function prepare(array $publications): void
    {
        if (null === $this->connection) {
            return;
        }
        $wanted = [];
        foreach ($publications as $publication) {
            $uuid = $publication->bytes();
            $key = $this->keys[$uuid] ?? throw new LogicException('reader.unauthorized_hydration');
            if (!isset($this->rows[$uuid])) {
                $wanted[$uuid] = $key;
            }
        }
        if ([] !== $wanted) {
            $this->load(array_values($wanted));
        }
    }

    /** @param list<array{id:string,public_uuid?:string,access_version:string}> $keys */
    private function load(array $keys): void
    {
        $this->connection ?? throw new LogicException('reader.metadata_connection_required');
        foreach (array_chunk($keys, 101) as $batch) {
            $rows = $this->occurrenceMetadataQueries->metadataRows($batch);
            if (\count($rows) !== \count($batch)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            foreach ($rows as $row) {
                $this->rows[(string) $row['public_uuid']] = $row;
            }
        }
    }

    /** Already admitted identity and access revision, without loading display fields.
     * @return array{id:string,public_uuid:string,access_version:string}
     */
    public function key(Identity $id): array
    {
        $uuid = $id->bytes();
        if (isset($this->keys[$uuid])) {
            return $this->keys[$uuid];
        }
        $row = $this->rows[$uuid] ?? throw new LogicException('reader.unauthorized_hydration');

        return [
            'id' => (string) $row['id'],
            'public_uuid' => $uuid,
            'access_version' => (string) $row['access_version'],
        ];
    }

    /** @return array<string, mixed> Only authorized captured/prepared metadata */
    public function require(Identity $id): array
    {
        return $this->rows[$id->bytes()] ?? throw new LogicException('reader.unauthorized_hydration');
    }
}
