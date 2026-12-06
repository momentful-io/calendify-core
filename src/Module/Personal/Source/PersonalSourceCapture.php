<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;

/** One current private source snapshot; admission/transaction/delivery stay with the caller.
 * @internal
 */
final readonly class PersonalSourceCapture
{
    public function __construct(
        private Connection $connection,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private PersonalSubscriptionSources $personalSubscriptionSources,
        private PersonalSelectionSources $personalSelectionSources,
        private RoleGrants $roleGrants,
    ) {}

    public function capture(AuthenticatedAccount $actor, ?Identity $run = null): PersonalSourceSnapshot
    {
        $this->installationGuard->check();
        $current = $this->currentAccount->read($actor);
        $owner = $current['authority'];
        if ('user' !== $current['kind'] || null !== $owner->client) {
            throw new AuthorizationDenied(
                $owner,
                'personal.interactive',
                publicCode: 'selection.interactive_owner_required',
            );
        }
        [$follows, $runs] = $this->personalSubscriptionSources->capture($owner, $run);
        if (null !== $run && [] === $runs) {
            throw new AuthorizationDenied($owner, 'programme.read', $run, 'resource.not_found');
        }
        $selections = [
            ...$follows,
            ...$this->personalSelectionSources->capture($owner, null === $run ? null : $runs[0]->key),
        ];

        return new PersonalSourceSnapshot(
            owner: $owner,
            selections: $selections,
            runs: $runs,
            connection: $this->connection,
            roleGrants: $this->roleGrants,
        );
    }
}
