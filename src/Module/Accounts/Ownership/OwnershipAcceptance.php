<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Ownership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Module\Accounts\Administration\RoleGrantWorkflow;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use LogicException;
use Psr\Clock\ClockInterface;

/** Atomic recipient consent, including current grants and account fences. No grant survives ownership rollback.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class OwnershipAcceptance
{
    public function __construct(
        private ClockInterface $clock,
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
        private OwnershipQueries $ownershipQueries,
        private CurrentAccount $currentAccount,
        private OwnershipPresentation $ownershipPresentation,
        private ActionAccess $actionAccess,
        private RoleGrantWorkflow $roleGrantWorkflow,
        private SecurityQueries $securityQueries,
        private OperationLog $operationLog,
        private OwnershipAccess $ownershipAccess,
    ) {}

    public function accept(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): OwnershipOffer
    {
        return $this->transactionManager->run(function () use ($actor, $id, $expectedVersion): OwnershipOffer {
            $this->installationGuard->check();
            $store = $this->ownershipQueries;
            $candidate = $store->offer($id, false)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $accounts = $this->currentAccount->lockMany(
                $actor,
                [
                    Identity::fromBytes((string) $candidate['proposer_uuid']),
                    Identity::fromBytes((string) $candidate['recipient_uuid']),
                ],
            );
            $current = $accounts[(string) $actor->id];
            $this->ownershipAccess->human($current);
            $row = $store->offer($id)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            if ((string) $row['recipient_uuid'] !== $actor->id->bytes()) {
                throw new AuthorizationDenied($current['authority'], 'ownership.accept', $id, 'resource.not_found');
            }
            $view = $this->ownershipPresentation->view($row);
            if ('accepted' === $view->state && \in_array($expectedVersion, ['1', $view->version], true)) {
                return $view;
            }
            $this->pending($view, $expectedVersion);
            $proposer = $accounts[(string) $view->proposer] ?? throw new OperationFailed('ownership.proposer_changed');
            $proposer['authority'] = new AccountAuthority(
                (string) $proposer['id'], uuid: Identity::fromBytes(
                    (string) $proposer['public_uuid'],
                ),
            );
            $this->proposer($proposer, $row);
            $resource = $store->target($view->target);
            $this->ownershipAccess->shareable($view->target, $resource);
            $scope = $store->scope($view->target, (string) $resource['id'])
                ?: throw new OperationFailed(
                    'ownership.reconciliation_required',
                );
            $this->currentScope($proposer, $view, $scope, $resource);
            $definition = $this->ownershipAccess->role(
                $view->role,
                $view->target,
                $resource,
                $proposer['authority'],
                'reconcile' === $view->mode,
            );
            $this->apply($current, $proposer, $scope, $resource, $view, $definition);
            $store->finishOffer((string) $row['id'], 'accepted');
            $this->operationLog->record('ownership.accept', 'success', $this->clock->now(), $current['authority'], $id);

            return $this->ownershipPresentation->view(
                $store->offer($id) ?: throw new LogicException('ownership.offer_missing'),
            );
        });
    }

    private function pending(OwnershipOffer $offer, string $expected): void
    {
        if ('pending' !== $offer->state || $offer->version !== $expected) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        if ($offer->expiresAt <= $this->clock->now()) {
            throw new OperationFailed('ownership.offer_expired');
        }
    }

    /** @param array<string,mixed> $proposer
     * @param array<string,mixed> $offer
     */
    private function proposer(array $proposer, array $offer): void
    {
        if ('active' !== $proposer['state'] || 'user' !== $proposer['kind'] || null === $proposer['activated_at']
            || (string) $proposer['security_version'] !== (string) $offer['proposer_security_version']) {
            throw new OperationFailed('ownership.proposer_changed');
        }
    }

    /** @param array<string,mixed> $proposer
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $resource
     */
    private function currentScope(array $proposer, OwnershipOffer $offer, array $scope, array $resource): void
    {
        if ((string) $scope['version'] !== $offer->ownershipVersion
            || (string) $resource['version'] !== $offer->resourceVersion) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $access = $this->ownershipAccess;
        if ('reconcile' === $offer->mode) {
            $this->actionAccess->require($proposer['authority'], CoreAction::RolesManage->value);
            if ('1' === (string) $scope['resolved']) {
                throw new OperationFailed('ownership.already_resolved');
            }
        } else {
            $access->owner($proposer, $offer->target, $resource, $scope, 'transfer' === $offer->mode);
            $access->manage($proposer, $offer->target, $resource);
        }
    }

    /** @param array<string,mixed> $recipient
     * @param array<string,mixed> $proposer
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $resource
     * @param array<string,mixed>|false $role
     */
    private function apply(
        array $recipient,
        array $proposer,
        array $scope,
        array $resource,
        OwnershipOffer $offer,
        array|false $role,
    ): void {
        $store = $this->ownershipQueries;
        $internal = (string) $scope['id'];
        $grant = $this->grant($recipient, $proposer, $resource, $offer, $role);
        if (!$store->member($internal, (string) $recipient['id'])) {
            if (\count($store->owners($internal)) >= 100) {
                throw new OperationFailed('ownership.member_limit');
            }
            $store->addOwner($internal, (string) $recipient['id'], $grant);
        } elseif (null !== $grant) {
            $store->addGrant($internal, (string) $recipient['id'], $grant);
        }
        if ('transfer' === $offer->mode) {
            foreach ($store->removeOwner($internal, (string) $proposer['id']) as $grant) {
                $this->roleGrantWorkflow->revoke(
                    $recipient['authority'],
                    (string) $proposer['id'],
                    $grant,
                    $this->clock->now(),
                );
            }
            $this->securityQueries->advanceAccountAuthority((string) $proposer['id']);
        }
        $this->securityQueries->advanceAccountAuthority((string) $recipient['id']);
        $store->advance($internal);
    }

    /** @param array<string,mixed> $recipient
     * @param array<string,mixed> $proposer
     * @param array<string,mixed> $resource
     * @param array<string,mixed>|false $role
     */
    private function grant(
        array $recipient,
        array $proposer,
        array $resource,
        OwnershipOffer $offer,
        array|false $role,
    ): ?Identity {
        if (false === $role || null === $offer->role) {
            return null;
        }
        $key = $offer->target->kind . ':' . $resource['id'];
        $existing = $this->ownershipQueries->assignment((string) $recipient['id'], (string) $role['id'], $key);
        $scope = 'publisher' === $offer->target->kind ? RoleScope::publisher($offer->target->id)
            : RoleScope::publication($offer->target->id);
        $id = $this->roleGrantWorkflow->assign(
            $proposer['authority'],
            (string) $recipient['id'],
            $offer->role->id,
            $offer->role->version,
            $scope,
            $this->clock->now(),
        );

        return $existing ? null : $id;
    }
}
