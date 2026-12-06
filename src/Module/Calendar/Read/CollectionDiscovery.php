<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Doctrine\DBAL\Connection;
use Generator;

/**
 * Current authorized collection graph; anchored callers retain paths and composed offsets.
 * One walker owns current policy, cycle/depth checks, placement identity and optional time/context
 * capture for either bounded membership source. Splitting it by row type would duplicate that protocol.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CollectionDiscovery
{
    private CalendarMemberships $members;

    public function __construct(
        Connection $connection,
        private PublicationAccess $publicationAccess,
        bool $compact = false,
        private bool $anchored = false,
        private ?CollectionReadMembers $preloaded = null,
    ) {
        $this->members = new CalendarMemberships($connection, $compact);
    }

    /**
     * @param array<string, mixed> $root
     *
     * @return Generator<int, list<array<string, mixed>>>
     * @internal caller supplies admitted account/root metadata and the current operation scope, never transport facts
     *
     */
    public function fromRoot(
        array $root,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        ?CalendarReadContext $context = null,
        ?CollectionTimeInputs $temporal = null,
    ): Generator {
        $scope->requireAccount($account);
        $access = $this->publicationAccess;
        $access->requireCollection($root, $account, $scope);
        if (null !== $context) {
            $scope->recordContext($root, $context, true);
        }
        yield from $this->walk($root, [], [], [0, 0, false], $access, $account, $scope, $context, $temporal);
    }

    /** @param list<array<string, mixed>> $rows */
    private function recordContext(
        string $parent,
        array $rows,
        PublicationReadScope $scope,
        ?CalendarReadContext $context,
    ): void {
        if (null === $context) {
            return;
        }
        foreach ($rows as $row) {
            $scope->recordContext($row, $context, 'content' === $row['kind']);
            $context->reason($parent, $row);
        }
    }

    /**
     * @param array<string, mixed> $parent
     * @param list<string> $ancestors Publication keys for cycle detection
     * @param list<string> $path Existing placement UUIDs, never synthesized lineage
     * @param array{int, int, bool} $offset Sum civil days before seconds; retain explicit anchor need
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    private function walk(
        array $parent,
        array $ancestors,
        array $path,
        array $offset,
        PublicationAccess $access,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        ?CalendarReadContext $context,
        ?CollectionTimeInputs $temporal,
    ): Generator {
        $key = (string) $parent['id'];
        if (\in_array($key, $ancestors, true)) {
            throw new OperationFailed('reader.collection_cycle');
        }
        $ancestors[] = $key;
        $after = null;
        do {
            $rows = $this->preloaded?->batch($key, $after) ?? $this->members->batch($key, $after);
            $visible = $access->readableBatch($rows, $account, $scope);
            $temporal?->record($parent, $visible);
            $this->recordContext($key, $visible, $scope, $context);
            // Authorize the entire batch before recursion replaces its parent metadata.
            $contents = [];
            foreach ($visible as $row) {
                $composed = $this->offset($row, $offset);
                $placement = [...$path, (string) Identity::fromBytes((string) $row['membership_uuid'])];
                if (\count($placement) > 8) {
                    throw new OperationFailed('composition.depth_exceeded');
                }
                if ('collection' === $row['kind']) {
                    yield from $this->walk(
                        $row,
                        $ancestors,
                        $placement,
                        $composed,
                        $access,
                        $account,
                        $scope,
                        $context,
                        $temporal,
                    );
                } else {
                    $contents[] = $this->leaf($row, $placement, $composed);
                }
            }
            if ([] !== $contents) {
                yield $contents;
            }
            $last = end($rows);
            $after = false === $last ? null : [(int) $last['membership_position'], (string) $last['membership_id']];
        } while (500 === \count($rows));
    }

    /**
     * @param array<string, mixed> $row
     * @param array{int, int, bool} $offset
     *
     * @return array{int, int, bool}
     */
    private function offset(array $row, array $offset): array
    {
        if (!$this->anchored && (null !== $row['offset_days'] || null !== $row['offset_seconds'])) {
            throw new OperationFailed('time.anchor_required');
        }

        return [
            $offset[0] + (int) $row['offset_days'],
            $offset[1] + (int) $row['offset_seconds'],
            $offset[2] || null !== $row['offset_days'] || null !== $row['offset_seconds'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $placement
     * @param array{int, int, bool} $offset
     *
     * @return array<string, mixed>
     */
    private function leaf(array $row, array $placement, array $offset): array
    {
        $row['placement_path'] = implode('/', $placement);
        if ($this->anchored) {
            [$row['composed_days'], $row['composed_seconds'], $row['requires_anchor']] = $offset;
        }

        return $row;
    }
}
