<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;

/** Operator retention work with the configured policy and current administrative authority. */
interface DataRetentionInterface
{
    public function policy(): RetentionPolicy;

    /** @return array{deleted:int,complete:bool} Expiry-eligible consent offers only; ownership and roles remain. */
    public function purgeOwnershipOffers(AuthenticatedAccount $actor, int $limit = 1000): array;

    /** @return array{deleted:int,complete:bool} Expired provider-proof slots only; unrelated actions remain. */
    public function purgeProviderProofs(AuthenticatedAccount $actor, int $limit = 1000): array;
}
