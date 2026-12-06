<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;

/** Required private reasons come from authored selections and series, never cache output.
 * @internal
 */
final readonly class PersonalSelectionSources
{
    public function __construct(private PersonalSourceQueries $personalSourceQueries) {}

    /** @return list<PersonalSelectionSource> */
    public function capture(AccountAuthority $owner, ?string $run = null): array
    {
        $sources = [];
        foreach (null === $run ? ['like', 'agenda', 'ignore'] : ['ignore'] as $kind) {
            $after = null;
            do {
                $rows = $this->batch($owner, $kind, $after, $run);
                foreach ($rows as $row) {
                    $sources[] = $this->source($row, $kind);
                }
                $last = end($rows);
                $after = false === $last ? null : [(string) $last['publication_id'], (string) $last['target_key']];
            } while (500 === \count($rows));
        }

        return $sources;
    }

    /**
     * @param array{string, string}|null $after
     *
     * @return list<array<string, mixed>>
     */
    private function batch(AccountAuthority $owner, string $kind, ?array $after, ?string $run): array
    {
        return $this->personalSourceQueries->selectionBatch($owner, $kind, $after, $run);
    }

    /** @param array<string, mixed> $row */
    private function source(array $row, string $kind): PersonalSelectionSource
    {
        if ($kind !== $row['kind']) {
            throw new OperationFailed('selection.target_identity_conflict');
        }
        $target = $this->target($row);
        if ($row['target_key'] !== $target->digest()) {
            throw new OperationFailed('selection.target_identity_conflict');
        }

        return new PersonalSelectionSource(
            $kind, (string) $row['publication_id'], null === $row['series_id'] ? null : (string) $row['series_id'],
            null === $row['run_id'] ? null : (string) $row['run_id'], $target,
        );
    }

    /** @param array<string, mixed> $row */
    private function target(array $row): SelectionTarget
    {
        $publication = Identity::fromBytes((string) $row['publication_uuid']);
        if (null === $row['series_id']) {
            if (null !== $row['original_key'] || null !== $row['run_id'] || null !== $row['placement_path']) {
                throw new OperationFailed('selection.target_identity_conflict');
            }

            return SelectionTarget::publication($publication);
        }
        $series = Identity::fromBytes((string) $row['series_uuid']);
        $original = (string) $row['original_key'];
        if (null === $row['run_id']) {
            if (null !== $row['placement_path']) {
                throw new OperationFailed('selection.target_identity_conflict');
            }

            return SelectionTarget::occurrence($publication, $series, $original);
        }

        return SelectionTarget::personal(
            $publication,
            $series,
            $original,
            Identity::fromBytes((string) $row['run_uuid']),
            PlacementPath::fromString((string) $row['placement_path']),
        );
    }
}
