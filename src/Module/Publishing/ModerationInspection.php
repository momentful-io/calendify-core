<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Operations\ModerationInspectionInterface;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationView;
use Calendify\Core\Api\Publishing\Dto\PublicationStatus;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Psr\Clock\ClockInterface;

/** Current-authority moderation inspection with distinct status and held-body admission.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ModerationInspection implements ModerationInspectionInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private ModerationReader $moderationReader,
    ) {}

    public function status(AuthenticatedAccount $actor, Identity $id): PublicationStatus
    {
        return $this->transactionManager->read(function () use ($actor, $id): PublicationStatus {
            $account = $this->publicationAccess->actor($actor, false);
            $row = $this->publicationAccess->metadata($id);
            if (false === $row) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $access = $this->actionAccess;
            if (!$access->allows($account, CoreAction::ModerationStatus->value, (string) $row['publisher_id'], (string) $row['id'])) {
                $access->require($account, CoreAction::PublicationStatus->value, (string) $row['publisher_id'], (string) $row['id']);
            }

            return $this->moderationReader->status($row, $account, $id, $this->clock->now());
        });
    }

    public function inspectHeld(
        AuthenticatedAccount $actor,
        Identity $id,
        string $reason,
        string $locale = 'en',
    ): PublicationView {
        if (!mb_check_encoding($reason, 'UTF-8') || '' === trim($reason) || mb_strlen($reason, 'UTF-8') > 2000
            || str_contains($reason, "\0")) {
            throw new InvalidInput('moderation.reason_required');
        }

        return $this->transactionManager->run(function () use ($actor, $id, $reason, $locale): PublicationView {
            [$row, $account] = $this->publicationAccess->lock($actor, $id);
            $this->actionAccess->require(
                $account,
                CoreAction::ModerationInspect->value,
                (string) $row['publisher_id'],
                (string) $row['id'],
            );

            return $this->moderationReader->inspect(
                $row,
                $account,
                $id,
                $reason,
                $locale,
                null !== $this->types->find((string) $row['type_key']),
                $this->clock->now(),
            );
        });
    }
}
