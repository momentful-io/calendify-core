<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;

/** Operator settings only; never derived from request input. */
final readonly class CaptchaConfiguration
{
    public function __construct(
        public bool $registration = false,
        public bool $passwordReset = false,
        public int $lifetimeSeconds = 300,
    ) {
        if ($lifetimeSeconds < 30 || $lifetimeSeconds > 900) {
            throw new InvalidInput(
                'captcha.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    public function required(CaptchaPurpose $purpose): bool
    {
        return CaptchaPurpose::Registration === $purpose ? $this->registration : $this->passwordReset;
    }
}
