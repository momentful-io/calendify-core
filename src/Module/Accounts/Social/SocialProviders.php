<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;

/** One validated configured-provider map shared by signin and account-proof operations. @internal */
final readonly class SocialProviders
{
    /** @var array<string, SocialBrowserProvider> */
    private array $providers;

    /** @param iterable<SocialBrowserProvider> $providers */
    public function __construct(iterable $providers = [])
    {
        $registered = [];
        foreach ($providers as $provider) {
            $key = $provider->key();
            if (!preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $key) || isset($registered[$key])
                || \count($registered) >= 32) {
                throw new InvalidInput(
                    'social.invalid_configuration',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $registered[$key] = $provider;
        }
        $this->providers = $registered;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->providers);
    }

    /** @return array<string, SocialBrowserProvider> */
    public function all(): array
    {
        return $this->providers;
    }

    public function get(string $key): SocialBrowserProvider
    {
        return $this->providers[$key] ?? throw new OperationFailed(
            'social.provider_not_enabled',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        );
    }
}
