<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Generator;
use LogicException;

/** Native FULLTEXT documents, maintained atomically with authored translations. No token/posting store. @internal */
final readonly class SearchDocumentQueries
{
    public function __construct(private Connection $connection, private TitleDocumentQueries $titleDocumentQueries) {}

    /** A new publication has exactly its validated default translation and no occurrence overrides.
     * Reuse those authored values instead of rediscovering an empty/new index.
     */
    public function initialize(string $publication, string $identity, PublicationDraft $draft): void
    {
        $this->batch([$publication]);
        $locale = strtolower($draft->locale);
        $this->values([$publication, $identity, $locale, $draft->title, $draft->summary, $draft->body]);
        $this->connection->insert(
            Tables::PUBLICATION_SEARCH_TITLE,
            ['publication_id' => $publication, 'override_id' => '0', 'locale' => $locale, 'title' => $draft->title],
        );
    }

    /** @param list<string> $publications */
    private function batch(array $publications, bool $write = true): void
    {
        if ([] === $publications || \count($publications) > 500) {
            throw new LogicException('search.invalid_maintenance_batch');
        }
        if ($write && !$this->connection->isTransactionActive()) {
            throw new LogicException('search.maintenance_requires_transaction');
        }
    }

    /** @param list<mixed> $values */
    private function values(array $values, bool $update = false): void
    {
        $types = [];
        for ($index = 1; $index < \count($values); $index += 6) {
            $types[$index] = ParameterType::BINARY;
        }
        $this->connection->executeStatement(
            ('INSERT INTO ' . Tables::PUBLICATION_SEARCH_DOCUMENT
                . '(publication_id,publication_uuid,locale,title,summary,body) VALUES ')
            . implode(',', array_fill(0, intdiv(\count($values), 6), '(?,?,?,?,?,?)')) . ($update
                ? ' ON DUPLICATE KEY UPDATE title=VALUES(title),summary=VALUES(summary),body=VALUES(body),publication_uuid=VALUES(publication_uuid)'
                : ''),
            $values,
            $types,
        );
    }

    /** Caller holds the publication write fence. The engine owns hidden FTS IDs; public identity orders native score ties. */
    public function rebuild(string $publication): void
    {
        $this->rebuildMany([$publication]);
    }

    /** Bounded operator/import maintenance; caller holds each publication write fence.
     * @param list<string> $publications
     */
    public function rebuildMany(array $publications): void
    {
        $this->batch($publications);
        $this->connection->executeStatement(
            'DELETE FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' WHERE publication_id IN (?)',
            [$publications],
            [ArrayParameterType::STRING],
        );
        foreach ($this->translationBatches($publications) as $rows) {
            $values = [];
            foreach ($rows as $row) {
                array_push(
                    $values,
                    $row['publication_id'],
                    $row['publication_uuid'],
                    $row['locale'],
                    $row['title'],
                    $row['summary'],
                    $row['body'],
                );
            }
            $this->values($values);
        }
        foreach ($publications as $publication) {
            $this->titleDocumentQueries->rebuild($publication);
        }
    }

    /** Read each scalar size frontier once, then retain only its bounded text group.
     * @param list<string> $publications
     *
     * @return Generator<int,list<array<string,mixed>>>
     */
    private function translationBatches(array $publications, bool $changed = false): Generator
    {
        $after = null;
        do {
            $parameters = [$publications, ...(null === $after ? [] : [$after[0], $after[0], $after[1]])];
            // Known-cardinality VALUES avoids MariaDB mode-1's bulk AUTO-INC lock.
            // Keep canonical field resolution in SQL and retain the authored fence.
            $keys = $this->connection->fetchAllAssociative(
                $this->expected(null !== $after, 16, sizes: true, changed: $changed) . ' '
                . ReaderConnection::shareLock($this->connection) . '',
                $parameters,
                [ArrayParameterType::STRING],
            );
            foreach ($this->groupSizes($keys) as $limit) {
                $parameters = [$publications, ...(null === $after ? [] : [$after[0], $after[0], $after[1]])];
                $rows = $this->connection->fetchAllAssociative(
                    $this->expected(null !== $after, $limit, changed: $changed) . ' ' . ReaderConnection::shareLock(
                        $this->connection,
                    ) . '',
                    $parameters,
                    [ArrayParameterType::STRING],
                );
                $last = end($rows);
                if (false === $last || \count($rows) !== $limit) {
                    throw new OperationFailed(
                        'evaluation.context_changed',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                $after = [(string) $last['publication_id'], (string) $last['locale']];
                yield $rows;
            }
        } while (16 === \count($keys));
    }

    private function expected(
        bool $seek = false,
        ?int $limit = null,
        bool $sizes = false,
        bool $changed = false,
    ): string {
        $fields = [];
        foreach (['title', 'summary', 'body'] as $field) {
            $fields[] = 'COALESCE(t.' . $field . ',b.' . $field . ',f.' . $field . ')';
        }
        $selected = [];
        foreach (['title', 'summary', 'body'] as $index => $field) {
            $selected[] = $fields[$index] . ' ' . $field;
        }

        $selection = $sizes ? implode(
            '+',
            array_map(static fn(string $field): string => 'COALESCE(OCTET_LENGTH(' . $field . '),0)', $fields),
        ) . ' bytes'
            : implode(',', $selected) . ($changed ? ',existing.title previous_title' : '');

        return 'SELECT p.id publication_id,p.public_uuid publication_uuid,LOWER(t.locale) locale,' . $selection
            . (' FROM ' . Tables::PUBLICATION_TEXT . ' t JOIN ' . Tables::PUBLICATION . ' p ON p.id=t.publication_id
            LEFT JOIN ' . Tables::PUBLICATION_TEXT . ' b ON b.publication_id=p.id AND b.locale=SUBSTRING_INDEX(t.locale,\'-\',1) AND b.locale<>t.locale
            LEFT JOIN ' . Tables::PUBLICATION_TEXT . ' f ON f.publication_id=p.id AND f.locale=p.default_locale AND f.locale<>t.locale AND f.locale<>SUBSTRING_INDEX(t.locale,\'-\',1)
            ') . ($changed ? (' LEFT JOIN ' . Tables::PUBLICATION_SEARCH_DOCUMENT
                . ' existing ON existing.publication_id=p.id AND existing.locale=LOWER(t.locale)') : '') . '
            WHERE p.id IN (?)' . ($changed ? ' AND (existing.id IS NULL OR NOT (CAST(existing.title AS BINARY)<=>CAST('
                . $fields[0] . ' AS BINARY)
                AND existing.publication_uuid<=>p.public_uuid AND CAST(existing.summary AS BINARY)<=>CAST(' . $fields[1]
                . ' AS BINARY) AND CAST(existing.body AS BINARY)<=>CAST(' . $fields[2] . ' AS BINARY)))' : '')
            . ($seek ? ' AND (p.id>? OR (p.id=? AND t.locale>?))' : '') . ' ORDER BY p.id,t.locale' . (null === $limit
                ? '' : ' LIMIT ' . $limit);
    }

    /** @param list<array<string,mixed>> $keys
     * @return list<int>
     */
    private function groupSizes(array $keys): array
    {
        $groups = [];
        $count = $bytes = 0;
        foreach ($keys as $key) {
            if ($count > 0 && $bytes + (int) $key['bytes'] > 1048576) {
                $groups[] = $count;
                $count = $bytes = 0;
            }
            ++$count;
            $bytes += (int) $key['bytes'];
        }
        if ($count > 0) {
            $groups[] = $count;
        }

        return $groups;
    }

    /** Authored edits retain unchanged effective translations and their ordinary IDs. */
    public function refresh(string $publication): void
    {
        $this->batch([$publication]);
        $titlesChanged = false;
        if (false !== $this->connection->fetchOne(
            'SELECT d.id FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' d LEFT JOIN ' . Tables::PUBLICATION_TEXT . ' t
            ON t.publication_id=d.publication_id AND LOWER(t.locale)=d.locale WHERE d.publication_id=? AND t.publication_id IS NULL LIMIT 1',
            [$publication],
        )) {
            $titlesChanged = true;
            $this->connection->executeStatement(
                'DELETE d FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' d LEFT JOIN ' . Tables::PUBLICATION_TEXT . ' t
                ON t.publication_id=d.publication_id AND LOWER(t.locale)=d.locale WHERE d.publication_id=? AND t.publication_id IS NULL',
                [$publication],
            );
        }
        foreach ($this->translationBatches([$publication], changed: true) as $rows) {
            $values = [];
            foreach ($rows as $row) {
                $titlesChanged = $titlesChanged || ($row['previous_title'] ?? null) !== $row['title'];
                array_push(
                    $values,
                    $row['publication_id'],
                    $row['publication_uuid'],
                    $row['locale'],
                    $row['title'],
                    $row['summary'],
                    $row['body'],
                );
            }
            $this->values($values, update: true);
        }
        if ($titlesChanged) {
            $this->titleDocumentQueries->refresh($publication);
        }
    }

    /** @param non-empty-list<string> $publications */
    public function lockPublications(array $publications): void
    {
        $this->connection->fetchFirstColumn(
            'SELECT id FROM ' . Tables::PUBLICATION . ' WHERE id IN (?) ORDER BY id FOR UPDATE',
            [$publications],
            [ArrayParameterType::STRING],
        );
    }

    /** Independent SQL comparison with current authored translations; returns only counts.
     * @param list<string> $publications
     *
     * @return array{clean:bool,expected:int,stored:int,different:int,titlePublicationsDifferent?:int}
     */
    public function verifyMany(array $publications, bool $titleDocuments = false): array
    {
        $this->batch($publications, write: false);
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) expected,COALESCE(SUM(d.id IS NULL
            OR NOT (CAST(d.title AS BINARY)<=>CAST(e.title AS BINARY) AND CAST(d.summary AS BINARY)<=>CAST(e.summary AS BINARY)
                AND CAST(d.body AS BINARY)<=>CAST(e.body AS BINARY) AND CAST(d.locale AS BINARY)<=>CAST(e.locale AS BINARY)
                AND d.publication_uuid<=>e.publication_uuid)),0) different
            FROM (' . $this->expected() . (') e LEFT JOIN ' . Tables::PUBLICATION_SEARCH_DOCUMENT
                . ' d ON d.publication_id=e.publication_id AND d.locale=e.locale'),
            [$publications],
            [ArrayParameterType::STRING],
        );
        $stored = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' WHERE publication_id IN (?)',
            [$publications],
            [ArrayParameterType::STRING],
        );
        $expected = (int) ($row['expected'] ?? 0);
        $different = (int) ($row['different'] ?? 0);

        $result = [
            'clean' => 0 === $different && $expected === $stored,
            'expected' => $expected,
            'stored' => $stored,
            'different' => $different,
        ];
        if ($titleDocuments) {
            $result['titlePublicationsDifferent'] = \count($this->titleDocumentQueries->differences($publications));
            $result['clean'] = $result['clean'] && 0 === $result['titlePublicationsDifferent'];
        }

        return $result;
    }

    /** Independent authored-corpus traversal, not a FULLTEXT candidate traversal.
     * Returns one bounded repair batch; callers must not publish a page until clean.
     *
     * @return list<string>
     */
    public function differences(): array
    {
        $after = '0';
        do {
            $ids = array_map(
                strval(...),
                $this->connection->fetchFirstColumn(
                    ('SELECT id FROM ' . Tables::PUBLICATION . ' WHERE id>? ORDER BY id LIMIT 500 ')
                    . ReaderConnection::shareLock($this->connection) . '',
                    [$after],
                ),
            );
            if ([] !== $ids && !$this->verifyMany($ids)['clean']) {
                return $ids;
            }
            if ([] !== $ids) {
                $after = $ids[array_key_last($ids)];
            }
        } while (500 === \count($ids));
        $orphan = $this->connection->fetchOne(
            'SELECT d.publication_id FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' d LEFT JOIN '
            . Tables::PUBLICATION . ' p ON p.id=d.publication_id WHERE p.id IS NULL LIMIT 1',
        );

        return false === $orphan ? [] : [(string) $orphan];
    }
}
