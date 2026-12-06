<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\Dto\AvatarState;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaAssetPage;
use Calendify\Core\Api\Media\Dto\MediaAttributionReview;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Dto\MediaChoicePage;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Typed public Media resource facade; policy/transactions remain in cohesive operations.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Media implements MediaApiInterface
{
    public function __construct(
        private MediaAssets $assets,
        private MediaUses $uses,
        private MediaDelivery $delivery,
        private MediaAvatars $avatars,
        private MediaChoices $choices,
        private MediaPreviews $previews,
    ) {}

    public function upload(
        AuthenticatedAccount $actor,
        Identity $request,
        #[SensitiveParameter] string $bytes,
        RightsDeclaration $rights,
        ?Identity $publisher = null,
    ): MediaAsset {
        return $this->assets->upload($actor, $request, $bytes, $rights, $publisher);
    }

    public function asset(AuthenticatedAccount $actor, Identity $id): MediaAsset
    {
        return $this->assets->asset($actor, $id);
    }

    public function assets(
        AuthenticatedAccount $actor,
        ?Identity $publisher = null,
        ?Identity $after = null,
        int $limit = 25,
    ): MediaAssetPage {
        return $this->assets->assets($actor, $publisher, $after, $limit);
    }

    public function choices(
        AuthenticatedAccount $actor,
        ?Identity $publisher = null,
        ?Identity $after = null,
        int $limit = 25,
    ): MediaChoicePage {
        return $this->choices->page($actor, $publisher, $after, $limit);
    }

    public function preview(AuthenticatedAccount $actor, Identity $id): ?MediaBytes
    {
        return $this->previews->read($actor, $id);
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        MediaPatch $patch,
    ): MediaAsset {
        return $this->assets->update($actor, $id, $expectedVersion, $patch);
    }

    public function attribution(AuthenticatedAccount $actor, Identity $id): MediaAttributionReview
    {
        return $this->assets->attribution($actor, $id);
    }

    public function defaultText(AuthenticatedAccount $actor, Identity $id, string $locale): MediaText
    {
        return $this->assets->defaultText($actor, $id, $locale);
    }

    public function original(AuthenticatedAccount $actor, Identity $id): MediaBytes
    {
        return $this->assets->original($actor, $id);
    }

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void
    {
        $this->assets->delete($actor, $id, $expectedVersion);
    }

    public function place(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        MediaUseInput $input,
        ?string $resource = null,
    ): PublicationRevision {
        return $this->uses->place($actor, $publication, $expectedVersion, $input, $resource);
    }

    public function removeUse(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $expectedVersion,
        string $slot,
        string $locale,
        ?string $resource = null,
    ): PublicationRevision {
        return $this->uses->remove($actor, $publication, $expectedVersion, $slot, $locale, $resource);
    }

    /** @return list<MediaView>|null */
    public function publication(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $locale = 'en',
        ?string $resource = null,
    ): ?array {
        return $this->delivery->publication($actor, $publication, $locale, $resource);
    }

    public function setAvatar(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        ?Identity $asset,
        ?string $assetVersion = null,
    ): AvatarState {
        return $this->avatars->set($actor, $id, $expectedVersion, $asset, $assetVersion);
    }

    public function avatarView(?AuthenticatedAccount $actor, Identity $account, string $locale = 'en'): ?MediaView
    {
        return $this->avatars->view($actor, $account, $locale);
    }

    public function avatar(?AuthenticatedAccount $actor, Identity $account, string $locale = 'en'): ?MediaBytes
    {
        return $this->avatars->rendition($actor, $account, $locale);
    }

    public function rendition(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $slot,
        string $locale = 'en',
        int $maximumSize = 1024,
        ?string $resource = null,
    ): ?MediaBytes {
        return $this->delivery->rendition($actor, $publication, $slot, $locale, $maximumSize, $resource);
    }
}
