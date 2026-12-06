<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Credential;

/** Closed human-authentication purpose that binds a challenge to the operation that may consume it. */
enum CaptchaPurpose: string
{
    case Registration = 'registration';
    case PasswordReset = 'password_reset';
}
