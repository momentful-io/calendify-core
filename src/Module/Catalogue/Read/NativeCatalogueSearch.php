<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Catalogue\Persistence\NativeSearchQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadPredicate;
use Calendify\Core\Shared\Paging\NativeScore;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Doctrine\DBAL\ArrayParameterType;

/** Native relevance with bounded scalar transfer and ordinary continuation. @internal.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class NativeCatalogueSearch
{
    public function __construct(
        private readonly CataloguePresentation $presentation,
        private SignedReadCursor $cursors,
        private bool $mainConsistency,
        private int $totalCap,
        private NativeSearchQueries $nativeSearchQueries,
        private PublicationQueries $publicationQueries,
        private PublisherQueries $publisherQueries,
        private RoleGrants $roleGrants,
    ) {}

    public static function supports(CatalogueQuery $query): bool
    {
        $unsupported = [
            $query->category,
            $query->location,
            $query->dates,
            $query->schedules,
            $query->country,
            $query->attributes,
            $query->personal,
            $query->similarTo,
            $query->timeState,
            $query->publisher,
            $query->context,
            $query->owner,
            $query->mainCollection,
        ];

        return 'relevance' === $query->sort && \in_array($query->kind, CatalogueQuery::KINDS, true) && !$query->featured
            && [] === array_filter($unsupported, static fn(mixed $value): bool => null !== $value);
    }

    /** @param array{string,array{int,string,string,string}}|null $continuation */
    public function read(
        ?AccountAuthority $account,
        CatalogueQuery $query,
        string $context,
        ?array $continuation,
    ): ?CataloguePage {
        if (null !== $account?->client) {
            return null;
        }
        if (null !== $continuation && !hash_equals($continuation[0], $context)) {
            throw new OperationFailed('cursor.context_changed');
        }
        $store = $this->nativeSearchQueries;
        $expression = $store->expression($query);
        $selected = [];
        $total = 0;
        $lowerBound = null !== $continuation;
        $reads = [];
        $offsetApplied = false;
        foreach ($query->kinds() as $kind) {
            $read = 'publisher' === $kind ? $this->publisherPredicate($account) : $this->predicate($account);
            $reads[$kind] = $read;
            $scan = $store->broad($query, $kind);
            if (null === $continuation) {
                $numbered = $this->broadPage($store, $expression, $read, $query, $kind, $scan);
                $numbered ??= $this->numbered($store, $expression, $read, $query, $kind, $scan);
                $offsetApplied = null !== $numbered;
                [$rows, $count, $partial] = $numbered ?? $this->initial(
                    $store,
                    $expression,
                    $read,
                    $query,
                    $kind,
                    $scan,
                );
            } else {
                $rows = $this->select($store, $expression, $read, $query, $continuation[1], $kind, $scan);
                $count = \count($rows);
                $partial = true;
            }
            $total += $count;
            $lowerBound = $lowerBound || $partial;
            array_push($selected, ...$rows);
        }

        return $this->finish($query, $account, $selected, $total, $context, $offsetApplied, $lowerBound, $reads);
    }

    /** @return array{string,array<string,mixed>,array<string,ArrayParameterType>} */
    private function publisherPredicate(?AccountAuthority $account): array
    {
        $grants = null === $account ? null : $this->roleGrants->scopes($account->id, CoreAction::PublisherReadPrivate->value);

        return NativeSearchQueries::publisherScope($grants);
    }

    /** @return array{string,array<string,mixed>,array<string,ArrayParameterType>} */
    private function predicate(?AccountAuthority $account): array
    {
        if (null !== $account) {
            return PublicationReadPredicate::forAccount(
                $account,
                $this->roleGrants->scopes($account->id, CoreAction::PublicationReadPrivate->value),
                $this->mainConsistency,
            );
        }

        return PublicationReadPredicate::anonymous($this->mainConsistency);
    }

    /** The broad route collapses one native prefix before transfer. A sparse prefix
     * reuses ordinary refill; selective and continuation queries keep their indexed route.
     *
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     *
     * @return array{list<array<string,mixed>>,int,bool}|null
     */
    private function broadPage(
        NativeSearchQueries $store,
        string $expression,
        array $read,
        CatalogueQuery $query,
        string $kind,
        bool $scan,
    ): ?array {
        if (!$scan || 'publication' !== $kind || 1 !== \count($query->kinds())) {
            return null;
        }
        $skip = (($query->page ?? 1) - 1) * $query->pageSize;
        $limit = max(NativeSearchQueries::PREFIX_SIZE, 4 * ($skip + $query->pageSize + 1));
        $rows = $store->rankedPrefix($query, $expression, $read, $limit, $skip);
        if ([] === $rows || (int) $rows[0]['raw_n'] >= $limit && \count($rows) <= $query->pageSize) {
            return null;
        }
        foreach ($rows as &$row) {
            $row['position'] = NativeSearchRank::position($row, $row);
        }

        return [$rows, (int) $rows[0]['admitted_n'], (int) $rows[0]['raw_n'] >= $limit];
    }

    /** Single-kind numbered pages skip admitted identities in SQL instead of transferring their whole prefix.
     * Sparse prefixes reuse the ordinary page refill path.
     *
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     *
     * @return array{list<array<string,mixed>>,int,bool}|null
     */
    private function numbered(
        NativeSearchQueries $store,
        string $expression,
        array $read,
        CatalogueQuery $query,
        string $kind,
        bool $scan,
    ): ?array {
        if (($query->page ?? 1) <= 1 || 1 !== \count($query->kinds())) {
            return null;
        }
        $skip = ($query->page - 1) * $query->pageSize;
        $needed = $skip + $query->pageSize + 1;
        $limit = max(NativeSearchQueries::PREFIX_SIZE, 4 * $needed);
        $batch = $store->prefix(
            $query,
            $expression,
            null,
            $kind,
            $scan,
            $read,
            $this->initialScope($query, $kind, $read),
            [],
            $needed,
            $limit,
            $skip,
        );
        if ([] === $batch) {
            return [[], 0, false];
        }
        $count = (int) $batch[0]['admitted_count'];
        if (!$this->numberedReady($batch[0], $limit, $needed)) {
            return null;
        }
        $selected = [];
        foreach ($batch as $candidate) {
            if ((bool) $candidate['admitted'] && (int) $candidate['native_rank'] > $skip) {
                $row = [
                    'id' => (string) $candidate['publication_id'],
                    'public_uuid' => $candidate['public_uuid'],
                    'kind' => $candidate['kind'],
                ];
                $row['position'] = NativeSearchRank::position($candidate, $row);
                $selected[] = $row;
            }
        }

        return [$selected, $count, (int) $batch[0]['raw_documents'] >= $limit];
    }

    /** @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     * @return array{string,array<string,mixed>,array<string,ArrayParameterType>}|null
     */
    private function initialScope(CatalogueQuery $query, string $kind, array $read): ?array
    {
        return 'publisher' !== $kind && ('collection' === $query->kind || null !== $query->type) ? $read : null;
    }

    /** A bounded prefix needs only the requested page; counts never extend the search work.
     * @param array<string,mixed> $diagnostic
     */
    private function numberedReady(array $diagnostic, int $limit, int $needed): bool
    {
        $count = (int) $diagnostic['admitted_count'];

        return (int) $diagnostic['raw_documents'] < $limit || $count >= $needed;
    }

    /** @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     * @return array{list<array<string,mixed>>,int,bool}
     */
    private function initial(
        NativeSearchQueries $store,
        string $expression,
        array $read,
        CatalogueQuery $query,
        string $kind,
        bool $scan,
    ): array {
        $offset = null === $query->page ? 0 : ($query->page - 1) * $query->pageSize;
        $needed = $offset + $query->pageSize + 1;
        // A numbered deep page must not repeat the whole native ranking for each 4096-row prefix.
        // This is an adaptive physical batch; exhaustion/refill and result semantics remain complete.
        $limit = max(NativeSearchQueries::PREFIX_SIZE, 4 * $needed);
        $selected = $seen = [];
        $total = 0;
        $after = null;
        $scope = $this->initialScope($query, $kind, $read);
        do {
            $batch = $store->prefix(
                $query,
                $expression,
                $after,
                $kind,
                $scan,
                $read,
                $scope,
                array_map(strval(...), array_keys($seen)),
                $needed,
                $limit,
            );
            if ([] === $batch) {
                break;
            }
            $diagnostic = $batch[0];
            $total += (int) $diagnostic['admitted_count'];
            foreach ($batch as $candidate) {
                if (!(bool) $candidate['admitted']) {
                    continue;
                }
                $seen[(string) $candidate['publication_id']] = true;
                if (\count($selected) < $needed) {
                    $row = [
                        'id' => (string) $candidate['publication_id'],
                        'public_uuid' => $candidate['public_uuid'],
                        'kind' => $candidate['kind'],
                    ];
                    $row['position'] = NativeSearchRank::position($candidate, $row);
                    $selected[] = $row;
                }
            }
            $after = [
                'score' => sprintf('%.17g', (float) $diagnostic['last_score']),
                'uuid' => (string) $diagnostic['last_uuid'],
            ];
            $scope = $this->refillScope(
                $scope,
                $kind,
                $read,
                (int) $diagnostic['admitted_count'],
                (int) $diagnostic['raw_documents'],
            );
        } while ($limit === (int) $diagnostic['raw_documents'] && \count($selected) < $needed);

        return [$selected, $total, isset($diagnostic) && (int) $diagnostic['raw_documents'] >= $limit];
    }

    /** @param array{string,array<string,mixed>,array<string,ArrayParameterType>}|null $scope
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     *
     * @return array{string,array<string,mixed>,array<string,ArrayParameterType>}|null
     */
    private function refillScope(?array $scope, string $kind, array $read, int $admitted, int $batch): ?array
    {
        return null === $scope && 'publisher' !== $kind && 8 * $admitted < $batch ? $read : $scope;
    }

    /** @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     * @param array{int,string,string,string}|null $frontier
     *
     * @return list<array<string,mixed>>
     */
    private function select(
        NativeSearchQueries $store,
        string $expression,
        array $read,
        CatalogueQuery $query,
        ?array $frontier,
        string $kind,
        bool $scan,
    ): array {
        $offset = null === $query->page ? 0 : ($query->page - 1) * $query->pageSize;
        $needed = $offset + $query->pageSize + 1;
        $selected = [];
        $after = $this->frontier($frontier);
        $scope = $this->initialScope($query, $kind, $read);
        $tie = $this->tiedFrontier($scan, $kind, $scope, $after);
        do {
            $wasTie = $tie;
            $batch = $store->candidates($query, $expression, $after, $kind, $scan, $scope, sameScore: $tie);
            $tie = false;
            $ids = array_values(array_unique(array_map(strval(...), array_column($batch, 'publication_id'))));
            $ranks = $store->bestRanks($batch, $expression, 'publisher' === $kind, collapsed: $wasTie);
            $admitted = array_column($store->admitted($query, $ids, $read, $kind), null, 'id');
            $scope = $this->refillScope($scope, $kind, $read, \count($admitted), \count($batch));
            $seen = [];
            foreach ($batch as $candidate) {
                $after = [
                    'score' => sprintf('%.17g', (float) $candidate['score']),
                    'uuid' => (string) $candidate['public_uuid'],
                ];
                $id = (string) $candidate['publication_id'];
                if (!$this->best($id, (float) $candidate['score'], $seen, $admitted, $ranks)) {
                    continue;
                }
                $seen[$id] = true;
                $row = $admitted[$id];
                $row['position'] = NativeSearchRank::position($ranks[$id], $row);
                if (null !== $frontier && self::compare($row['position'], $frontier) <= 0) {
                    continue;
                }
                $selected[] = $row;
                if (\count($selected) >= $needed) {
                    break 2;
                }
            }
        } while ($wasTie || NativeSearchQueries::BATCH_SIZE === \count($batch));

        return $selected;
    }

    /** @param array{int,string,string,string}|null $frontier
     * @return array{score:string,uuid:string,inclusive:bool}|null
     */
    private function frontier(?array $frontier): ?array
    {
        if (null === $frontier) {
            return null;
        }
        $score = NativeScore::value($frontier[1]);

        return [
            'score' => sprintf('%.17g', $score),
            'uuid' => Identity::fromString($frontier[2])->bytes(),
            'inclusive' => true,
        ];
    }

    /** @param array{string,array<string,mixed>,array<string,ArrayParameterType>}|null $scope
     * @param array{score:string,uuid:string,inclusive?:bool}|null $after
     */
    private function tiedFrontier(bool $scan, string $kind, ?array $scope, ?array $after): bool
    {
        return $scan && 'publication' === $kind && null === $scope && null !== $after;
    }

    /** @param array<string,true> $seen
     * @param array<string,array<string,mixed>> $admitted
     * @param array<string,array<string,mixed>> $ranks
     */
    private function best(string $id, float $score, array $seen, array $admitted, array $ranks): bool
    {
        return !isset($seen[$id]) && isset($admitted[$id], $ranks[$id]) && $score === (float) $ranks[$id]['score'];
    }

    /** @param array{int,string,string,string} $left
     * @param array{int,string,string,string} $right
     */
    private static function compare(array $left, array $right): int
    {
        return (($right[0] <=> $left[0] ?: strcmp($right[1], $left[1])) ?: strcmp($left[2], $right[2]))
            ?: strcmp(
                $left[3],
                $right[3],
            );
    }

    /** @param list<array<string,mixed>> $selected
     * @param array<string,array{string,array<string,mixed>,array<string,ArrayParameterType>}> $reads
     */
    private function finish(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        array $selected,
        int $total,
        string $context,
        bool $offsetApplied,
        bool $lowerBound,
        array $reads,
    ): CataloguePage {
        usort(
            $selected,
            static fn(array $left, array $right): int => self::compare($left['position'], $right['position']),
        );
        $offset = $offsetApplied || null === $query->page ? 0 : ($query->page - 1) * $query->pageSize;
        $more = \count($selected) > $offset + $query->pageSize;
        $selected = \array_slice($selected, $offset, $query->pageSize);
        $last = end($selected);
        $next = $more && false !== $last ? $this->cursors->issueCatalogue($context, $last['position']) : null;

        return new CataloguePage(
            $this->presentation->hydrate(
                $this->pageMetadata($selected, null !== $account, $reads),
                $query->locale,
                $account,
            ),
            min($total, $this->totalCap),
            $next,
            $query->locale,
            $lowerBound || $total > $this->totalCap,
            $query->page,
            $this->totalCap,
        );
    }

    /** @param list<array<string,mixed>> $selected
     * @param array<string,array{string,array<string,mixed>,array<string,ArrayParameterType>}> $reads
     *
     * @return list<array<string,mixed>>
     */
    private function pageMetadata(array $selected, bool $registered, array $reads): array
    {
        $public = array_values(array_filter($selected, static fn(array $row): bool => 'publisher' !== $row['kind']));
        $rows = $this->publicationQueries->readMetadata(
            array_column($public, 'public_uuid'),
            $this->mainConsistency,
            $registered,
            $reads['publication'] ?? null,
        );
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['kind'] . ':' . $row['id']] = $row;
        }
        $publishers = array_column(array_filter($selected, static fn(array $row): bool => 'publisher' === $row['kind']),
            'id');
        foreach (
            [] === $publishers
                ? []
                : $this->publisherQueries->pagePublishers(
                    $publishers,
                    $reads['publisher'] ?? null,
                ) as $row
        ) {
            $byKey['publisher:' . $row['id']] = $row;
        }
        $result = [];
        foreach ($selected as $row) {
            if (isset($byKey[$row['kind'] . ':' . $row['id']])) {
                $result[] = $byKey[$row['kind'] . ':' . $row['id']] + $row;
            }
        }

        return $result;
    }
}
