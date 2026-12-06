<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;

/** Trusted installation policy, never accepted from signup/login input. */
final readonly class SocialSignupConfiguration
{
    /** @var array<string, SocialEmailPolicy> */
    private array $providerEmailPolicies;

    /** @param array<array-key, mixed> $providerEmailPolicies */
    public function __construct(
        public bool $enabled = false,
        public SocialEmailPolicy $emailPolicy = SocialEmailPolicy::Defer,
        array $providerEmailPolicies = [],
    ) {
        if (\count($providerEmailPolicies) > 32) {
            throw new InvalidInput(
                'social.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $validated = [];
        foreach ($providerEmailPolicies as $key => $policy) {
            if (!\is_string($key) || !preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $key)
                || !$policy instanceof SocialEmailPolicy) {
                throw new InvalidInput(
                    'social.invalid_configuration',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $validated[$key] = $policy;
        }
        $this->providerEmailPolicies = $validated;
    }

    public function emailPolicyFor(string $provider): SocialEmailPolicy
    {
        return $this->providerEmailPolicies[$provider] ?? $this->emailPolicy;
    }
}
