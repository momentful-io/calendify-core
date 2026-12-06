<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Preferences;

use Calendify\Core\Api\Exception\InvalidInput;
use DateTimeZone;

/** Account-wide defaults; device overrides never grant access or change authored time. */
final readonly class AccountPreferences
{
    public function __construct(
        public string $locale = 'en',
        public string $timezone = 'UTC',
        public string $theme = 'system',
        public string $view = 'stream',
        public int $weekStartsOn = 1,
        public bool $publicationNotifications = false,
        public bool $reminderNotifications = false,
        public bool $systemNotifications = false,
    ) {
        if (\strlen($locale) > 35 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
            || !\in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || !\in_array($theme, ['light', 'dark', 'system'], true)
            || !\in_array($view, ['stream', 'list', 'grid', 'calendar'], true)
            || $weekStartsOn < 0
            || $weekStartsOn > 6) {
            throw new InvalidInput('account.invalid_preferences');
        }
    }
}
