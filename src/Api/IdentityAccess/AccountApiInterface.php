<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\Account as AccountDto;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface AccountApiInterface
{
    public function current(Value\Authority\AuthenticatedAccount $actor): AccountDto;

    /** Current authority/data are read again on every call; denial may write a safe audit.
     * @phpstan-impure
     */
    public function profile(?Value\Authority\AuthenticatedAccount $actor, Identity $id): ?Dto\AccountProfile;

    /** Current human identity plus owner display defaults, without linked-publisher/profile-text lookup. */
    public function context(Value\Authority\AuthenticatedAccount $actor): Dto\AccountContext;

    public function logoutEverywhere(Value\Authority\AuthenticatedAccount $actor): void;

    /** @phpstan-impure */
    public function settings(Value\Authority\AuthenticatedAccount $actor): Dto\AccountSettings;

    /** Create a shared publishing identity which cannot authenticate. */
    public function createManaged(
        Value\Authority\AuthenticatedAccount $actor,
        string $name,
        Visibility|string $visibility = Visibility::Private,
    ): Dto\AccountRevision;

    /** Read the current revision after checking profile write authority. */
    public function currentVersion(Value\Authority\AuthenticatedAccount $actor, Identity $id): Dto\AccountRevision;

    /** Apply the selected permitted fields atomically and return the new aggregate revision. */
    public function update(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        Dto\AccountPatch $patch,
    ): Dto\AccountRevision;
}
