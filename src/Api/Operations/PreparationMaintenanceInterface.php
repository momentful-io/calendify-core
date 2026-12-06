<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface PreparationMaintenanceInterface
{
    /** @return array<string, mixed> Safe operator state only; never the integrity key or authored records. */
    public function status(): array;

    /** Release only the explicit global read barrier, preserving failed scoped reconciliation. */
    public function resume(): void;

    /** A supplied root quiesces only affected reads. Omission is an explicit installation-wide barrier. */
    public function begin(?Identity $root = null): void;

    public function principal(?Identity $id): ?AuthenticatedAccount;

    /** Shared privileged operation, independent of CLI/scheduling. Check performs no DML.
     * @return array<string,mixed>
     */
    public function execute(
        MaintenanceAction $action,
        Identity $root,
        OccurrenceQuery $query,
        ?AuthenticatedAccount $actor = null,
    ): array;

    /** Bounded, resumable root keyset. Coverage is per completed root, not a global snapshot.
     * The caller persists the returned receipt/next cursor; a launch schedule is no assurance.
     *
     * @return array<string,mixed>
     */
    public function sweep(
        MaintenanceAction $action,
        OccurrenceQuery $query,
        int $limit = 1,
        ?Identity $after = null,
    ): array;

    /** Bounded native publication/title-document audit/reconstruction from authored translations and exceptions, no temporal window.
     * Writes require the explicit installation-wide read barrier. Resume only after all batches pass.
     *
     * @return array<string,mixed> Counts and the next public UUID only; before/after may include titlePublicationsDifferent; no authored text or private records
     */
    public function searchDocuments(MaintenanceAction $action, int $limit = 100, ?Identity $after = null): array;
}
