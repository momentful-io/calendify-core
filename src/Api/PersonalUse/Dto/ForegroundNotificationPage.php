<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

/** Current owner's bounded foreground notification results; no background delivery is performed. */
final readonly class ForegroundNotificationPage
{
    /** A complete ephemeral baseline, not a notification history or authentication token.
     * @param list<ForegroundNotification> $items
     * @param list<string> $known
     */
    public function __construct(public array $items, public array $known) {}
}
