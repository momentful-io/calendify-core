<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Orchestration\TransactionManager;

/** Private use-authorized raster picker preview; rights and readiness still precede bytes.
 * @internal
 */
final readonly class MediaPreviews
{
    public function __construct(
        private MediaPresentation $presentation,
        private TransactionManager $transactionManager,
        private MediaAccess $mediaAccess,
        private MediaQueries $mediaQueries,
    ) {}

    public function read(AuthenticatedAccount $actor, Identity $id): ?MediaBytes
    {
        return $this->transactionManager->read(function () use ($actor, $id): ?MediaBytes {
            $access = $this->mediaAccess;
            $account = $access->account($actor);
            $asset = ($this->mediaQueries)->metadata($id)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $access->require($actor, $account, $asset, CoreAction::MediaUse->value);

            return $this->presentation->render(
                [
                    'asset_id' => $asset['id'],
                    'public_uuid' => $id->bytes(),
                    'slot_key' => 'preview',
                    'alt_text' => null,
                    'caption' => null,
                    'crop_recipe' => null,
                ],
                ['en'],
                256,
            );
        });
    }
}
