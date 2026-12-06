<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Module\Calendar\Persistence\TitleSearchQueries;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Paging\NativeScore;
use LogicException;

/** Current authorized title selection/rank before paging; no stored counters, bodies or account identities.
 * @phpstan-type RankMetadata array{array<string,array<string,mixed>>,array<string,int|string>,array<string,float>}
 *
 * @internal
 */
final class CalendarRanking
{
    public function __construct(
        private readonly OperationAvailability $operationAvailability,
        private readonly ReadPolicy $readPolicy,
        private readonly SelectionQueries $selectionQueries,
        private readonly TextQueries $textQueries,
        private readonly TitleDocumentQueries $titleDocumentQueries,
    ) {}

    /** @param list<TemporalOccurrence> $items Complete current filtered finite-window candidates
     * @return array{list<TemporalOccurrence>,array<string,int|string>} Selected candidates and logical digest ranks
     */
    public function apply(
        CalendarReadSnapshot $snapshot,
        array $items,
        OccurrenceQuery $query,
        ViewerWindow $window,
    ): array {
        if ('' !== $query->text) {
            $this->operationAvailability->require('content.search');
        }
        if ('' === $query->text && 'popular' !== $query->sort) {
            return [$items, []];
        }
        if (null !== $snapshot->selectedPage) {
            throw new LogicException('reader.ranking_requires_complete_candidates');
        }
        $candidates = [];
        foreach ($items as $item) {
            if ($window->contains($item->time)) {
                $candidates[] = $item;
            }
        }
        if ([] === $candidates) {
            return [[], []];
        }
        $metadata = $this->metadata($snapshot, $candidates, $query);
        $selected = $ranks = [];
        foreach (array_chunk($candidates, 100) as $batch) {
            [$matched, $batchRanks] = $this->batch($snapshot, $batch, $query, $metadata);
            array_push($selected, ...$matched);
            $ranks += $batchRanks;
        }

        return [$selected, $ranks];
    }

    /** @param list<TemporalOccurrence> $items
     * @return RankMetadata
     */
    private function metadata(CalendarReadSnapshot $snapshot, array $items, OccurrenceQuery $query): array
    {
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$item->target->publication->bytes()] = $item->target->publication;
        }
        $owners = $popularity = [];
        foreach (array_chunk($wanted, 100, true) as $batch) {
            $rows = [];
            foreach ($batch as $uuid => $id) {
                $rows[] = $owners[$uuid] = $snapshot->context->metadataKey($id);
            }
            if ('popular' === $query->sort) {
                $popularity += $this->selectionQueries->popularity(
                    array_map(static fn(array $row): string => (string) $row['id'], $rows),
                );
            }
        }

        // Native initialization belongs to the complete admitted selection, not every 100-row loop.
        $hits = '' === $query->text
            ? []
            : (new TitleSearchQueries(
                connection: $snapshot->connection,
                readPolicy: $this->readPolicy,
                textQueries: $this->textQueries,
                titleDocumentQueries: $this->titleDocumentQueries,
                policies: $snapshot->context->policies,
            ))->occurrences($items, $owners, $query->text);

        return [$owners, $popularity, $hits];
    }

    /** @param list<TemporalOccurrence> $batch At most 100 current candidates for bounded text overlays
     * @param RankMetadata $metadata
     *
     * @return array{list<TemporalOccurrence>,array<string,int|string>}
     */
    private function batch(CalendarReadSnapshot $snapshot, array $batch, OccurrenceQuery $query, array $metadata): array
    {
        [$owners, $popularity, $hits] = $metadata;
        $selected = $ranks = [];
        foreach ($batch as $item) {
            $owner = $owners[$item->target->publication->bytes()];
            $digest = bin2hex($item->target->digest());
            $score = $hits[$digest] ?? 0.;
            if ('' !== $query->text && $score <= 0) {
                continue;
            }
            $rank = match ($query->sort) {
                'popular' => $popularity['p' . $owner['id']] ?? 0,
                'relevance' => NativeScore::key($score),
                default => 0,
            };
            $snapshot->context->append('native-occurrence-rank/2', [$digest, $rank]);
            $selected[] = $item;
            $ranks[$digest] = $rank;
        }

        return [$selected, $ranks];
    }
}
