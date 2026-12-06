<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Module\Publishing\Persistence\MembershipQueries;

/** Scoped current graph with cycle/depth checks and operation-local memoization; called after insert so failure rolls it back.
 * @internal
 */
final class CompositionGraph
{
    /** @var array<string, int> */
    private array $memo = [];

    public function __construct(private readonly MembershipQueries $membershipQueries) {}

    public function check(string $parent, bool $leaf = false): void
    {
        $down = $leaf ? 1 : $this->height($parent, false, []);
        if ($this->height($parent, true, []) + $down > 8) {
            throw new OperationFailed('composition.depth_exceeded');
        }
    }

    /** @param list<string> $path */
    private function height(string $node, bool $up, array $path): int
    {
        if (\in_array($node, $path, true)) {
            throw new OperationFailed('composition.cycle');
        }
        if (\count($path) > 8) {
            throw new OperationFailed('composition.depth_exceeded');
        }
        $key = ($up ? 'up:' : 'down:') . $node;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $path[] = $node;
        $height = 0;
        foreach ($this->neighbors($node, $up) as $neighbor) {
            $distance = 'collection' === $neighbor['kind'] ? $this->height((string) $neighbor['id'], $up, $path) : 0;
            $height = max($height, $distance + 1);
            if ($height > 8) {
                throw new OperationFailed('composition.depth_exceeded');
            }
        }

        return $this->memo[$key] = $height;
    }

    /** @return list<array<string, mixed>> */
    private function neighbors(string $node, bool $up): array
    {
        return $this->membershipQueries->graphNeighbors($node, $up);
    }
}
