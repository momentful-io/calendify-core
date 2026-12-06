<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Psr\Clock\ClockInterface;
use Throwable;

/** Durable deleting state fences new uses until physical removal finishes. No replay receipts. @internal * One atomic media deletion coordinates the required current rights, shared uses and physical cleanup contracts.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MediaDeletion
{
    public function __construct(
        private ClockInterface $clock,
        private OriginalStorage $storage,
        private OperationLog $operationLog,
        private TransactionManager $transactionManager,
        private MediaAccess $mediaAccess,
        private MediaQueries $mediaQueries,
        private DeletionReferenceQueries $deletionReferenceQueries,
        private ActionAccess $actionAccess,
    ) {}

    public function purge(AuthenticatedAccount $actor, int $limit): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidInput('media.invalid_cleanup_limit');
        }
        $completed = 0;
        for ($index = 0; $index < $limit; ++$index) {
            $removed = $this->transactionManager->runOnce(function () use ($actor): bool {
                $account = $this->mediaAccess->account($actor, true);
                $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
                $store = $this->mediaQueries;
                $asset = $store->pendingDeletion();
                if (false === $asset) {
                    return false;
                }
                $this->references();
                if ($store->referenced((string) $asset['id'])) {
                    throw new OperationFailed('media.delete_conflict');
                }
                $this->storage->remove((string) $asset['storage_key']);
                $store->delete((string) $asset['id']);
                $this->operationLog->record(
                    'media.delete',
                    'success',
                    $this->clock->now(),
                    $account['authority'],
                    Identity::fromBytes((string) $asset['public_uuid']),
                );

                return true;
            });
            if (!$removed) {
                break;
            }
            ++$completed;
        }

        return $completed;
    }

    private function references(): void
    {
        if (!$this->deletionReferenceQueries->media()) {
            throw new OperationFailed('media.references_require_resolution');
        }
    }

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void
    {
        $pending = $this->transactionManager->run(function () use ($actor, $id, $expectedVersion): array {
            $access = $this->mediaAccess;
            $account = $access->account($actor, true);
            $store = $this->mediaQueries;
            $asset = $store->metadata($id, true)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $access->require($actor, $account, $asset);
            $access->version($asset, $expectedVersion);
            $this->references();
            if ($store->referenced((string) $asset['id'])) {
                throw new OperationFailed('media.in_use');
            }
            $store->markDeleting((string) $asset['id']);
            $this->operationLog->record(
                'media.delete_prepare',
                'pending',
                $this->clock->now(),
                $account['authority'],
                $id,
            );

            return $store->blob((string) $asset['id']);
        });
        try {
            $this->storage->remove((string) $pending['storage_key']);
        } catch (Throwable) {
            throw new EnvironmentFailure('media.delete_pending');
        }
        $this->transactionManager->run(function () use ($actor, $id): void {
            $access = $this->mediaAccess;
            $account = $access->account($actor, true);
            $store = $this->mediaQueries;
            $asset = $store->metadata($id, true);
            if (false === $asset) {
                return;
            }
            $access->require($actor, $account, $asset);
            $this->references();
            if ('deleting' !== $asset['state'] || $store->referenced((string) $asset['id'])) {
                throw new OperationFailed('media.delete_conflict');
            }
            $store->delete((string) $asset['id']);
            $this->operationLog->record('media.delete', 'success', $this->clock->now(), $account['authority'], $id);
        });
    }
}
