<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use LogicException;

/** Exact actions/scopes; no implicit wildcard, ownership or manage-to-read escalation.
 * @internal
 */
final readonly class ActionAccess
{
    public function __construct(
        private Connection $connection,
        private OperationScope $operationScope,
        private OperationAvailability $operationAvailability,
        private RoleGrants $roleGrants,
        private StorageKeys $storageKeys,
    ) {}

    /** Reuse positive current publisher/global grants already share-locked in this atomic import.
     * The callback changes publications/media only. Exact publication grants still use ordinary SQL;
     * credential limits and feature policy are evaluated for every requested target.
     *
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    public function withLockedGrants(callable $work): mixed
    {
        $scope = $this->operationScope->current();
        if (null === $scope || !$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        if (null !== $scope->lockedGrantProofs) {
            return $work();
        }
        $scope->lockedGrantProofs = [];
        try {
            return $work();
        } finally {
            $scope->lockedGrantProofs = null;
        }
    }

    /** One current grant query for an already locked target batch; denial keeps ordinary audit attribution.
     * @param list<array<string,mixed>> $publications
     */
    public function requirePublications(AccountAuthority $account, string $action, array $publications): void
    {
        foreach (array_chunk($publications, 500) as $batch) {
            $allowed = $this->allowedPublications($account, $action, $batch);
            foreach ($batch as $publication) {
                if (!isset($allowed[$publication['id']])) {
                    $this->require(
                        $account,
                        $action,
                        (string) $publication['publisher_id'],
                        (string) $publication['id'],
                    );
                }
            }
        }
    }

    /** @param list<array<string,mixed>> $publications
     * @return array<string,true>
     */
    public function allowedPublications(AccountAuthority $account, string $action, array $publications): array
    {
        if (!$this->operationAvailability->allows($action)) {
            return [];
        }
        $ids = [];
        foreach ($publications as $publication) {
            if ($account->permits($action, (string) $publication['publisher_id'], (string) $publication['id'])) {
                $ids[] = (string) $publication['id'];
            }
        }

        return $this->roleGrants->publications($account->id, $action, $ids);
    }

    public function allows(
        AccountAuthority $account,
        string $action,
        ?string $publisher = null,
        ?string $publication = null,
    ): bool {
        return $this->operationAvailability->allows($action)
            && $account->permits($action, $publisher, $publication)
            && $this->granted($account, $action, $publisher, $publication);
    }

    private function granted(AccountAuthority $account, string $action, ?string $publisher, ?string $publication): bool
    {
        $store = $this->roleGrants;
        $scope = $this->operationScope->current();
        if (null === $publisher || null === $scope?->lockedGrantProofs) {
            return $store->allows($account->id, $action, $publisher, $publication);
        }
        $key = json_encode([$account->id, $action, $publisher], \JSON_THROW_ON_ERROR);
        if (!isset($scope->lockedGrantProofs[$key]) && \count($scope->lockedGrantProofs) >= 32) {
            array_shift($scope->lockedGrantProofs);
        }
        $scope->lockedGrantProofs[$key] ??= $store->allows($account->id, $action, $publisher);

        return $scope->lockedGrantProofs[$key]
            || (null !== $publication
                && $store->allows(
                    $account->id,
                    $action,
                    $publisher,
                    $publication,
                ));
    }

    public function require(
        AccountAuthority $account,
        string $action,
        ?string $publisher = null,
        ?string $publication = null,
    ): void {
        if (!$this->allows($account, $action, $publisher, $publication)) {
            $keys = $this->storageKeys;
            $resource = null !== $publication ? $keys->uuid(IdentityTable::Publication, $publication)
                : (null === $publisher ? null : $keys->uuid(IdentityTable::Account, $publisher));
            throw new AuthorizationDenied($account, $action, $resource);
        }
    }
}
