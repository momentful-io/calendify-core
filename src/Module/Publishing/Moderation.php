<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Operations\ModerationInterface;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Psr\Clock\ClockInterface;

/**
 * @internal
 */
final readonly class Moderation implements ModerationInterface
{
    public function __construct(
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private ActionAccess $actionAccess,
        private ModerationWorkflow $moderationWorkflow,
        private PublicationAccess $publicationAccess,
        private OperationAvailability $operationAvailability,
    ) {}

    public function hold(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        string $reason,
    ): PublicationRevision {
        return $this->transition($actor, $id, $expectedVersion, $reason, 'hold', 'held');
    }

    private function transition(
        AuthenticatedAccount $actor,
        Identity $id,
        string $version,
        string $reason,
        string $action,
        string $state,
    ): PublicationRevision {
        $this->reason($reason);

        return $this->transactionManager->run(
            function () use ($actor, $id, $version, $reason, $action, $state): PublicationRevision {
                [$row, $account] = $this->context($actor, $id);
                $this->actionAccess->require(
                    $account,
                    'moderation.' . $action,
                    (string) $row['publisher_id'],
                    (string) $row['id'],
                );

                return $this->moderationWorkflow->apply(
                    $row,
                    $account,
                    $id,
                    $version,
                    $reason,
                    $action,
                    $state,
                    $this->clock->now(),
                );
            },
        );
    }

    private function reason(string $reason): void
    {
        if (!mb_check_encoding($reason, 'UTF-8') || '' === trim($reason) || mb_strlen($reason, 'UTF-8') > 2000
            || str_contains($reason, "\0")) {
            throw new InvalidInput('moderation.reason_required');
        }
    }

    /** @return array{array<string, mixed>, AccountAuthority} */
    private function context(AuthenticatedAccount $actor, Identity $id): array
    {
        return $this->publicationAccess->lock($actor, $id);
    }

    public function release(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        string $reason,
    ): PublicationRevision {
        return $this->transition($actor, $id, $expectedVersion, $reason, 'release', 'clear');
    }

    public function setDiscoveryEligibility(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        bool $eligible,
        string $reason,
    ): PublicationRevision {
        $this->reason($reason);
        $this->operationAvailability->require('discovery.read');

        return $this->transactionManager->run(
            function () use ($actor, $id, $expectedVersion, $eligible, $reason): PublicationRevision {
                [$row, $account] = $this->context($actor, $id);
                $this->actionAccess->require($account, CoreAction::RolesManage->value);
                if ('collection' !== $row['kind']) {
                    throw new InvalidInput('discovery.collection_required');
                }

                return $this->moderationWorkflow->eligibility(
                    $row,
                    $account,
                    $id,
                    $expectedVersion,
                    $eligible,
                    $reason,
                    $this->clock->now(),
                );
            },
        );
    }
}
