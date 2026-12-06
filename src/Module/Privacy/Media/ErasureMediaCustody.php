<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasureResourceQueries;

/** Current surviving custody or personal-media placement; neither grants new original access.
 * @internal
 */
final readonly class ErasureMediaCustody
{
    public function __construct(
        private OwnershipQueries $ownershipQueries,
        private ErasureResourceQueries $erasureResourceQueries,
    ) {}

    public function hasSurvivor(Identity $media, string $internal, ?string $publisher, ?string $excluded): bool
    {
        $owners = $this->ownershipQueries;
        $scope = $owners->scope(new OwnershipTarget('media', $media), $internal, false);
        if (false === $scope || !(bool) $scope['resolved']) {
            return false;
        }
        if ($owners->otherOwner((string) $scope['id'], $excluded)) {
            return true;
        }

        return null !== $publisher ? $owners->publisherHasOtherOwner($publisher, $excluded)
            : ($this->erasureResourceQueries)->hasSurvivingMediaUse($internal);
    }
}
