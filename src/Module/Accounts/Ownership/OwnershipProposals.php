<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Ownership;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOfferPage;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipState;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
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
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Psr\Clock\ClockInterface;

/** Current ownership metadata, bounded private offers and explicit recipient-consent proposals.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class OwnershipProposals
{
    public function __construct(
        private ClockInterface $clock,
        private TransactionManager $transactionManager,
        private OwnershipQueries $ownershipQueries,
        private ActionAccess $actionAccess,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private OwnershipPresentation $ownershipPresentation,
        private RoleGrantWorkflow $roleGrantWorkflow,
        private SecurityQueries $securityQueries,
        private OperationLog $operationLog,
        private OwnershipAccess $ownershipAccess,
    ) {}

    public function state(AuthenticatedAccount $actor, OwnershipTarget $target): OwnershipState
    {
        return $this->transactionManager->read(function () use ($actor, $target): OwnershipState {
            $account = $this->actor($actor, write: false);
            $store = $this->ownershipQueries;
            $row = $store->target($target, write: false);
            $scope = $store->scope($target, (string) $row['id'], write: false);
            if (false === $scope || '0' === (string) $scope['resolved']) {
                if (!$this->actionAccess->allows($account['authority'], CoreAction::RolesManage->value)) {
                    throw new AuthorizationDenied(
                        $account['authority'],
                        'ownership.manage',
                        $target->id,
                        'resource.not_found',
                    );
                }

                return new OwnershipState(
                    $target,
                    false === $scope ? '0' : (string) $scope['version'],
                    (string) $row['version'],
                    false,
                    [],
                );
            }
            $this->ownershipAccess->owner($account, $target, $row, $scope);
            $owners = $store->owners((string) $scope['id']);
            if (\count($owners) > 100) {
                throw new OperationFailed('ownership.member_limit');
            }

            return new OwnershipState(
                $target, (string) $scope['version'], (string) $row['version'], true,
                array_map(static fn(array $owner): Identity => Identity::fromBytes((string) $owner['public_uuid']),
                    $owners),
            );
        });
    }

    /** @return array<string,mixed> */
    private function actor(AuthenticatedAccount $actor, bool $write = true): array
    {
        $this->installationGuard->check();
        $account = $write ? $this->currentAccount->lock($actor) : $this->currentAccount->read($actor);
        $this->ownershipAccess->human($account);

        return $account;
    }

    public function propose(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        string $ownershipVersion,
        string $resourceVersion,
        Identity $recipient,
        string $mode,
        ?OwnershipRole $role,
    ): OwnershipOffer {
        if (!\in_array($mode, ['coown', 'transfer', 'reconcile'], true)
            || (string) $recipient === (string) $actor->id) {
            throw new InvalidInput('ownership.invalid_offer');
        }

        return $this->transactionManager->run(
            function () use (
                $actor,
                $target,
                $ownershipVersion,
                $resourceVersion,
                $recipient,
                $mode,
                $role,
            ): OwnershipOffer {
                $this->installationGuard->check();
                $accounts = $this->currentAccount->lockPair($actor, $recipient);
                $access = $this->ownershipAccess;
                $access->human($accounts['actor']);
                if ('user' !== $accounts['target']['kind']) {
                    throw new OperationFailed('ownership.human_recipient_required');
                }
                $store = $this->ownershipQueries;
                $row = $store->target($target);
                $scope = $this->proposalScope($accounts['actor'], $target, $row, $mode);
                if ((string) $row['version'] !== $resourceVersion
                    || ('reconcile' !== $mode
                        && (string) $scope['version'] !== $ownershipVersion)) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $this->recipient($store, $scope, (string) $accounts['target']['id'], $mode);
                $definition = $access->role(
                    $role,
                    $target,
                    $row,
                    $accounts['actor']['authority'],
                    'reconcile' === $mode,
                );
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                $this->offerLimit($accounts, $now);
                $id = Identity::create();
                $store->insertOffer(
                    $id,
                    $scope,
                    $accounts['actor'],
                    (string) $accounts['target']['id'],
                    $mode,
                    $resourceVersion,
                    $definition,
                    $now->modify('+7 days'),
                );
                $this->operationLog->record('ownership.propose', 'success', $now, $accounts['actor']['authority'], $id);

                return $this->ownershipPresentation->view(
                    $store->offer($id) ?: throw new LogicException('ownership.offer_missing'),
                );
            },
        );
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private function proposalScope(array $account, OwnershipTarget $target, array $row, string $mode): array
    {
        $store = $this->ownershipQueries;
        $scope = $store->scope($target, (string) $row['id']);
        $access = $this->ownershipAccess;
        $access->shareable($target, $row);
        if ('reconcile' === $mode) {
            $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
            if (false !== $scope && '1' === (string) $scope['resolved']) {
                throw new OperationFailed('ownership.already_resolved');
            }
            if (false === $scope) {
                $store->createScope($target, (string) $row['id'], false);
                $scope = $store->scope($target, (string) $row['id']);
            }
        } else {
            if (false === $scope) {
                throw new AuthorizationDenied(
                    $account['authority'],
                    'ownership.manage',
                    $target->id,
                    'resource.not_found',
                );
            }
            $access->owner($account, $target, $row, $scope, 'transfer' === $mode);
            $access->manage($account, $target, $row);
        }

        return $scope ?: throw new LogicException('ownership.scope_missing');
    }

    /** @param array<string,mixed> $scope */
    private function recipient(OwnershipQueries $store, array $scope, string $recipient, string $mode): void
    {
        if ('transfer' !== $mode && $store->member((string) $scope['id'], $recipient)) {
            throw new OperationFailed('ownership.already_owner');
        }
        if (\count($store->owners((string) $scope['id'])) >= 100
            && !$store->member(
                (string) $scope['id'],
                $recipient,
            )) {
            throw new OperationFailed('ownership.member_limit');
        }
    }

    /** @param array<string,array<string,mixed>> $accounts */
    private function offerLimit(array $accounts, DateTimeImmutable $now): void
    {
        foreach ($accounts as $party) {
            if ($this->ownershipQueries->pendingCount((string) $party['id'], $now) >= 20) {
                throw new OperationFailed('ownership.offer_limit');
            }
        }
    }

    public function offer(AuthenticatedAccount $actor, Identity $id): OwnershipOffer
    {
        return $this->transactionManager->read(function () use ($actor, $id): OwnershipOffer {
            $account = $this->actor($actor, write: false);
            $row = ($this->ownershipQueries)->offer($id, lock: false)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $presentation = $this->ownershipPresentation;
            $presentation->party($row, $account['authority']);

            return $presentation->view($row);
        });
    }

    public function offers(AuthenticatedAccount $actor, ?Identity $after, int $limit): OwnershipOfferPage
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('ownership.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $after, $limit): OwnershipOfferPage {
            $account = $this->actor($actor, write: false);
            $store = $this->ownershipQueries;
            $rows = $store->offers((string) $account['id'], $after, $limit);
            $items = [];
            foreach (\array_slice($rows, 0, $limit) as $uuid) {
                $row = $store->offer(Identity::fromBytes((string) $uuid), lock: false);
                if (false !== $row) {
                    $this->ownershipPresentation->party($row, $account['authority']);
                    $items[] = $this->ownershipPresentation->view($row);
                }
            }
            $last = end($items);

            return new OwnershipOfferPage($items, \count($rows) > $limit && false !== $last ? $last->id : null);
        });
    }

    public function close(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        string $decision,
    ): OwnershipOffer {
        if (!\in_array($decision, ['withdrawn', 'rejected'], true)) {
            throw new InvalidInput('ownership.invalid_decision');
        }

        return $this->transactionManager->run(
            function () use ($actor, $id, $expectedVersion, $decision): OwnershipOffer {
                $account = $this->actor($actor);
                $store = $this->ownershipQueries;
                $row = $store->offer($id)
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                $party = 'withdrawn' === $decision ? $row['proposer_id'] : $row['recipient_id'];
                if ((string) $account['id'] !== (string) $party) {
                    throw new AuthorizationDenied($account['authority'], 'ownership.close', $id, 'resource.not_found');
                }
                if ((string) $row['version'] !== $expectedVersion || 'pending' !== $row['state']) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $store->finishOffer((string) $row['id'], $decision);
                $this->operationLog->record(
                    'ownership.' . $decision,
                    'success',
                    $this->clock->now(),
                    $account['authority'],
                    $id,
                );

                return $this->ownershipPresentation->view(
                    $store->offer($id) ?: throw new LogicException('ownership.offer_missing'),
                );
            },
        );
    }

    public function leave(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        string $ownershipVersion,
        string $resourceVersion,
    ): OwnershipState {
        return $this->transactionManager->run(
            function () use ($actor, $target, $ownershipVersion, $resourceVersion): OwnershipState {
                $account = $this->actor($actor);
                $store = $this->ownershipQueries;
                $resource = $store->target($target);
                $this->ownershipAccess->shareable($target, $resource);
                $scope = $store->scope($target, (string) $resource['id'])
                    ?: throw new OperationFailed(
                        'ownership.reconciliation_required',
                    );
                $this->ownershipAccess->owner($account, $target, $resource, $scope, true);
                if ((string) $scope['version'] !== $ownershipVersion
                    || (string) $resource['version'] !== $resourceVersion) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $this->remainingOwner($account, $target, $scope, $resource);
                foreach ($store->removeOwner((string) $scope['id'], (string) $account['id']) as $grant) {
                    $this->roleGrantWorkflow->revoke(
                        $account['authority'],
                        (string) $account['id'],
                        $grant,
                        $this->clock->now(),
                    );
                }
                $this->securityQueries->advanceAccountAuthority((string) $account['id']);
                $store->advance((string) $scope['id']);
                $this->operationLog->record(
                    'ownership.leave',
                    'success',
                    $this->clock->now(),
                    $account['authority'],
                    $target->id,
                );
                $scope = $store->scope($target, (string) $resource['id'])
                    ?: throw new LogicException(
                        'ownership.scope_missing',
                    );
                $resource = $store->target($target);

                return new OwnershipState(
                    $target, (string) $scope['version'], (string) $resource['version'], true,
                    array_map(static fn(array $owner): Identity => Identity::fromBytes((string) $owner['public_uuid']),
                        $store->owners((string) $scope['id'])),
                );
            },
        );
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $resource
     */
    private function remainingOwner(array $account, OwnershipTarget $target, array $scope, array $resource): void
    {
        $store = $this->ownershipQueries;
        if ($store->otherOwner((string) $scope['id'], (string) $account['id'])) {
            return;
        }
        if ('publisher' !== $target->kind && null !== $resource['publisher_id']
            && $store->publisherHasOwner(
                (string) $resource['publisher_id'],
            )) {
            return;
        }
        throw new OperationFailed('ownership.last_owner_requires_plan');
    }
}
