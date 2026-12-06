<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** Public configured source metadata; no app credentials, account identity or handler class. */
final readonly class SocialProviderView
{
    public function __construct(
        public string $key,
        public string $type,
        public bool $signupEnabled = false,
        public string $signupEmailPolicy = 'defer',
        public bool $signupCaptchaRequired = false,
    ) {
        foreach ([$key, $type] as $value) {
            if (!preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $value)) {
                throw new InvalidInput(
                    'social.invalid_configuration',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
        }
        if (!\in_array($signupEmailPolicy, ['defer', 'require_verified'], true)) {
            throw new InvalidInput(
                'social.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }
}
