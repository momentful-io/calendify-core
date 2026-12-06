<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Text\PublicationTexts;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class TextQueries
{
    public function __construct(private Connection $connection) {}

    /**
     * @param list<array<string, mixed>> $publications Distinct authorized owners, at most 500
     *
     * @return array<string, array<string, array<string, mixed>>> Owner → locale → fields
     */
    public function load(array $publications, string $locale): array
    {
        return $this->read($publications, $locale, ['title', 'summary', 'body']);
    }

    /** @param list<array<string,mixed>> $publications
     * @param list<string> $fields Private fixed column choices, never query input
     *
     * @return array<string,array<string,array<string,mixed>>>
     */
    private function read(array $publications, string $locale, array $fields): array
    {
        [$where, $parameters] = $this->predicate($publications, $locale);
        [$admitted, $authorization] = PublicationReadRows::admitted($publications);
        $suffix = (' FROM ' . Tables::PUBLICATION_TEXT . ' JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=publication_id WHERE (') . $where . ') AND ' . $admitted
            . ' ORDER BY publication_id,locale ' . ReaderConnection::shareLock($this->connection) . '';
        array_push($parameters, ...$authorization);
        $texts = [];
        foreach (
            $this->connection->fetchAllAssociative(
                'SELECT publication_id,locale,' . implode(',', $fields) . $suffix,
                $parameters,
            ) as $text
        ) {
            $texts['p' . $text['publication_id']][strtolower((string) $text['locale'])] = $text;
        }

        return $texts;
    }

    /**
     * @param list<array<string, mixed>> $publications
     *
     * @return array{string, list<string>}
     */
    public function predicate(array $publications, string $locale): array
    {
        if ([] === $publications || \count($publications) > 500) {
            throw new LogicException('reader.invalid_hydration_batch');
        }
        $groups = [];
        foreach ($publications as $row) {
            $chain = (new PublicationTexts())->chain($locale, (string) $row['default_locale']);
            $key = implode("\0", $chain);
            $groups[$key]['ids'][] = (string) $row['id'];
            $groups[$key]['locales'] = $chain;
        }
        $clauses = $parameters = [];
        foreach ($groups as $group) {
            $clauses[] = '(publication_id IN (' . implode(',', array_fill(0, \count($group['ids']), '?'))
                . ') AND locale IN (' . implode(',', array_fill(0, \count($group['locales']), '?')) . '))';
            array_push($parameters, ...$group['ids'], ...$group['locales']);
        }

        return [implode(' OR ', $clauses), $parameters];
    }

    /** @param list<array<string,mixed>> $publications Admitted candidate owners only
     * @return array<string,array<string,array<string,mixed>>>
     */
    public function titles(array $publications, string $locale): array
    {
        return $this->read($publications, $locale, ['title']);
    }

    /** @param list<array<string,mixed>> $publications Already admitted export owners
     * @return array<string,array<string,array<string,mixed>>>
     */
    public function summaries(array $publications, string $locale): array
    {
        return $this->read($publications, $locale, ['title', 'summary']);
    }

    /** @param list<TemporalOccurrence> $occurrences
     * @param list<array<string,mixed>> $publications Admitted owner metadata
     *
     * @return array{array<string,list<string>>,string,list<mixed>,list<ParameterType|ArrayParameterType>}
     */
    public function prepareOverrides(array $occurrences, array $publications): array
    {
        $clauses = [];
        $parameters = [];
        $types = [];
        $targets = [];
        $series = [];
        $owners = [];
        foreach ($occurrences as $occurrence) {
            $target = $occurrence->target;
            $owners[$target->publication->bytes()] = true;
            if (null === $target->series || null === $target->originalKey) {
                throw new LogicException('reader.occurrence_target_required');
            }
            $series[bin2hex($target->series->bytes())] = $target->series->bytes();
            $key = bin2hex($target->series->bytes()) . ':' . $target->originalKey;
            $targets[$key][] = bin2hex($target->digest());
            if (1 !== \count($targets[$key])) {
                continue;
            }
            $clauses[] = '(r.public_uuid=? AND v.original_key=?)';
            array_push($parameters, $target->series->bytes(), $target->originalKey);
            array_push($types, ParameterType::BINARY, ParameterType::STRING);
        }
        $series = array_values($series);
        array_unshift($parameters, $series);
        array_unshift($types, ArrayParameterType::BINARY);
        $publications = array_values(
            array_filter($publications, static fn(array $row): bool => isset($owners[(string) $row['public_uuid']])),
        );
        [$admitted, $authorization] = PublicationReadRows::admitted($publications);
        array_push($parameters, ...$authorization);
        array_push($types, ...array_fill(0, \count($authorization), ParameterType::STRING));
        $suffix = (' FROM ' . Tables::TIME_RULE . ' r FORCE INDEX (uq_public_uuid) JOIN ' . Tables::OCCURRENCE_OVERRIDE
                . ' v ON v.rule_id=r.id JOIN ' . Tables::PUBLICATION . ' p ON p.id=r.content_id
            WHERE r.public_uuid IN (?) AND (') . implode(' OR ', $clauses) . ') AND ' . $admitted
            . ' ORDER BY r.id,v.original_key ' . ReaderConnection::shareLock($this->connection) . '';

        return [$targets, $suffix, $parameters, $types];
    }

    /**
     * @param list<mixed> $parameters
     * @param list<ParameterType|ArrayParameterType> $types
     *
     * @return list<array<string,mixed>>
     */
    public function overrideRows(string $suffix, array $parameters, array $types, bool $includeBody = true): array
    {
        $patch = $includeBody ? 'v.patch' : $this->summaryPatch();

        return $this->connection->fetchAllAssociative(
            'SELECT r.public_uuid,v.original_key,' . $patch . ' patch' . $suffix,
            $parameters,
            $types,
        );
    }

    /** Closed occurrence-patch schema: retain every locale/null/empty field except unused bodies. */
    private function summaryPatch(): string
    {
        return "CASE WHEN JSON_CONTAINS_PATH(v.patch,'one','$.data.texts') THEN JSON_SET(v.patch,'$.data.texts',
            COALESCE((SELECT JSON_OBJECTAGG(patch_locales.locale,JSON_REMOVE(JSON_EXTRACT(v.patch,
                CONCAT('$.data.texts.',JSON_QUOTE(patch_locales.locale))),'$.body'))
                FROM JSON_TABLE(JSON_KEYS(v.patch,'$.data.texts'),'\$[*]' COLUMNS(locale VARCHAR(35) PATH '\$')) patch_locales),JSON_OBJECT()))
            ELSE v.patch END";
    }
}
