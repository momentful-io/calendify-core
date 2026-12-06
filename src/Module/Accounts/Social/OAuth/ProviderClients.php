<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use GuzzleHttp\ClientInterface;
use League\OAuth2\Client\Provider\AbstractProvider;

/** Same trusted endpoints, minimal scopes and credentials in native and optional Symfony composition. @internal */
final class ProviderClients
{
    /** Explicit installed permission profile, never an HTTP callback's scope claim.
     * @return list<string>
     */
    public static function scopes(SocialProviderConfiguration $configuration, bool $identityOnly = false): array
    {
        return match ($configuration->type) {
            SocialProviderType::Google => $configuration->requestEmail && !$identityOnly ? ['openid', 'email']
                : ['openid'],
            SocialProviderType::GitHub => $configuration->requestEmail && !$identityOnly ? ['user:email'] : [],
            SocialProviderType::Facebook => ['public_profile'],
        };
    }

    public static function create(
        SocialProviderConfiguration $configuration,
        ClientInterface $http,
        bool $externalPkce = false,
    ): AbstractProvider {
        $options = $configuration->credentials();
        $collaborators = ['httpClient' => $http];
        $provider = match ($configuration->type) {
            SocialProviderType::Google => new GoogleProvider($options, $collaborators),
            SocialProviderType::GitHub => new GitHubProvider($options, $collaborators),
            SocialProviderType::Facebook => new FacebookProvider(
                $options + ['graphApiVersion' => $configuration->graphVersion, 'fields' => ['id']], $collaborators,
            ),
        };
        if ($externalPkce) {
            $provider->delegatePkceToClient();
        }

        return $provider;
    }
}
