<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaAssetPage;
use Calendify\Core\Api\Media\Dto\MediaAttributionReview;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Operations\MediaMaintenanceInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateTimeZone;
use LogicException;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** Current original custody and field edits. Private file preparation is outside retried SQL;
 * publication delivery never reads that file without current Core admission.
 * Explicit operation/port/security/value/DTO types keep the transaction boundary visible.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MediaAssets implements MediaMaintenanceInterface
{
    private MediaPayloads $payloads;

    public function __construct(
        private MediaDeletion $mediaDeletion,
        private ClockInterface $clock,
        private OriginalStorage $storage,
        private ImageProcessor $images,
        private TransactionManager $transactionManager,
        private MediaAccess $mediaAccess,
        private MediaQueries $mediaQueries,
        private OwnershipQueries $ownershipQueries,
        private MediaAttributionAccess $mediaAttributionAccess,
        private OperationLog $operationLog,
        private MediaPolicy $policy = new MediaPolicy(),
    ) {
        $this->payloads = new MediaPayloads();
    }

    public function upload(
        AuthenticatedAccount $actor,
        Identity $request,
        #[SensitiveParameter] string $bytes,
        RightsDeclaration $rights,
        ?Identity $publisher = null,
    ): MediaAsset {
        if ('' === $bytes || \strlen($bytes) > $this->policy->maxOriginalBytes) {
            throw new InvalidInput('media.invalid_image_size');
        }
        $prepared = $this->prepare($actor, $request, $bytes, $rights, $publisher);
        if ($prepared instanceof MediaAsset) {
            return $prepared;
        }

        return $this->completeUpload($actor, $request, $publisher, $bytes);
    }

    /** @return MediaAsset|array<string,mixed> */
    private function prepare(
        AuthenticatedAccount $actor,
        Identity $request,
        #[SensitiveParameter] string $bytes,
        RightsDeclaration $rights,
        ?Identity $publisher,
    ): MediaAsset|array {
        $info = $this->images->inspect($bytes);

        return $this->transactionManager->run(
            function () use ($actor, $request, $publisher, $rights, $info, $bytes): MediaAsset|array {
                $access = $this->mediaAccess;
                $account = $access->account($actor, true);
                $scope = $access->publisher($actor, $account, $publisher, CoreAction::MediaManage->value);
                $store = $this->mediaQueries;
                $existing = $store->metadata($request, true);
                if (false !== $existing) {
                    $access->require($actor, $account, $existing);
                    $blob = $store->blob((string) $existing['id']);
                    if ($scope !== (null === $existing['publisher_id'] ? null : (string) $existing['publisher_id'])
                        || !hash_equals((string) $blob['sha256'], hash('sha256', $bytes, true))
                        || $this->view($existing)->rights != $rights) {
                        throw new OperationFailed('media.identity_conflict');
                    }

                    return match ($existing['state']) {
                        'ready' => $this->view($existing),
                        'preparing' => $existing + $blob,
                        default => throw new OperationFailed('media.original_unavailable'),
                    };
                }
                if ($store->uploadedCount((string) $account['id']) >= $this->policy->maxAssetsPerAccount) {
                    throw new OperationFailed('media.asset_limit');
                }
                $id = $request;
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                $key = bin2hex(random_bytes(32));
                $store->insert(
                    $id,
                    $key,
                    hash('sha256', $bytes, true),
                    (string) $account['id'],
                    $scope,
                    $info,
                    \strlen($bytes),
                    $this->payloads->uploadProvenance(),
                    $this->payloads->encodeRights($rights, $actor->id, $now),
                );
                $this->ownership($id, (string) $account['id'], $scope);
                $this->operationLog->record('media.upload_prepare', 'pending', $now, $account['authority'], $id);
                $asset = $store->metadata($id) ?: throw new EnvironmentFailure('media.original_unavailable');

                return $asset + ['storage_key' => $key];
            },
        );
    }

    /** @param array<string,mixed>|false $asset */
    private function view(array|false $asset, ?RightsDeclaration $rights = null): MediaAsset
    {
        if (false === $asset) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        if (null === $rights) {
            $rights = $this->payloads->rights($this->mediaQueries->rightsPayload((string) $asset['id']));
        }

        return new MediaAsset(
            Identity::fromBytes((string) $asset['public_uuid']),
            (string) $asset['version'],
            (string) $asset['state'],
            (string) $asset['mime_type'],
            (int) $asset['byte_size'],
            (int) $asset['width'],
            (int) $asset['height'],
            $rights,
        );
    }

    private function ownership(Identity $asset, string $account, ?string $publisher): void
    {
        $row = ($this->mediaQueries)->metadata($asset) ?: throw new LogicException('media.original_unavailable');
        $store = $this->ownershipQueries;
        $scope = $store->createScope(new OwnershipTarget('media', $asset), (string) $row['id'], true);
        if (null === $publisher) {
            $store->addOwner($scope, $account);
        }
    }

    private function completeUpload(
        AuthenticatedAccount $actor,
        Identity $id,
        ?Identity $publisher,
        #[SensitiveParameter] string $bytes,
    ): MediaAsset {
        return $this->transactionManager->runOnce(function () use ($actor, $id, $publisher, $bytes): MediaAsset {
            $access = $this->mediaAccess;
            $account = $access->account($actor, true);
            $scope = $access->publisher($actor, $account, $publisher, CoreAction::MediaManage->value);
            $store = $this->mediaQueries;
            $asset = $store->metadata($id, true)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $access->require($actor, $account, $asset);
            $blob = $store->blob((string) $asset['id']);
            if ($scope !== (null === $asset['publisher_id'] ? null : (string) $asset['publisher_id'])
                || !hash_equals(
                    (string) $blob['sha256'],
                    hash('sha256', $bytes, true),
                )) {
                throw new OperationFailed('media.identity_conflict');
            }
            if ('ready' === $asset['state']) {
                return $this->view($asset);
            }
            if ('preparing' !== $asset['state']) {
                throw new OperationFailed('media.original_unavailable');
            }
            try {
                $this->storePrepared($asset + $blob, $bytes);
            } catch (Throwable) {
                throw new EnvironmentFailure('media.upload_pending');
            }
            $store->ready((string) $asset['id']);
            $result = $this->view($store->metadata($id));
            $this->operationLog->record(
                'media.upload',
                'success',
                $this->clock->now(),
                $account['authority'],
                $id,
                resourceVersion: $result->version,
            );

            return $result;
        });
    }

    /** Only the current locked preparing reservation may repair its own incomplete object.
     * Ready originals never reach this path and remain immutable.
     *
     * @param array<string,mixed> $reservation
     */
    private function storePrepared(array $reservation, #[SensitiveParameter] string $bytes): void
    {
        if (!hash_equals((string) $reservation['sha256'], hash('sha256', $bytes, true))) {
            throw new EnvironmentFailure('media.original_integrity_failed');
        }
        $key = (string) $reservation['storage_key'];
        try {
            $this->storage->put($key, $bytes);
        } catch (RuntimeException $failure) {
            if ('media.storage_collision' !== $failure->getMessage()) {
                throw $failure;
            }
            // A process may have died mid-write. The durable request/digest and exclusive
            // preparing row authorize replacing that partial file with these exact bytes.
            $this->storage->remove($key);
            $this->storage->put($key, $bytes);
        }
    }

    public function asset(AuthenticatedAccount $actor, Identity $id): MediaAsset
    {
        return $this->transactionManager->read(function () use ($actor, $id): MediaAsset {
            [$asset] = $this->context($actor, $id);

            return $this->view($asset);
        });
    }

    /** @return array{array<string,mixed>,array<string,mixed>} */
    private function context(AuthenticatedAccount $actor, Identity $id, bool $write = false): array
    {
        $access = $this->mediaAccess;
        $account = $access->account($actor, $write);
        $asset = ($this->mediaQueries)->metadata($id, $write)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $access->require($actor, $account, $asset);

        return [$asset, $account];
    }

    public function assets(
        AuthenticatedAccount $actor,
        ?Identity $publisher = null,
        ?Identity $after = null,
        int $limit = 25,
    ): MediaAssetPage {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('media.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $publisher, $after, $limit): MediaAssetPage {
            $access = $this->mediaAccess;
            $account = $access->account($actor);
            $scope = $access->publisher($actor, $account, $publisher, CoreAction::MediaManage->value);
            $store = $this->mediaQueries;
            $rows = $store->page((string) $account['id'], $scope, $after, $limit);
            $more = \count($rows) > $limit;
            $items = [];
            foreach (\array_slice($rows, 0, $limit) as $row) {
                $asset = $store->metadata(Identity::fromBytes((string) $row['public_uuid']));
                if (false === $asset) {
                    throw new OperationFailed(
                        'evaluation.concurrent_change',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                $access->require($actor, $account, $asset);
                $items[] = $this->view($asset);
            }
            $last = end($items);

            return new MediaAssetPage($items, $more && false !== $last ? $last->id : null);
        });
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        MediaPatch $patch,
    ): MediaAsset {
        return $this->transactionManager->run(function () use ($actor, $id, $expectedVersion, $patch): MediaAsset {
            [$asset, $account] = $this->context($actor, $id, true);
            $access = $this->mediaAccess;
            $access->version($asset, $expectedVersion);
            $access->ready($asset);
            $store = $this->mediaQueries;
            $before = $this->view($asset);
            $rights = $patch->values()['rights'] ?? $before->rights;
            $encodedRights = $rights == $before->rights
                ? null
                : $this->payloads->encodeRights(
                    $rights,
                    $actor->id,
                    $this->clock->now(),
                );
            $provenance = $this->patchAttribution($actor, $account, $asset, $patch);
            $textChanged = isset($patch->values()['text']) && $this->patchText($asset, $patch->values()['text']);
            if (null === $encodedRights && null === $provenance && !$textChanged) {
                return $before;
            }
            $store->edit((string) $asset['id'], $encodedRights, $provenance);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            if ($textChanged || null !== $provenance
                || [
                    $before->rights->status,
                    $before->rights->license,
                    $before->rights->rightsHolder,
                ] !== [$rights->status, $rights->license, $rights->rightsHolder]) {
                $store->invalidateUses((string) $asset['id'], $now);
            }
            $result = $this->view($store->metadata($id), $rights);
            $this->operationLog->record(
                'media.update',
                'success',
                $now,
                $account['authority'],
                $id,
                resourceVersion: $result->version,
            );

            return $result;
        });
    }

    /** Authorize and prepare changed provenance without applying another aggregate write.
     * @param array<string,mixed> $account
     * @param array<string,mixed> $asset
     */
    private function patchAttribution(
        AuthenticatedAccount $actor,
        array $account,
        array $asset,
        MediaPatch $patch,
    ): ?string {
        $provenance = null;
        if (isset($patch->values()['attribution'])) {
            try {
                $this->mediaAttributionAccess->require($actor, $account, $asset, true);
            } catch (AuthorizationDenied $failure) {
                throw $failure->forFields(['attribution']);
            }
            $declaration = $patch->values()['attribution'];
            $old = $this->mediaQueries->provenance((string) $asset['id']);
            $new = $this->payloads->declareAttribution($old, $declaration->creator, $declaration->sourceUrl);
            if ($old !== $new) {
                $provenance = $new;
            }
        }

        return $provenance;
    }

    /** @param array<string,mixed> $asset */
    private function patchText(array $asset, MediaText $text): bool
    {
        $store = $this->mediaQueries;
        $before = $store->textRow((string) $asset['id'], strtolower($text->locale));
        if (false !== $before
            && [$before['alt_text'], $before['caption'], $before['credit']] === [
                $text->alt,
                $text->caption,
                $text->credit,
            ]) {
            return false;
        }
        if (false === $before && $store->textCount((string) $asset['id']) >= $this->policy->maxTextLocales) {
            throw new OperationFailed('media.locale_limit');
        }
        $store->text((string) $asset['id'], $text);

        return true;
    }

    public function attribution(AuthenticatedAccount $actor, Identity $id): MediaAttributionReview
    {
        return $this->transactionManager->read(function () use ($actor, $id): MediaAttributionReview {
            [$asset, $account] = $this->context($actor, $id);
            $this->mediaAttributionAccess->require($actor, $account, $asset);
            $data = $this->payloads->attributionReview($this->mediaQueries->provenance((string) $asset['id']));

            return new MediaAttributionReview($this->view($asset), ...$data);
        });
    }

    public function defaultText(AuthenticatedAccount $actor, Identity $id, string $locale): MediaText
    {
        new MediaText($locale);

        return $this->transactionManager->read(function () use ($actor, $id, $locale): MediaText {
            [$asset] = $this->context($actor, $id);
            $row = $this->mediaQueries->textRow((string) $asset['id'], strtolower($locale));

            return new MediaText(
                strtolower($locale),
                false === $row ? null : $row['alt_text'],
                false === $row ? null : $row['caption'],
                false === $row ? null : $row['credit'],
            );
        });
    }

    public function original(AuthenticatedAccount $actor, Identity $id): MediaBytes
    {
        return $this->transactionManager->read(function () use ($actor, $id): MediaBytes {
            [$asset] = $this->context($actor, $id);
            $this->mediaAccess->ready($asset);
            $payload = $this->mediaQueries->blob((string) $asset['id']);
            $bytes = $this->storage->read((string) $payload['storage_key'], $this->policy->maxOriginalBytes);
            if (!hash_equals((string) $payload['sha256'], hash('sha256', $bytes, true))) {
                throw new EnvironmentFailure('media.original_integrity_failed');
            }

            return new MediaBytes($bytes, 'application/octet-stream', (int) $asset['width'], (int) $asset['height']);
        });
    }

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void
    {
        $this->mediaDeletion->delete($actor, $id, $expectedVersion);
    }

    public function purgeDeletions(AuthenticatedAccount $actor, int $limit = 100): int
    {
        return $this->mediaDeletion->purge($actor, $limit);
    }
}
