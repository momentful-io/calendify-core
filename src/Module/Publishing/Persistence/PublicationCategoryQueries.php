<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use LogicException;

/** Categories attach directly to any publication, including an empty collection. @internal */
final readonly class PublicationCategoryQueries
{
    public function __construct(
        private Connection $connection,
        private CategoryQueries $categoryQueries,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** @return list<Category> */
    public function forPublication(string $publication, ?string $accessVersion = null): array
    {
        if (null === $accessVersion && !$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT f.*,p.public_uuid publisher_uuid,root.publisher_id publication_publisher_id
            FROM ' . Tables::PUBLICATION_FACET . ' a JOIN ' . Tables::FACET . ' f ON f.id=a.facet_id LEFT JOIN '
                . Tables::ACCOUNT . ' p ON p.id=f.publisher_id
            JOIN ' . Tables::PUBLICATION . ' root ON root.id=a.publication_id WHERE a.publication_id=? AND (? IS NULL OR root.access_version=?) AND f.kind_key=\'calendify.category\'
            ORDER BY f.public_uuid LIMIT 33 ') . ReaderConnection::shareLock($this->connection) . '',
            [$publication, $accessVersion, $accessVersion],
        );
        if (\count($rows) > 32) {
            throw new OperationFailed(
                'category.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $queries = $this->categoryQueries;
        $items = [];
        foreach ($rows as $row) {
            if (null !== $row['publisher_id']
                && (string) $row['publisher_id'] !== (string) $row['publication_publisher_id']) {
                throw new OperationFailed(
                    'category.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $items[] = $queries->fromRow($row);
        }

        return $items;
    }

    /** Page-only assigned vocabulary, not permission to enumerate the publisher's catalogue.
     * @param list<array<string,mixed>> $publications Current admitted distinct publication rows, at most 100
     *
     * @return array<string,list<Category>>
     */
    public function forPublications(array $publications): array
    {
        if (\count($publications) > 100) {
            throw new LogicException('reader.invalid_category_scope');
        }
        if ([] === $publications) {
            return [];
        }
        [$admitted, $parameters] = PublicationReadRows::admitted($publications, 'root');
        $from = (' FROM ' . Tables::PUBLICATION_FACET . ' a JOIN ' . Tables::FACET . ' f ON f.id=a.facet_id LEFT JOIN '
                . Tables::ACCOUNT . ' p ON p.id=f.publisher_id
            JOIN ' . Tables::PUBLICATION . ' root ON root.id=a.publication_id WHERE ') . $admitted . " AND f.kind_key='calendify.category'
            ORDER BY a.publication_id,f.public_uuid LIMIT 3201 " . ReaderConnection::shareLock($this->connection) . '';
        $sizes = $this->connection->fetchAllAssociative(
            'SELECT a.publication_id,OCTET_LENGTH(f.details) bytes' . $from,
            $parameters,
        );
        $counts = [];
        foreach ($sizes as $size) {
            $id = (string) $size['publication_id'];
            $counts[$id] = ($counts[$id] ?? 0) + 1;
            if ($counts[$id] > 32) {
                throw new OperationFailed(
                    'category.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
        }
        $items = [];
        $queries = $this->categoryQueries;
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT a.publication_id,f.*,p.public_uuid publisher_uuid,root.publisher_id publication_publisher_id'
                . $from,
                $parameters,
            ) as $row
        ) {
            if (null !== $row['publisher_id']
                && (string) $row['publisher_id'] !== (string) $row['publication_publisher_id']) {
                throw new OperationFailed(
                    'category.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $items[(string) $row['publication_id']][] = $queries->fromRow($row);
        }

        return $items;
    }

    /** @param list<string> $facets */
    public function replace(string $publication, array $facets): void
    {
        if ($this->masterReferenceQueries->hasIncoming(Tables::PUBLICATION_FACET)) {
            throw new OperationFailed('category.assignment_references_require_resolution');
        }
        $this->connection->executeStatement(
            'DELETE a FROM ' . Tables::PUBLICATION_FACET . ' a JOIN ' . Tables::FACET
            . ' f ON f.id=a.facet_id WHERE a.publication_id=? AND f.kind_key=\'calendify.category\'',
            [$publication],
        );
        foreach ($facets as $facet) {
            $this->connection->insert(
                Tables::PUBLICATION_FACET,
                ['publication_id' => $publication, 'facet_id' => $facet],
            );
        }
    }
}
