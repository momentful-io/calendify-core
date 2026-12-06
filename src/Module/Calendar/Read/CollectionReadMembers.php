<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Fixed\RelativeMembershipCandidates;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\CollectionMemberQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * One bounded keyset over the current distinct personal roots, reused by the common graph walker.
 * This is request-local source metadata, never a persisted caller cache or authority verdict.
 *
 * @internal
 */
final class CollectionReadMembers
{
    /** @var array<string,list<array<string,mixed>>> */
    private array $roots = [];

    /** @param list<string> $deferred */
    public function __construct(
        private readonly Connection $connection,
        private readonly PublicationAccess $publicationAccess,
        private readonly CalendarMemberships $calendarMembershipsForCompact,
        private readonly array $deferred = [],
        private readonly ?RelativeMembershipCandidates $relative = null,
        private readonly ?ReadWindow $fixedWindow = null,
        private readonly string $fixedDateMode = 'overlap',
    ) {}

    /** Preload currently readable nested branches in batches rather than one SQL call per root.
     * The ordinary walker still checks every path/cycle/offset and records its own context.
     * Unreadable branches are never expanded and no authorization verdict is persisted.
     * Bounded fallback primes one branch level (at most 500 rows); the walker reads the rest.
     */
    public function expand(?AccountAuthority $account, PublicationReadScope $scope, bool $bounded = false): void
    {
        $pending = $this->children(array_keys($this->roots));
        $access = $this->publicationAccess;
        while ([] !== $pending) {
            $ids = [];
            foreach (array_chunk($pending, 500) as $batch) {
                foreach ($access->readableBatch($batch, $account, $scope) as $row) {
                    $ids[] = (string) $row['id'];
                }
            }
            if ($bounded) {
                $this->prime($ids);

                return;
            }
            $this->load($ids);
            $pending = $this->children(array_map(static fn(string $id): string => 'p' . $id, $ids));
        }
    }

    /** @param list<string> $keys
     * @return list<array<string,mixed>>
     */
    private function children(array $keys): array
    {
        $pending = [];
        foreach ($keys as $key) {
            foreach ($this->roots[$key] as $row) {
                if ('collection' === $row['kind'] && !isset($this->roots['p' . $row['id']])) {
                    $pending['p' . $row['id']] = $row;
                }
            }
        }

        return array_values($pending);
    }

    /** Share one bounded first fetch across roots. A truncated last root and every later root
     * retain ordinary keyset traversal; only completely fetched roots enter this request-local set.
     *
     * @param list<string> $roots Already authorized current collection keys
     */
    public function prime(array $roots): void
    {
        if ([] === $roots) {
            return;
        }
        $rows = $this->fetch($roots, null);
        $last = 500 === \count($rows) ? (string) $rows[499]['membership_parent'] : null;
        foreach ($roots as $root) {
            if (null === $last
                || strcmp(str_pad($root, 20, '0', STR_PAD_LEFT), str_pad($last, 20, '0', STR_PAD_LEFT)) < 0) {
                $this->roots['p' . $root] = [];
            }
        }
        foreach ($rows as $row) {
            $key = 'p' . $row['membership_parent'];
            if (isset($this->roots[$key])) {
                $this->roots[$key][] = $row;
            }
        }
    }

    /**
     * @param list<string> $roots
     * @param array{string,int,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    private function fetch(array $roots, ?array $after): array
    {
        return (new CollectionMemberQueries(
            $this->connection,
            $this->deferred,
            $this->relative?->query(),
            $this->fixedWindow,
            $this->fixedDateMode,
        ))->fetch($roots, $after);
    }

    /** @param list<string> $roots Already authorized, current collection keys. */
    public function load(array $roots): void
    {
        foreach ($roots as $root) {
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $root)) {
                throw new LogicException('reader.invalid_internal_key');
            }
            $this->roots['p' . $root] = [];
        }
        if ([] === $roots) {
            return;
        }
        $after = null;
        do {
            $rows = $this->fetch($roots, $after);
            foreach ($rows as $row) {
                $this->roots['p' . $row['membership_parent']][] = $row;
            }
            $last = end($rows);
            $after = false === $last
                ? null
                : [
                    (string) $last['membership_parent'],
                    (int) $last['membership_position'],
                    (string) $last['membership_id'],
                ];
        } while (500 === \count($rows));
    }

    /**
     * @param array{int,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function batch(string $parent, ?array $after): array
    {
        if (!isset($this->roots['p' . $parent])) {
            return $this->unloaded($parent, $after);
        }
        $rows = $this->roots['p' . $parent];
        if (null === $after) {
            return \array_slice($rows, 0, 500);
        }
        // Binary seek keeps a large root linear across all its 500-row traversal batches.
        $low = 0;
        $high = \count($rows);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $row = $rows[$middle];
            $id = (string) $row['membership_id'];
            $comparison = ((int) $row['membership_position'] <=> $after[0])
                ?: ((\strlen($id) <=> \strlen($after[1])) ?: strcmp($id, $after[1]));
            if ($comparison <= 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $output = \array_slice($rows, $low, 500);

        return $output;
    }

    /** @param array{int,string}|null $after
     * @return list<array<string,mixed>>
     */
    private function unloaded(string $parent, ?array $after): array
    {
        if ([] !== $this->deferred || null !== $this->relative || null !== $this->fixedWindow) {
            return $this->fetch([$parent], null === $after ? null : [$parent, $after[0], $after[1]]);
        }

        return $this->calendarMembershipsForCompact->batch($parent, $after);
    }
}
