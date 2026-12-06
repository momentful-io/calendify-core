<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Module\Media\Persistence\MediaUseQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** Exact publication-management plus independent current original-use authority.
 * Transaction/typed input/authority/schema/SQL dependencies form this one placement boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MediaUses
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private TypeRegistry $types,
        private OperationLog $operationLog,
        private TransactionManager $transactionManager,
        private MediaAccess $mediaAccess,
        private MediaQueries $mediaQueries,
        private MediaUseQueries $mediaUseQueries,
        private PublicationQueries $publicationQueries,
        private PublicationAccess $publicationAccess,
    ) {}

    public function place(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        MediaUseInput $input,
        ?string $resource = null,
    ): PublicationRevision {
        return $this->transactionManager->run(
            fn(): PublicationRevision => $this->placeInTransaction(
                $actor,
                $publication,
                $expectedVersion,
                $input,
                $resource,
            ),
        );
    }

    /** The owning Core operation controls the complete transaction and original-lock order. */
    public function placeInTransaction(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        MediaUseInput $input,
        ?string $resource = null,
    ): PublicationRevision {
        $this->requireTransaction();
        $access = $this->mediaAccess;
        $account = $access->account($actor, true);
        $asset = ($this->mediaQueries)->metadata($input->asset, true)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $access->require($actor, $account, $asset, CoreAction::MediaUse->value);
        $access->version($asset, $input->assetVersion);
        $access->ready($asset);
        [$row, $authority] = $this->context($actor, $publication, $expectedVersion, $resource);
        $store = $this->mediaUseQueries;
        if (false === $store->slot((string) $row['id'], $input->slot, strtolower($input->text->locale))
            && $store->count((string) $row['id']) >= 128) {
            throw new OperationFailed('media.use_limit');
        }
        $store->place(
            (string) $row['id'],
            (string) $asset['id'],
            $input,
            (new MediaPayloads())->encodeCrop($input->crop),
        );
        $this->publicationQueries->advance((string) $row['id'], $this->clock->now());
        $this->operationLog->record('media.place', 'success', $this->clock->now(), $authority, $publication);

        return new PublicationRevision($publication, $this->publicationQueries->version((string) $row['id']));
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('transaction.required');
        }
    }

    /** @return array{array<string,mixed>,AccountAuthority} */
    private function context(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        ?string $resource,
    ): array {
        $access = $this->publicationAccess;
        [$row, $authority] = $access->lock($actor, $publication);
        if (null !== $resource && $resource !== $row['kind']) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $access->requireAction($authority, $row, $this->types->definition((string) $row['type_key'])->manageAction);
        $access->requireVersion($row, $expectedVersion);

        return [$row, $authority];
    }

    public function remove(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        string $slot,
        string $locale,
        ?string $resource = null,
    ): PublicationRevision {
        return $this->transactionManager->run(
            fn(): PublicationRevision => $this->removeInTransaction(
                $actor,
                $publication,
                $expectedVersion,
                $slot,
                $locale,
                $resource,
            ),
        );
    }

    /** Same current permission/version checks as the standalone operation, without a nested root. */
    public function removeInTransaction(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        string $slot,
        string $locale,
        ?string $resource = null,
    ): PublicationRevision {
        $this->requireTransaction();
        new MediaUseInput(Identity::create(), '1', $slot, new MediaText($locale));
        [$row, $authority] = $this->context($actor, $publication, $expectedVersion, $resource);
        $store = $this->mediaUseQueries;
        if (false === $store->slot((string) $row['id'], $slot, strtolower($locale))) {
            return new PublicationRevision($publication, (string) $row['version']);
        }
        $store->remove((string) $row['id'], $slot, strtolower($locale));
        $this->publicationQueries->advance((string) $row['id'], $this->clock->now());
        $this->operationLog->record('media.remove_use', 'success', $this->clock->now(), $authority, $publication);

        return new PublicationRevision($publication, $this->publicationQueries->version((string) $row['id']));
    }
}
