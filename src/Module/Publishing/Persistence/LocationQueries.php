<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\StrictJson;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use LogicException;
use stdClass;

/** Assigned and catalogue location SQL with typed row conversion. The caller owns authorization and transaction lifetime.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal caller owns authorization and transaction
 */
final readonly class LocationQueries
{
    public function __construct(
        private Connection $connection,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** @return array<string,mixed>|false */
    public function metadata(Identity $id, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,publisher_id,version FROM ' . Tables::LOCATION . ' WHERE public_uuid=? ') . ($write
                ? 'FOR UPDATE' : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @param list<Identity> $identities
     * @return list<string>
     */
    public function existingPublishers(array $identities): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT publisher_id FROM ' . Tables::LOCATION
                . ' WHERE public_uuid IN (?) ORDER BY public_uuid FOR UPDATE',
                [array_map(static fn(Identity $id): string => $id->bytes(), $identities)],
                [ArrayParameterType::BINARY],
            ),
        );
    }

    /** @param list<Identity> $identities
     * @return array<string,Location>
     */
    public function many(array $identities): array
    {
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT l.*,p.public_uuid publisher_uuid FROM ' . Tables::LOCATION . ' l JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=l.publisher_id WHERE l.public_uuid IN (?) ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [array_map(static fn(Identity $id): string => $id->bytes(), $identities)],
            [ArrayParameterType::BINARY],
        );
        $result = [];
        foreach ($rows as $row) {
            $item = $this->view($row);
            $result[(string) $item->id] = $item;
        }

        return $result;
    }

    /** @param array<string,mixed> $row */
    public function view(array $row): Location
    {
        try {
            $details = $this->details($row);
        } catch (InvalidArgumentException) {
            throw new OperationFailed(
                'location.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return new Location(
            Identity::fromBytes((string) $row['public_uuid']),
            Identity::fromBytes((string) $row['publisher_uuid']),
            (string) $row['version'],
            $details,
        );
    }

    /** @param array<string,mixed> $row */
    private function details(array $row): LocationDetails
    {
        $payload = (new StrictJson())->decode((string) $row['address']);
        if (!$payload instanceof stdClass || ($payload->schema ?? null) !== 'urn:calendify:payload:location-address:1'
            || !($payload->data ?? null) instanceof stdClass) {
            throw new OperationFailed(
                'location.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $values = [];
        foreach (['street', 'postalCode', 'city', 'region'] as $key) {
            $value = property_exists($payload->data, $key) ? $payload->data->{$key} : '';
            if (!\is_string($value)) {
                throw new OperationFailed(
                    'location.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $values[] = $value;
        }

        return new LocationDetails(
            (string) $row['label'],
            ...
            [
                ...$values,
                null === $row['country_code'] ? null : new CountryCode((string) $row['country_code']),
                $row['latitude'],
                $row['longitude'],
            ],
        );
    }

    public function insert(string $publisher, LocationDetails $details, ?Identity $identity = null): string
    {
        $this->insertMany($publisher, [(string) ($identity ?? Identity::create()) => $details]);

        return (string) $this->connection->lastInsertId();
    }

    /** @param array<string,LocationDetails> $entries */
    public function insertMany(string $publisher, array $entries): void
    {
        $parameters = $types = [];
        foreach ($entries as $uuid => $details) {
            $row = [Identity::fromString($uuid)->bytes(), $publisher, ...array_values($this->columns($details))];
            foreach ($row as $index => $value) {
                $parameters[] = $value;
                $types[] = null === $value ? ParameterType::NULL
                    : (0 === $index ? ParameterType::BINARY : ParameterType::STRING);
            }
        }
        $this->connection->executeStatement(
            ('INSERT INTO ' . Tables::LOCATION
                . ' (public_uuid,publisher_id,label,address,country_code,latitude,longitude) VALUES ') . implode(
                    ',',
                    array_fill(0, \count($entries), '(?,?,?,?,?,?,?)'),
                ),
            $parameters,
            $types,
        );
    }

    /** @return array<string,string|null> */
    private function columns(LocationDetails $details): array
    {
        return [
            'label' => $details->label,
            'address' => $details->address(),
            'country_code' => $details->country?->value,
            'latitude' => $details->latitude,
            'longitude' => $details->longitude,
        ];
    }

    public function replace(string $id, LocationDetails $details): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::LOCATION . ' SET label=?,country_code=?,latitude=?,longitude=?,
            address=JSON_SET(address,\'$.data.street\',?,\'$.data.postalCode\',?,\'$.data.city\',?,\'$.data.region\',?),version=version+1 WHERE id=?',
            [
                $details->label,
                $details->country?->value,
                $details->latitude,
                $details->longitude,
                $details->street,
                $details->postalCode,
                $details->city,
                $details->region,
                $id,
            ],
        );
    }

    public function remove(string $id): void
    {
        $this->connection->delete(Tables::LOCATION, ['id' => $id]);
    }

    public function hasUnmanagedReferences(): bool
    {
        return $this->masterReferenceQueries->unmanaged(
            Tables::LOCATION,
            Tables::CONTENT,
            'location_id',
            'fk_content_location',
            [[Tables::COLLECTION_LOCATION, 'location_id', 'fk_collection_location_location']],
        );
    }

    public function inUse(string $id): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::CONTENT . ' WHERE location_id=? LIMIT 1 ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$id],
        )
            || false !== $this->connection->fetchOne(
                ('SELECT collection_id FROM ' . Tables::COLLECTION_LOCATION . ' WHERE location_id=? LIMIT 1 ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$id],
            );
    }

    public function attach(string $content, ?string $location): void
    {
        $this->connection->update(Tables::CONTENT, ['location_id' => $location], ['id' => $content]);
    }

    public function forContent(string $content, string $accessVersion): ?Location
    {
        $row = $this->connection->fetchAssociative(
            ('SELECT l.*,p.public_uuid publisher_uuid,cp.publisher_id content_publisher_id FROM ' . Tables::CONTENT
                . ' c JOIN ' . Tables::PUBLICATION . ' cp ON cp.id=c.id JOIN ' . Tables::LOCATION
                . ' l ON l.id=c.location_id JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=l.publisher_id WHERE c.id=? AND cp.access_version=? ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$content, $accessVersion],
        );

        if (false !== $row && (string) $row['publisher_id'] !== (string) $row['content_publisher_id']) {
            throw new OperationFailed(
                'location.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return false === $row ? null : $this->view($row);
    }

    /** Known builtin event metadata only, after admission and installed-schema confirmation by Core.
     * The physical association remains intact; locationType controls attendance/display, not access.
     * No complete type payload or unrelated content is read.
     *
     * @param list<array<string,mixed>> $contents At most 500 currently admitted content rows
     *
     * @return array<string,array{locationType:string,virtualLocationName:?string,virtualLocationUrl:?string}>
     */
    public function eventPlaces(array $contents): array
    {
        if (\count($contents) > 500) {
            throw new LogicException('reader.invalid_location_scope');
        }
        if ([] === $contents) {
            return [];
        }
        [$admitted, $parameters] = PublicationReadRows::admitted($contents);
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT c.id,
            COALESCE(JSON_UNQUOTE(JSON_EXTRACT(c.attributes,\'$.data.locationType\')),\'physical\') location_type,
            JSON_UNQUOTE(JSON_EXTRACT(c.attributes,\'$.data.virtualLocationName\')) virtual_name,
            JSON_UNQUOTE(JSON_EXTRACT(c.attributes,\'$.data.virtualLocationUrl\')) virtual_url
            FROM ' . Tables::CONTENT . ' c JOIN ' . Tables::PUBLICATION . ' p ON p.id=c.id WHERE ') . $admitted . " AND p.type_key='calendify.event'
                AND JSON_UNQUOTE(JSON_EXTRACT(c.attributes,'$.schema'))='urn:calendify:payload:content-event:1'
            ORDER BY c.id " . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
        );
        $places = [];
        foreach ($rows as $row) {
            $places[(string) $row['id']] = [
                'locationType' => (string) $row['location_type'],
                'virtualLocationName' => null === $row['virtual_name'] ? null : (string) $row['virtual_name'],
                'virtualLocationUrl' => null === $row['virtual_url'] ? null : (string) $row['virtual_url'],
            ];
        }

        return $places;
    }

    /** Only the already admitted content's assigned label is needed for a finite export.
     * Keep the same publisher-assignment check and current locks without loading address,
     * contact, coordinates or full Location DTOs for every occurrence owner.
     *
     * @param list<array<string,mixed>> $contents At most 500 currently admitted content rows
     *
     * @return array<string,string>
     */
    public function labelsForContents(array $contents): array
    {
        if (\count($contents) > 500) {
            throw new LogicException('reader.invalid_location_scope');
        }
        if ([] === $contents) {
            return [];
        }
        [$admitted, $parameters] = PublicationReadRows::admitted($contents, 'cp');
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT c.id content_id,l.label,l.publisher_id,cp.publisher_id content_publisher_id
            FROM ' . Tables::CONTENT . ' c JOIN ' . Tables::PUBLICATION . ' cp ON cp.id=c.id JOIN ' . Tables::LOCATION
                . ' l ON l.id=c.location_id JOIN ' . Tables::ACCOUNT . ' p ON p.id=l.publisher_id
            WHERE ') . $admitted . ' ORDER BY c.id ' . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
        );
        $labels = [];
        foreach ($rows as $row) {
            if ((string) $row['publisher_id'] !== (string) $row['content_publisher_id']) {
                throw new OperationFailed(
                    'location.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $labels[(string) $row['content_id']] = (string) $row['label'];
        }

        return $labels;
    }

    /** Bounded assigned locations; a parent/catalogue never grants child read authority.
     * @param list<array<string,mixed>> $contents At most 500 currently admitted content rows
     *
     * @return array<string,Location>
     */
    public function forContents(array $contents): array
    {
        if (\count($contents) > 500) {
            throw new LogicException('reader.invalid_location_scope');
        }
        if ([] === $contents) {
            return [];
        }
        [$admitted, $parameters] = PublicationReadRows::admitted($contents, 'cp');
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT c.id content_id,l.*,p.public_uuid publisher_uuid,cp.publisher_id content_publisher_id
            FROM ' . Tables::CONTENT . ' c JOIN ' . Tables::PUBLICATION . ' cp ON cp.id=c.id JOIN ' . Tables::LOCATION
                . ' l ON l.id=c.location_id JOIN ' . Tables::ACCOUNT . ' p ON p.id=l.publisher_id
            WHERE ') . $admitted . ' ORDER BY c.id ' . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
        );
        $views = [];
        foreach ($rows as $row) {
            if ((string) $row['publisher_id'] !== (string) $row['content_publisher_id']) {
                throw new OperationFailed(
                    'location.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $views[(string) $row['content_id']] = $this->view($row);
        }

        return $views;
    }

    public function inserted(string $id): Location
    {
        $row = $this->connection->fetchAssociative(
            ('SELECT l.*,p.public_uuid publisher_uuid FROM ' . Tables::LOCATION . ' l JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=l.publisher_id WHERE l.id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        );
        if (false === $row) {
            throw new OperationFailed(
                'location.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return $this->view($row);
    }

    /** @return list<Location> */
    public function page(string $publisher, ?Identity $after, int $limit): array
    {
        $parameters = [$publisher];
        $types = [ParameterType::STRING];
        $where = '';
        if (null !== $after) {
            $where = ' AND l.public_uuid>?';
            $parameters[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }
        $parameters[] = $limit;
        $types[] = ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT l.*,p.public_uuid publisher_uuid FROM ' . Tables::LOCATION . ' l JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=l.publisher_id WHERE l.publisher_id=?') . $where . ' ORDER BY l.public_uuid LIMIT ? '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );

        return array_map($this->view(...), $rows);
    }
}
