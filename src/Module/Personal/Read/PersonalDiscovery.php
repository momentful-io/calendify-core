<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Personal\Source\PersonalReadDiscovery;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalSources;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Closure;

/** Internal source/path policy composition, consumed before temporal validation or paging.
 * @internal
 */
final readonly class PersonalDiscovery
{
    public function __construct(
        private PersonalReadDiscovery $readDiscovery,
        private PersonalSources $personalSources,
        private ?ReadPolicy $policies = null,
        private ?StreamProfile $profile = null,
    ) {}

    /**
     * @param Closure(PersonalReadPlan): T $consume
     * @param array<string,true> $relativeProviders
     *
     * @return T
     * @internal read-only Core continuation, not an adapter DTO/callback
     *
     * @template T
     *
     */
    public function consume(
        AuthenticatedAccount $actor,
        Closure $consume,
        bool $deferFixedFollows = false,
        ?ReadWindow $window = null,
        array $relativeProviders = [],
    ): mixed {
        return $this->personalSources->consume(
            $actor,
            fn(PersonalSourceSnapshot $source) => $consume(
                $this->readDiscovery->discover(
                    $actor,
                    $source,
                    $deferFixedFollows,
                    $window,
                    $relativeProviders,
                    policies: $this->policies,
                    profile: $this->profile,
                ),
            ),
        );
    }
}
