<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Catalogue\Persistence\CatalogueQueries;
use Calendify\Core\Module\Catalogue\Persistence\OwnedEntryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadPredicate;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/** SQL selects owned fixed/undated identities before page-only current admission and hydration. @internal * The indexed read path uses the shared permission, ordering, identity, hydration and cursor types directly.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class OwnedEntryCatalogue
{
    public function __construct(
        private readonly CataloguePresentation $presentation,
        private Connection $connection,
        private SignedReadCursor $cursors,
        private bool $mainConsistency,
        private int $totalCap,
        private RoleGrants $roleGrants,
        private PublicationQueries $publicationQueries,
        private PublicationAccess $publicationAccess,
    ) {}

    /** Indicate whether the query uses the retained flat owned-entry capability. */
    public static function supports(CatalogueQuery $query): bool
    {
        $unsupported = [
            $query->category,
            $query->location,
            $query->country,
            $query->attributes,
            $query->schedules,
            $query->similarTo,
            $query->timeState,
            $query->context,
            $query->owner,
        ];

        return 'owned' === $query->personal && 'content' === $query->kind && 'date' === $query->sort
            && !$query->featured
            && [] === array_filter($unsupported, static fn(mixed $value): bool => null !== $value);
    }

    /** Return a flat page or leave canonical definitions to the general reader.
     * @param array{string,array{int,string,string,string}}|null $continuation
     */
    public function read(
        AccountAuthority $account,
        CatalogueQuery $query,
        CatalogueQueries $selection,
        ?array $continuation,
    ): ?CataloguePage {
        $grants = $this->roleGrants->scopes($account->id, CoreAction::PublicationReadPrivate->value);
        $store = new OwnedEntryQueries(
            $this->connection,
            $selection->ownedEntrySelection($query),
            PublicationReadPredicate::forAccount($account, $grants, $this->mainConsistency),
        );
        if ($store->hasComplexTime()) {
            return null;
        }
        $context = hash(
            'sha256',
            json_encode(['owned-entry/1', (string) $account->uuid, $query->context()], JSON_THROW_ON_ERROR),
        );
        if (null !== $continuation && !hash_equals($continuation[0], $context)) {
            throw new OperationFailed('cursor.context_changed');
        }
        $after = $this->after($continuation);
        $offset = null === $query->page ? 0 : ($query->page - 1) * $query->pageSize;
        $rows = $this->orderedRows($store, $query, $after, $offset + $query->pageSize + 1);
        $more = count($rows) > $offset + $query->pageSize;
        $rows = array_slice($rows, $offset, $query->pageSize);
        $last = end($rows);
        $next = $more && false !== $last ? $this->cursors->issueCatalogue($context, $last['position']) : null;
        $total = $store->total($this->totalCap, $query->dates);
        $rows = $this->currentRows($rows, $account);

        return new CataloguePage(
            $this->presentation->hydrate($rows, $query->locale, $account),
            min($total, $this->totalCap),
            $next,
            $query->locale,
            $total > $this->totalCap,
            $query->page,
            $this->totalCap,
        );
    }

    /** Decode the continuation shape before any indexed selection.
     * @param array{string,array{int,string,string,string}}|null $continuation
     *
     * @return array{int,string,string,string}|null
     */
    private function after(?array $continuation): ?array
    {
        $after = $continuation[1] ?? null;
        if (null !== $after
            && (!in_array($after[0], [0, 1], true) || 'content' !== $after[3]
                || 1 === $after[0]
                && !str_contains($after[1], '|')
                || 0 === $after[0] && str_contains($after[1], '|'))) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }

        return $after;
    }

    /** Select the requested rows in the same viewer order used by continuation tokens.
     * @param array{int,string,string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    private function orderedRows(OwnedEntryQueries $store, CatalogueQuery $query, ?array $after, int $limit): array
    {
        $zone = (new LocalTimeResolver())->timezone($query->timezone);
        $order = new ViewerOrder($zone);
        $rows = [];
        $shapes = null !== $after && 0 === $after[0] ? ['unknown'] : ['date', 'zoned', 'unknown'];
        foreach ($shapes as $shape) {
            if ('unknown' === $shape && count($rows) >= $limit) {
                break;
            }
            $seek = null === $after ? null : $this->seek($after, $shape, $zone);
            foreach ($store->page($shape, $limit, $seek, $query->dates) as $row) {
                $time = 'unknown' === $shape ? null : OccurrenceTime::fromColumns($row);
                $row['date_time'] = $time;
                $row['position'] = $this->position($row, $time, $order);
                $rows[] = $row;
            }
        }
        usort($rows, static fn(array $left, array $right): int => self::compare($left['position'], $right['position']));

        return $rows;
    }

    /** @param array{int,string,string,string} $position
     * @return array{value:string,tie:int,uuid:string}|null
     */
    private function seek(array $position, string $shape, DateTimeZone $zone): ?array
    {
        if ('unknown' === $shape) {
            return 1 === $position[0]
                ? null
                : [
                    'value' => $position[1],
                    'tie' => 0,
                    'uuid' => Identity::fromString($position[2])->bytes(),
                ];
        }
        [$stamp, $civil] = explode('|', $position[1]);
        $instant = new DateTimeImmutable($stamp, new DateTimeZone('UTC'));
        if ('zoned' === $shape) {
            $tie = strcmp($instant->setTimezone($zone)->format('Y-m-d'), $civil) <=> 0;

            return ['value' => $stamp, 'tie' => $tie, 'uuid' => Identity::fromString($position[2])->bytes()];
        }
        $midnight = (new LocalTimeResolver())->startOfDate(CivilDate::fromString($civil), $zone);
        $tie = $midnight <=> $instant;

        return ['value' => $civil, 'tie' => $tie, 'uuid' => Identity::fromString($position[2])->bytes()];
    }

    /** Build a stable viewer-order key for one selected row.
     * @param array<string,mixed> $row
     *
     * @return array{int,string,string,string}
     */
    private function position(array $row, ?OccurrenceTime $time, ViewerOrder $order): array
    {
        $key = null === $time ? null : $order->key($time);

        return [
            null === $key ? 0 : 1,
            null === $key
                ? (string) $row['created_at']
                : sprintf(
                    '%s.%06d|%s',
                    gmdate('Y-m-d H:i:s', $key[0]),
                    $key[1],
                    $key[2],
                ),
            (string) Identity::fromBytes((string) $row['public_uuid']),
            'content',
        ];
    }

    /** @param array{int,string,string,string} $left
     * @param array{int,string,string,string} $right
     */
    private static function compare(array $left, array $right): int
    {
        return ($right[0] <=> $left[0] ?: (1 === $left[0] ? strcmp($left[1], $right[1]) : strcmp($right[1], $left[1])))
            ?: strcmp($left[2], $right[2]);
    }

    /** Recheck only the selected page against current authority and versions.
     * @param list<array<string,mixed>> $rows
     *
     * @return list<array<string,mixed>>
     */
    private function currentRows(array $rows, AccountAuthority $account): array
    {
        $metadata = $this->publicationQueries->readMetadata(
            array_column($rows, 'public_uuid'),
            $this->mainConsistency,
            true,
        );
        $byId = [];
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $access = $this->publicationAccess;
        foreach ($metadata as $row) {
            if (!$access->readable($row, $account, $scope)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            $byId[(string) $row['id']] = $row;
        }
        foreach ($rows as &$row) {
            $current = $byId[(string) $row['id']] ?? throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
            if ((string) $current['version'] !== (string) $row['version']) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            $row = $current + $row;
        }
        unset($row);

        return $rows;
    }
}
