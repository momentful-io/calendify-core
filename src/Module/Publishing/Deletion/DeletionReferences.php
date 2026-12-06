<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Deletion;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;

/** Discover only technical references; never hydrate target bodies or personal marks.
 * @internal
 */
final readonly class DeletionReferences
{
    public function __construct(
        private DeletionQueries $deletionQueries,
        private DeletionReferenceQueries $deletionReferenceQueries,
    ) {}

    /**
     * @param list<string> $targets
     * @param array<string, array<string, mixed>> $rows
     */
    public function validate(DeletionPlan $plan, array $targets, array $rows): void
    {
        $this->blocked($targets);
        $members = $this->deletionQueries->membershipReferences($targets);
        $parents = [];
        foreach ($members as $member) {
            $id = (string) $member['collection_id'];
            if (!in_array($id, $targets, true)) {
                $parents[] = $id;
            }
        }
        $this->sameSet($parents, $this->internal($plan->parents, $rows));
        $main = $this->deletionQueries->mainReferences($targets);
        $this->sameSet(array_map(static fn(mixed $id): string => (string) $id, $main),
            $this->internal($plan->clearMain, $rows));
    }

    /** @param list<string> $targets */
    private function blocked(array $targets): void
    {
        if (!$this->deletionReferenceQueries->publications()
            || $this->deletionQueries->hasBlockingReferences($targets)) {
            throw new OperationFailed('deletion.references_require_resolution');
        }
    }

    /**
     * @param list<string> $actual
     * @param list<string> $expected
     */
    private function sameSet(array $actual, array $expected): void
    {
        $actual = array_values(array_unique($actual));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new OperationFailed('deletion.reference_plan_mismatch');
        }
    }

    /**
     * @param array<string, string> $versions
     * @param array<string, array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function internal(array $versions, array $rows): array
    {
        return array_map(static fn(string $id): string => (string) $rows[$id]['id'], array_keys($versions));
    }
}
