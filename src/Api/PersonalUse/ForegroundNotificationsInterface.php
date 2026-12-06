<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\ForegroundNotificationPage;

/** Read-only current candidates. Delivery state belongs only to the open consuming application. */
interface ForegroundNotificationsInterface
{
    /** Null establishes a publication baseline; known fingerprints only suppress delivery, never grant access.
     * @param list<string>|null $known The preceding complete page's known values, held in memory
     */
    public function poll(
        AuthenticatedAccount $actor,
        ?array $known = null,
        string $locale = 'en',
    ): ForegroundNotificationPage;
}
