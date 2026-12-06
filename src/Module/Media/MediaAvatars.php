<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\AvatarState;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Module\Accounts\Profile\AccountProfiles;
use Calendify\Core\Module\Accounts\Profile\AccountUpdates;
use Calendify\Core\Module\Media\Persistence\AvatarQueries;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Psr\Clock\ClockInterface;

/** Own-avatar writes and the same independent current profile audience as profile text.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MediaAvatars
{
    public function __construct(
        private ClockInterface $clock,
        private MediaPresentation $presentation,
        private MediaPolicy $policy,
        private TransactionManager $transactionManager,
        private MediaAccess $mediaAccess,
        private AccountStore $accountStore,
        private AccountUpdates $accountUpdates,
        private AvatarQueries $avatarQueries,
        private MediaQueries $mediaQueries,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private AccountProfiles $accountProfiles,
        private OperationLog $operationLog,
    ) {}

    public function set(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        ?Identity $asset,
        ?string $assetVersion,
    ): AvatarState {
        if ((null === $asset) !== (null === $assetVersion)) {
            throw new InvalidInput('media.invalid_avatar');
        }

        return $this->transactionManager->run(
            function () use ($actor, $id, $expectedVersion, $asset, $assetVersion): AvatarState {
                $access = $this->mediaAccess;
                $account = $access->account($actor, true);
                $profiles = $this->accountStore;
                $profile = $profiles->profileMetadata($id, true)
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                $this->accountUpdates->requireWrite($account['authority'], $id, $profile);
                $access->version($profile, $expectedVersion);
                $reference = null;
                if (null !== $asset) {
                    $reference = $this->assetReference(
                        $access,
                        $actor,
                        $account,
                        $profile,
                        $id,
                        $asset,
                        (string) $assetVersion,
                    );
                }
                $current = null === $profile['avatar_asset_id'] ? null : (string) $profile['avatar_asset_id'];
                $version = (string) $profile['version'];
                if ($current !== $reference) {
                    $this->avatarQueries->save((string) $profile['id'], $reference);
                    $version = $profiles->version((string) $profile['id']);
                    $this->operationLog->record(
                        'media.avatar',
                        'success',
                        $this->clock->now(),
                        $account['authority'],
                        $id,
                    );
                }

                return new AvatarState($id, $version, null !== $reference);
            },
        );
    }

    /** Admit the selected current image and retain managed-account asset custody.
     * @param array<string,mixed> $account
     * @param array<string,mixed> $profile
     */
    private function assetReference(
        MediaAccess $access,
        AuthenticatedAccount $actor,
        array $account,
        array $profile,
        Identity $id,
        Identity $asset,
        string $assetVersion,
    ): string {
        $image = ($this->mediaQueries)->metadata($asset, true)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $access->require($actor, $account, $image, CoreAction::MediaUse->value);
        $access->version($image, $assetVersion);
        $access->ready($image);
        if ('managed' === $profile['kind'] && (string) $image['publisher_id'] !== (string) $profile['id']) {
            throw new OperationFailed('media.publisher_asset_required');
        }
        $reference = (string) $image['id'];
        if (null === $this->presentation->view($this->use($id, $reference), ['en'], $image)) {
            throw new OperationFailed('media.avatar_unavailable');
        }

        return $reference;
    }

    public function view(?AuthenticatedAccount $actor, Identity $account, string $locale): ?MediaView
    {
        new MediaText($locale);

        return $this->transactionManager->read(function () use ($actor, $account, $locale): ?MediaView {
            $row = $this->context($actor, $account);

            return null === $row ? null : $this->presentation->view($row, $this->locales($locale));
        });
    }

    /** @return array<string,mixed>|null */
    private function context(?AuthenticatedAccount $actor, Identity $account): ?array
    {
        $this->installationGuard->check();
        $authority = null === $actor ? null : ($this->currentAccount)->read($actor);
        $profile = $this->accountStore->profileMetadata($account);
        if (!$this->accountProfiles->visible($profile, $authority, $actor)) {
            $this->operationLog->denied('account.profile_read', $authority['authority'] ?? null, $account);

            return null;
        }
        $asset = null === $profile['avatar_asset_id'] ? null : (string) $profile['avatar_asset_id'];

        return null === $asset ? null : $this->use($account, $asset);
    }

    /** @return array<string,mixed> */
    private function use(Identity $profile, string $asset): array
    {
        return [
            'public_uuid' => $profile->bytes(),
            'asset_id' => $asset,
            'slot_key' => 'avatar',
            'alt_text' => null,
            'caption' => null,
            'crop_recipe' => null,
        ];
    }

    /** @return list<string> */
    private function locales(string $locale): array
    {
        $locale = strtolower($locale);

        return array_values(array_unique([$locale, explode('-', $locale)[0], 'en']));
    }

    public function rendition(?AuthenticatedAccount $actor, Identity $account, string $locale): ?MediaBytes
    {
        new MediaText($locale);

        return $this->transactionManager->read(function () use ($actor, $account, $locale): ?MediaBytes {
            $row = $this->context($actor, $account);

            return null === $row
                ? null
                : $this->presentation->render(
                    $row,
                    $this->locales($locale),
                    $this->policy->avatarSize,
                    true,
                );
        });
    }
}
