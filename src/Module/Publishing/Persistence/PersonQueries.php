<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\StrictJson;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use stdClass;

/** Caller owns the transaction/current authority; opaque details are never rewritten through PHP.
 * @internal
 * SQL for publisher-scoped person details and catalogue references.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PersonQueries
{
    public function __construct(
        private Connection $connection,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** @return array<string,mixed>|false */
    public function metadata(Identity $id, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,publisher_id,version FROM ' . Tables::PERSON . ' WHERE public_uuid=? ') . ($write ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock($this->connection) . ''),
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
                'SELECT publisher_id FROM ' . Tables::PERSON
                . ' WHERE public_uuid IN (?) ORDER BY public_uuid FOR UPDATE',
                [array_map(static fn(Identity $id): string => $id->bytes(), $identities)],
                [ArrayParameterType::BINARY],
            ),
        );
    }

    /** @param list<Identity> $identities
     * @return array<string,Person>
     */
    public function many(array $identities): array
    {
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT t.*,p.public_uuid publisher_uuid FROM ' . Tables::PERSON . ' t JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=t.publisher_id WHERE t.public_uuid IN (?) ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [array_map(static fn(Identity $id): string => $id->bytes(), $identities)],
            [ArrayParameterType::BINARY],
        );
        $result = [];
        foreach ($rows as $row) {
            $item = $this->fromRow($row);
            $result[(string) $item->id] = $item;
        }

        return $result;
    }

    /** @param array<string,mixed> $row */
    public function fromRow(array $row): Person
    {
        $value = (new StrictJson())->decode((string) $row['details']);
        if (!$value instanceof stdClass || ($value->schema ?? null) !== 'urn:calendify:payload:person-details:1') {
            throw new OperationFailed(
                'person.unsupported_schema',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        if (!($value->data ?? null) instanceof stdClass) {
            throw new OperationFailed(
                'person.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $details = $this->details((string) $row['display_name'], $value->data);

        return new Person(
            Identity::fromBytes((string) $row['public_uuid']),
            Identity::fromBytes((string) $row['publisher_uuid']),
            (string) $row['version'],
            $details,
        );
    }

    private function details(string $name, stdClass $data): PersonDetails
    {
        if (property_exists($data, 'labels') && !$data->labels instanceof stdClass) {
            throw new OperationFailed(
                'person.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        try {
            return new PersonDetails(
                $name, $this->optionalText($data, 'biography'), $this->optionalText($data, 'website'),
                isset($data->labels) ? get_object_vars($data->labels) : [],
            );
        } catch (InvalidArgumentException) {
            throw new OperationFailed(
                'person.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    private function optionalText(stdClass $data, string $name): ?string
    {
        if (!property_exists($data, $name)) {
            return null;
        }

        return \is_string($data->{$name})
            ? $data->{$name}
            : throw new OperationFailed(
                'person.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
    }

    public function insert(string $publisher, PersonDetails $details, ?Identity $identity = null): Person
    {
        $this->insertMany($publisher, [(string) ($identity ?? Identity::create()) => $details]);

        return $this->get((string) $this->connection->lastInsertId());
    }

    /** @param array<string,PersonDetails> $entries */
    public function insertMany(string $publisher, array $entries): void
    {
        $parameters = $types = [];
        foreach ($entries as $uuid => $details) {
            $row = [Identity::fromString($uuid)->bytes(), $publisher, $details->displayName, $details->payload()];
            array_push($parameters, ...$row);
            array_push(
                $types,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
            );
        }
        $this->connection->executeStatement(
            ('INSERT INTO ' . Tables::PERSON . ' (public_uuid,publisher_id,display_name,details) VALUES ') . implode(
                ',',
                array_fill(0, \count($entries), '(?,?,?,?)'),
            ),
            $parameters,
            $types,
        );
    }

    public function get(string $id): Person
    {
        $row = $this->connection->fetchAssociative(
            ('SELECT t.*,p.public_uuid publisher_uuid FROM ' . Tables::PERSON . ' t JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=t.publisher_id WHERE t.id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        );
        if (false === $row) {
            throw new OperationFailed(
                'person.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return $this->fromRow($row);
    }

    /** @return list<Person> */
    public function page(string $publisher, ?Identity $after, int $limit): array
    {
        $parameters = [$publisher];
        $types = [ParameterType::STRING];
        $where = '';
        if (null !== $after) {
            $where = ' AND t.public_uuid>?';
            $parameters[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }
        $parameters[] = $limit;
        $types[] = ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT t.*,p.public_uuid publisher_uuid FROM ' . Tables::PERSON . ' t JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=t.publisher_id WHERE t.publisher_id=?') . $where . ' ORDER BY t.public_uuid LIMIT ? '
            . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );

        return array_map($this->fromRow(...), $rows);
    }

    public function replace(string $id, PersonDetails $details): void
    {
        $expression = "JSON_SET(details,'$.data.labels',JSON_EXTRACT(?,'$'))";
        $parameters = [json_encode((object) $details->labels, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)];
        foreach (['biography' => $details->biography, 'website' => $details->website] as $name => $value) {
            if (null === $value) {
                $expression = 'JSON_REMOVE(' . $expression . ",'$.data." . $name . "')";
            } else {
                $expression = 'JSON_SET(' . $expression . ",'$.data." . $name . "',?)";
                $parameters[] = $value;
            }
        }
        $this->connection->executeStatement(
            ('UPDATE ' . Tables::PERSON . ' SET display_name=?,details=') . $expression
            . ',version=version+1 WHERE id=?',
            [$details->displayName, ...$parameters, $id],
        );
    }

    /** Only the installed restrictive assignment reference has a supported lifecycle. */
    public function hasUnmanagedReferences(): bool
    {
        return $this->masterReferenceQueries->unmanaged(
            Tables::PERSON,
            Tables::CONTENT_PERSON,
            'person_id',
            'fk_content_person_person',
        );
    }

    public function inUse(string $id): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT person_id FROM ' . Tables::CONTENT_PERSON . ' WHERE person_id=? LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        );
    }

    public function remove(string $id): void
    {
        $this->connection->delete(Tables::PERSON, ['id' => $id]);
    }
}
