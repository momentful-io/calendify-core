<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Shared\Persistence\Connection\CompactReadRow;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/** Current bounded metadata only. The caller must apply the shared publication policy.
 * @internal
 */
final readonly class PublicationReadRows
{
    public function __construct(
        private Connection $connection,
        private bool $compact = false,
        private bool $snapshot = false,
        private bool $includeModified = false,
    ) {}

    /** Keep protected fields on the admitted access revision in the SELECT that reads them.
     * Ordinary edits may change freely: this compares only publication authorization state.
     *
     * @param list<array<string,mixed>> $rows Independently admitted publication metadata
     *
     * @return array{string,list<string>}
     */
    public static function admitted(array $rows, string $alias = 'p'): array
    {
        if (\count($rows) > 500) {
            throw new LogicException('reader.metadata_batch_too_large');
        }
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row['access_version']][] = (string) $row['id'];
        }
        $clauses = $parameters = [];
        foreach ($groups as $version => $ids) {
            $clauses[] = '(' . $alias . '.access_version=? AND ' . $alias . '.id IN (' . implode(
                ',',
                array_fill(0, \count($ids), '?'),
            ) . '))';
            array_push($parameters, (string) $version, ...$ids);
        }

        return [[] === $clauses ? '0=1' : '(' . implode(' OR ', $clauses) . ')', $parameters];
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array<string, mixed>>
     */
    public function load(array $ids): array
    {
        return $this->rows($ids, 'id', ArrayParameterType::STRING);
    }

    /** @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    private function rows(array $ids, string $field, ArrayParameterType $type): array
    {
        if (\count($ids) > 500) {
            throw new LogicException('reader.metadata_batch_too_large');
        }
        if ([] === $ids) {
            return [];
        }
        $projection = $this->compact ? CompactReadRow::PUBLICATION . ($this->includeModified ? ',p.updated_at' : '')
            : 'p.*';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . $projection . (',
            c.canonical_schedule_id,c.event_status,c.spoken_locale,l.context_content_id FROM ' . Tables::PUBLICATION . ' p
            LEFT JOIN ' . Tables::CONTENT . ' c ON c.id=p.id LEFT JOIN ' . Tables::COLLECTION . ' l ON l.id=p.id
            WHERE p.') . $field . ' IN (?) ORDER BY p.id ' . ($this->snapshot
                ? ''
                : '' . ReaderConnection::shareLock(
                    $this->connection,
                ) . ''),
            [$ids],
            [$type],
        );

        return $rows;
    }

    /** @param list<string> $ids Public UUID bytes, at most one page
     * @return list<array<string, mixed>>
     */
    public function loadPublic(array $ids): array
    {
        return $this->rows($ids, 'public_uuid', ArrayParameterType::BINARY);
    }
}
