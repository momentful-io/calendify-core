<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\StrictJson;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use stdClass;

/** Caller owns current authority/transaction; kind-specific writes retain independent facets. @internal.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CategoryQueries
{
    public function __construct(
        private Connection $connection,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** @return array<string,mixed>|false */
    public function metadata(Identity $id, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,publisher_id,version FROM ' . Tables::FACET
                . ' WHERE public_uuid=? AND kind_key=\'calendify.category\' ') . ($write ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function insert(?string $publisher, CategoryDetails $details): Category
    {
        $this->connection->insert(Tables::FACET, [
            'public_uuid' => Identity::create()->bytes(),
            'publisher_id' => $publisher,
            'kind_key' => 'calendify.category',
            'value_key' => $details->key,
            'details' => $details->payload(),
        ], ['public_uuid' => ParameterType::BINARY]);

        return $this->get((string) $this->connection->lastInsertId());
    }

    public function get(string $id): Category
    {
        $row = $this->connection->fetchAssociative(
            ('SELECT f.*,p.public_uuid publisher_uuid FROM ' . Tables::FACET . ' f LEFT JOIN ' . Tables::ACCOUNT
                . ' p ON p.id=f.publisher_id WHERE f.id=? AND f.kind_key=\'calendify.category\' ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        );
        if (false === $row) {
            throw new OperationFailed(
                'category.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return $this->fromRow($row);
    }

    /** @param array<string,mixed> $row */
    public function fromRow(array $row): Category
    {
        $value = (new StrictJson())->decode((string) $row['details']);
        if (!$value instanceof stdClass || ($value->schema ?? null) !== 'urn:calendify:payload:facet-category:1') {
            throw new OperationFailed(
                'category.unsupported_schema',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        if (!($value->data ?? null) instanceof stdClass) {
            throw new OperationFailed(
                'category.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $details = $this->details((string) $row['value_key'], $value->data);

        return new Category(
            Identity::fromBytes((string) $row['public_uuid']),
            null === $row['publisher_uuid'] ? null : Identity::fromBytes((string) $row['publisher_uuid']),
            (string) $row['version'],
            $details,
        );
    }

    private function details(string $key, stdClass $data): CategoryDetails
    {
        if (!\is_string($data->label ?? null)
            || (property_exists($data, 'labels')
                && !$data->labels instanceof stdClass)) {
            throw new OperationFailed(
                'category.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        try {
            return new CategoryDetails($key, $data->label, isset($data->labels) ? get_object_vars($data->labels) : []);
        } catch (InvalidArgumentException) {
            throw new OperationFailed(
                'category.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    /** @return list<Category> */
    public function page(?string $publisher, ?Identity $after, int $limit): array
    {
        $parameters = [$publisher];
        $types = [null === $publisher ? ParameterType::NULL : ParameterType::STRING];
        $where = '';
        if (null !== $after) {
            $where = ' AND f.public_uuid>?';
            $parameters[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }
        $parameters[] = $limit;
        $types[] = ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT f.*,p.public_uuid publisher_uuid FROM ' . Tables::FACET . ' f LEFT JOIN ' . Tables::ACCOUNT . ' p ON p.id=f.publisher_id
            WHERE f.publisher_id <=> ? AND f.kind_key=\'calendify.category\'') . $where
            . ' ORDER BY f.public_uuid LIMIT ? ' . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );

        return array_map($this->fromRow(...), $rows);
    }

    public function replace(string $id, CategoryDetails $details): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::FACET
            . ' SET value_key=?,details=JSON_SET(details,\'$.data.label\',?,\'$.data.labels\',JSON_EXTRACT(?,\'$\')),version=version+1 WHERE id=?',
            [
                $details->key,
                $details->label,
                json_encode((object) $details->labels, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                $id,
            ],
        );
    }

    public function hasUnmanagedReferences(): bool
    {
        return $this->masterReferenceQueries->unmanaged(
            Tables::FACET,
            Tables::PUBLICATION_FACET,
            'facet_id',
            'fk_publication_facet_facet',
        );
    }

    public function inUse(string $id): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT facet_id FROM ' . Tables::PUBLICATION_FACET . ' WHERE facet_id=? LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        );
    }

    public function remove(string $id): void
    {
        $this->connection->delete(Tables::FACET, ['id' => $id]);
    }
}
