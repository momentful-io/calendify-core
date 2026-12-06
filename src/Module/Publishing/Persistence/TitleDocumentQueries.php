<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Text\PublicationTexts;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Generator;
use LogicException;

/** Native title documents: one base translation and only explicit title-changing occurrence variants.
 * Canonical locale/null/empty resolution is shared with display; matching/scoring stays in SQL.
 * Scope 0 denotes the base; other scopes are owning occurrence_override IDs, never generated occurrences.
 *
 * @internal
 */
final readonly class TitleDocumentQueries
{
    public function __construct(private Connection $connection) {}

    /** Explicit operator index reconstruction, even when stored field bytes still match. */
    public function rebuild(string $publication): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ' . Tables::PUBLICATION_SEARCH_TITLE . ' WHERE publication_id=?',
            [$publication],
        );
        $this->refresh($publication);
    }

    /** Caller owns the publication write fence; ordinary IDs use known-cardinality VALUES. */
    public function refresh(string $publication): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('search.transaction_required');
        }
        $orphan = (' FROM ' . Tables::PUBLICATION_SEARCH_TITLE . ' document WHERE document.publication_id=? AND document.override_id<>0 AND NOT EXISTS
            (SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE . ' exception_row JOIN ' . Tables::TIME_RULE . ' rule ON rule.id=exception_row.rule_id
                WHERE exception_row.id=document.override_id AND rule.content_id=document.publication_id)');
        if (false !== $this->connection->fetchOne('SELECT document.id' . $orphan . ' LIMIT 1', [$publication])) {
            $this->connection->executeStatement('DELETE document' . $orphan, [$publication]);
        }
        foreach ($this->expected($publication) as [$variant, $titles]) {
            $this->replace($publication, $variant, $titles);
        }
    }

    /** @return Generator<int,array{string,array<string,?string>}> */
    private function expected(string $publication): Generator
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT t.locale,t.title,p.default_locale FROM ' . Tables::PUBLICATION_TEXT . ' t JOIN '
            . Tables::PUBLICATION . ' p ON p.id=t.publication_id WHERE p.id=? ORDER BY t.locale',
            [$publication],
        );
        if ([] === $rows) {
            yield ['0', []];

            return;
        }
        $base = $titles = [];
        foreach ($rows as $row) {
            $locale = strtolower((string) $row['locale']);
            $titles[$locale] = (string) $row['title'];
            $base[$locale] = ['title' => (string) $row['title']];
        }
        yield ['0', $titles];
        $default = (string) $rows[0]['default_locale'];
        $after = '0';
        do {
            $ids = array_map(
                strval(...),
                $this->connection->fetchFirstColumn(
                    'SELECT exception_row.id FROM ' . Tables::OCCURRENCE_OVERRIDE . ' exception_row JOIN '
                    . Tables::TIME_RULE . ' rule ON rule.id=exception_row.rule_id
                WHERE rule.content_id=? AND exception_row.id>? ORDER BY exception_row.id LIMIT 100',
                    [$publication, $after],
                ),
            );
            $patches = $this->titlePatches($ids);
            foreach ($ids as $id) {
                $patch = $patches[$id] ?? [];
                $effective = [];
                if (array_any(
                    $patch,
                    static fn(?array $fields): bool => null === $fields || array_key_exists('title', $fields),
                )) {
                    foreach (array_unique([...array_keys($base), ...array_keys($patch)]) as $locale) {
                        [$fields] = (new PublicationTexts())->select($base, $locale, $default, $patch);
                        $effective[$locale] = $fields['title'];
                    }
                }
                yield [$id, $effective];
                $after = $id;
            }
        } while (100 === \count($ids));
    }

    /** Title-only authored scalars avoid transferring exception bodies/summaries.
     * @param list<string> $ids
     *
     * @return array<string,array<string,array<string,string|null>|null>>
     */
    private function titlePatches(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $path = "CONCAT('$.data.texts.',JSON_QUOTE(locales.locale))";
        $title = "CONCAT('$.data.texts.',JSON_QUOTE(locales.locale),'.title')";
        $rows = $this->connection->fetchAllAssociative(
            'SELECT exception_row.id,locales.locale,JSON_TYPE(JSON_EXTRACT(exception_row.patch,' . $path . ')) locale_type,
            JSON_CONTAINS_PATH(exception_row.patch,\'one\',' . $title
            . ') title_present,JSON_TYPE(JSON_EXTRACT(exception_row.patch,' . $title . ')) title_type,
            JSON_UNQUOTE(JSON_EXTRACT(exception_row.patch,' . $title . (')) title FROM ' . Tables::OCCURRENCE_OVERRIDE . ' exception_row
            JOIN JSON_TABLE(JSON_KEYS(exception_row.patch,\'$.data.texts\'),\'$[*]\' COLUMNS(locale VARCHAR(35) PATH \'$\')) locales ON TRUE
            WHERE exception_row.id IN (?) ORDER BY exception_row.id,locales.locale'),
            [$ids],
            [ArrayParameterType::STRING],
        );
        $patches = [];
        foreach ($rows as $row) {
            $patches[(string) $row['id']][strtolower((string) $row['locale'])] = 'NULL' === $row['locale_type']
                ? null
                : ((bool) $row['title_present'] ? [
                    'title' => 'NULL' === $row['title_type'] ? null : (string) $row['title'],
                ] : []);
        }

        return $patches;
    }

    /** @param array<string,?string> $titles */
    private function replace(string $publication, string $variant, array $titles): void
    {
        $stored = $this->stored($publication, $variant);
        $removed = array_keys(array_diff_key($stored, $titles));
        $changed = array_filter(
            $titles,
            static fn(?string $title, string $locale): bool => !array_key_exists($locale, $stored)
                || $title !== $stored[$locale],
            \ARRAY_FILTER_USE_BOTH,
        );
        if ([] === $removed && [] === $changed) {
            return;
        }
        if ([] !== $removed) {
            $this->connection->executeStatement(
                'DELETE FROM ' . Tables::PUBLICATION_SEARCH_TITLE
                . ' WHERE publication_id=? AND override_id=? AND locale IN (?)',
                [$publication, $variant, $removed],
                [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING],
            );
        }
        foreach (array_chunk($changed, 16, true) as $batch) {
            $values = [];
            foreach ($batch as $locale => $title) {
                array_push($values, $publication, $variant, $locale, $title);
            }
            $this->connection->executeStatement(
                ('INSERT INTO ' . Tables::PUBLICATION_SEARCH_TITLE
                    . '(publication_id,override_id,locale,title) VALUES ')
                . implode(',', array_fill(0, \count($batch), '(?,?,?,?)'))
                . ' ON DUPLICATE KEY UPDATE title=VALUES(title)',
                $values,
            );
        }
    }

    /** @return array<string,?string> */
    private function stored(string $publication, string $variant): array
    {
        return $this->connection->fetchAllKeyValue(
            'SELECT locale,title FROM ' . Tables::PUBLICATION_SEARCH_TITLE
            . ' WHERE publication_id=? AND override_id=? ORDER BY locale',
            [$publication, $variant],
        );
    }

    /** Independent authored-target traversal, never a native-index candidate traversal.
     * @param list<string> $publications
     *
     * @return list<string> Publications needing authorized post-rollback repair
     */
    public function differences(array $publications): array
    {
        $different = [];
        foreach (array_chunk($publications, 500) as $batch) {
            array_push($different, ...$this->batchDifferences($batch));
        }

        return $different;
    }

    /** Base-only publications compare independent authored/stored title scalars in one batch.
     * Any authored exception or stored variant retains the complete existing variant traversal.
     *
     * @param list<string> $publications
     *
     * @return list<string>
     */
    private function batchDifferences(array $publications): array
    {
        $expected = $stored = [];
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT publication_id,LOWER(locale) locale,title FROM ' . Tables::PUBLICATION_TEXT
                . ' WHERE publication_id IN (?)',
                [$publications],
                [ArrayParameterType::STRING],
            ) as $row
        ) {
            $expected['p' . $row['publication_id']][(string) $row['locale']] = (string) $row['title'];
        }
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT publication_id,locale,title FROM ' . Tables::PUBLICATION_SEARCH_TITLE
                . ' WHERE publication_id IN (?) AND override_id=0',
                [$publications],
                [ArrayParameterType::STRING],
            ) as $row
        ) {
            $stored['p' . $row['publication_id']][(string) $row['locale']] = $row['title'];
        }
        $variants = array_fill_keys(array_map(static fn(string $id): string => 'p' . $id,
            array_map(
                strval(...),
                $this->connection->fetchFirstColumn(
                    'SELECT p.id FROM ' . Tables::PUBLICATION . ' p WHERE p.id IN (?) AND
            (EXISTS(SELECT 1 FROM ' . Tables::TIME_RULE . ' rule JOIN ' . Tables::OCCURRENCE_OVERRIDE . ' exception_row ON exception_row.rule_id=rule.id WHERE rule.content_id=p.id)
                OR EXISTS(SELECT 1 FROM ' . Tables::PUBLICATION_SEARCH_TITLE
                    . ' document WHERE document.publication_id=p.id AND document.override_id>0))',
                    [$publications],
                    [ArrayParameterType::STRING],
                ),
            )),
            true);
        $different = [];
        foreach ($publications as $publication) {
            $key = 'p' . $publication;
            $wanted = $expected[$key] ?? [];
            $actual = $stored[$key] ?? [];
            ksort($wanted, \SORT_STRING);
            ksort($actual, \SORT_STRING);
            if (isset($variants[$key]) ? $this->different($publication) : $wanted !== $actual) {
                $different[] = $publication;
            }
        }

        return $different;
    }

    private function different(string $publication): bool
    {
        $expectedCount = 0;
        $dirty = false;
        foreach ($this->expected($publication) as [$variant, $titles]) {
            $expectedCount += \count($titles);
            $stored = $this->stored($publication, $variant);
            ksort($titles, \SORT_STRING);
            ksort($stored, \SORT_STRING);
            $dirty = $dirty || $titles !== $stored;
        }

        return $dirty
            || (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM ' . Tables::PUBLICATION_SEARCH_TITLE . ' WHERE publication_id=?',
                [$publication],
            ) !== $expectedCount;
    }
}
