<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaAssetPage;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Upload and read authorized media projections and update their metadata through Core operations. */
interface MediaApiInterface
{
    public function upload(
        AuthenticatedAccount $actor,
        Identity $request,
        #[SensitiveParameter] string $bytes,
        RightsDeclaration $rights,
        ?Identity $publisher = null,
    ): MediaAsset;

    /** @phpstan-impure */
    public function asset(AuthenticatedAccount $actor, Identity $id): MediaAsset;

    public function assets(
        AuthenticatedAccount $actor,
        ?Identity $publisher = null,
        ?Identity $after = null,
        int $limit = 25,
    ): MediaAssetPage;

    public function choices(
        AuthenticatedAccount $actor,
        ?Identity $publisher = null,
        ?Identity $after = null,
        int $limit = 25,
    ): Dto\MediaChoicePage;

    public function preview(AuthenticatedAccount $actor, Identity $id): ?MediaBytes;

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        Dto\MediaPatch $patch,
    ): MediaAsset;

    /** Known provenance fields for a current genuine human owner, never raw extension metadata. */
    public function attribution(AuthenticatedAccount $actor, Identity $id): Dto\MediaAttributionReview;

    public function defaultText(AuthenticatedAccount $actor, Identity $id, string $locale): MediaText;

    public function original(AuthenticatedAccount $actor, Identity $id): MediaBytes;

    /** Completes after the unreferenced original is absent; a pending deletion retains its state and current aggregate revision. */
    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void;

    public function place(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        MediaUseInput $input,
        ?string $resource = null,
    ): PublicationRevision;

    public function removeUse(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        string $slot,
        string $locale,
        ?string $resource = null,
    ): PublicationRevision;

    /** Optional entry/collection family is enforced during current admission, before media loading.
     * @return list<MediaView>|null null is the opaque missing/unreadable context result
     */
    public function publication(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $locale = 'en',
        ?string $resource = null,
    ): ?array;

    public function rendition(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $slot,
        string $locale = 'en',
        int $maximumSize = 1024,
        ?string $resource = null,
    ): ?MediaBytes;

    public function setAvatar(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        ?Identity $asset,
        ?string $assetVersion = null,
    ): Dto\AvatarState;

    public function avatarView(?AuthenticatedAccount $actor, Identity $account, string $locale = 'en'): ?MediaView;

    public function avatar(?AuthenticatedAccount $actor, Identity $account, string $locale = 'en'): ?MediaBytes;
}
