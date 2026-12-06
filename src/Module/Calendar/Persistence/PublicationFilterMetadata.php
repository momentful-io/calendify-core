<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/** Indexed identity-scoped metadata extraction for already admitted publication identities; locking follows the caller context. @internal */
final readonly class PublicationFilterMetadata
{
    public function __construct(private Connection $connection) {}

    /** @param list<string> $publications Internal authorized keys, at most 100
     * @return list<array<string,mixed>> no body, full payload or unrelated location is loaded
     */
    public function metadata(array $publications): array
    {
        if ([] === $publications || \count($publications) > 100) {
            throw new LogicException('reader.invalid_filter_batch');
        }
        $rows = $this->connection->fetchAllAssociative(
            "SELECT p.id,p.type_key,c.spoken_locale,JSON_UNQUOTE(JSON_EXTRACT(c.attributes,'$.schema')) payload_schema,
            l.public_uuid room_uuid,l.label room_label,l.publisher_id room_publisher,p.publisher_id,
            " . $this->attribute('track') . ' track,' . $this->attribute('format') . (' format
            FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::CONTENT . ' c ON c.id=p.id LEFT JOIN '
                . Tables::LOCATION . ' l ON l.id=c.location_id
            WHERE p.id IN (?) ORDER BY p.id ') . ReaderConnection::shareLock($this->connection) . '',
            [$publications],
            [ArrayParameterType::STRING],
        );
        foreach ($rows as $row) {
            if (null !== $row['room_publisher'] && (string) $row['room_publisher'] !== (string) $row['publisher_id']) {
                throw new OperationFailed(
                    'location.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
        }

        return $rows;
    }

    /** Only these two built-in session fields are offered; no client JSON path or generic query language. */
    private function attribute(string $name): string
    {
        if (!\in_array($name, ['track', 'format'], true)) {
            throw new LogicException('reader.unsupported_filter');
        }

        return "CASE WHEN p.type_key='calendify.session' AND JSON_UNQUOTE(JSON_EXTRACT(c.attributes,'$.schema')) ='urn:calendify:payload:content-session:1'
            AND JSON_TYPE(JSON_EXTRACT(c.attributes,'$.data.$name'))='STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(c.attributes,'$.data.$name')) ELSE NULL END";
    }
}
