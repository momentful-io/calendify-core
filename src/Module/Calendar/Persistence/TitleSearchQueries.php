<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentsUnavailable;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Text\PublicationTexts;
use Doctrine\DBAL\Connection;

/** One native title index for base and effective explicit occurrence replacements. @internal */
final readonly class TitleSearchQueries
{
    public function __construct(
        private Connection $connection,
        private ReadPolicy $readPolicy,
        private TextQueries $textQueries,
        private TitleDocumentQueries $titleDocumentQueries,
        private ?ReadPolicy $policies = null,
    ) {}

    /** @param list<string> $publications
     * @return array<string,float>
     */
    public function publications(array $publications, string $query): array
    {
        $this->assure($publications);
        $scores = $this->scores(
            array_fill_keys(array_map(static fn(string $publication): string => $publication . ':0', $publications),
                true),
            $query,
        );
        $result = [];
        foreach ($publications as $publication) {
            $result['p' . $publication] = $scores[$publication . ':0'] ?? 0.;
        }

        return $result;
    }

    /** Automatic readiness uses authored targets, before any native match can exclude a missing document.
     * @param list<string> $publications
     */
    private function assure(array $publications): void
    {
        $policy = $this->policies ?? $this->readPolicy;
        if (!$policy->checks->source()) {
            return;
        }
        $different = $this->titleDocumentQueries->differences($publications);
        if ([] !== $different) {
            throw new SearchDocumentsUnavailable($different, titlesOnly: true);
        }
    }

    /** @param array<string,true> $targets Publication:variant keys, not a cartesian product
     *
     * @return array<string,float>
     */
    private function scores(array $targets, string $query): array
    {
        $scores = [];
        foreach (array_chunk(array_keys($targets), 4096) as $batch) {
            $parameters = [PublicationTexts::nativeQuery($query)];
            foreach ($batch as $target) {
                array_push($parameters, ...explode(':', $target, 2));
            }
            $rows = $this->connection
                ->executeQuery(
                    ('SELECT publication_id,override_id,MAX(MATCH(title) AGAINST(? IN BOOLEAN MODE)) score
                FROM ' . Tables::PUBLICATION_SEARCH_TITLE . ' WHERE (publication_id,override_id) IN (') . implode(
                        ',',
                        array_fill(0, \count($batch), '(?,?)'),
                    ) . ') GROUP BY publication_id,override_id',
                    $parameters,
                )->iterateAssociative();
            foreach ($rows as $row) {
                $scores[$row['publication_id'] . ':' . $row['override_id']] = (float) $row['score'];
            }
        }

        return $scores;
    }

    /** @param list<TemporalOccurrence> $items
     * @param array<string,array<string,mixed>> $owners Public UUID bytes to admitted metadata
     *
     * @return array<string,float> Logical target digest to the best native translation score
     */
    public function occurrences(array $items, array $owners, string $query): array
    {
        $publications = array_values(
            array_unique(
                array_map(
                    static fn(TemporalOccurrence $item,
                    ): string => (string) $owners[$item->target->publication->bytes()]['id'],
                    $items,
                ),
            ),
        );
        $this->assure($publications);
        $byTarget = $this->variants($items, array_values($owners));
        $targets = [];
        foreach ($publications as $publication) {
            $targets[$publication . ':0'] = true;
        }
        foreach ($items as $item) {
            $publication = (string) $owners[$item->target->publication->bytes()]['id'];
            $variant = $byTarget[bin2hex($item->target->digest())] ?? '0';
            $targets[$publication . ':' . $variant] = true;
        }
        $scores = $this->scores($targets, $query);
        $result = [];
        foreach ($items as $item) {
            $publication = (string) $owners[$item->target->publication->bytes()]['id'];
            $digest = bin2hex($item->target->digest());
            $variant = $byTarget[$digest] ?? '0';
            // An explicit empty/null title variant scores zero and replaces the base.
            $result[$digest] = $scores[$publication . ':' . $variant] ?? $scores[$publication . ':0'] ?? 0.;
        }

        return $result;
    }

    /** @param list<TemporalOccurrence> $items
     * @param list<array<string,mixed>> $publications Admitted owners
     *
     * @return array<string,string>
     */
    private function variants(array $items, array $publications): array
    {
        $byTarget = [];
        foreach (array_chunk($items, 100) as $batch) {
            [$targets, $suffix, $parameters, $types] = $this->textQueries->prepareOverrides($batch, $publications);
            foreach (
                $this->connection->fetchAllAssociative(
                    'SELECT r.public_uuid,v.original_key,v.id' . $suffix,
                    $parameters,
                    $types,
                ) as $variant
            ) {
                foreach (
                    $targets[bin2hex((string) $variant['public_uuid']) . ':' . $variant['original_key']]
                    ?? [] as $digest
                ) {
                    $byTarget[$digest] = (string) $variant['id'];
                }
            }
        }

        return $byTarget;
    }
}
