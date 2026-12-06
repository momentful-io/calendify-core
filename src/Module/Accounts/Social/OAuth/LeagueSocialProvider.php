<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderAuthorization;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialProvider;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use GuzzleHttp\ClientInterface;
use League\OAuth2\Client\Token\AccessToken;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Throwable;

/** Exchange provider protocol messages. Core binds and consumes state and enforces current local account policy.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class LeagueSocialProvider implements SocialProvider
{
    private ClientInterface $http;

    public function __construct(
        private SocialProviderConfiguration $configuration,
        private ClockInterface $clock,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? OAuthHttp::client();
    }

    public function key(): string
    {
        return $this->configuration->key;
    }

    public function type(): string
    {
        return $this->configuration->type->value;
    }

    public function authorization(
        #[SensitiveParameter] string $state,
        bool $reauthenticate = false,
    ): ProviderAuthorization {
        if (!preg_match('/\A[A-Za-z0-9_-]{43}\z/', $state)) {
            throw new InvalidInput(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $provider = ProviderClients::create($this->configuration, $this->http);
        $nonce = SocialProviderType::Google === $this->configuration->type ? rtrim(
            strtr(base64_encode(random_bytes(32)), '+/', '-_'),
            '=',
        ) : '';
        $parameters = ['state' => $state, 'scope' => ProviderClients::scopes($this->configuration, $reauthenticate)];
        if ('' !== $nonce) {
            $parameters['nonce'] = $nonce;
        }
        if ($reauthenticate && SocialProviderType::Facebook !== $this->configuration->type) {
            $parameters['prompt'] = 'select_account';
        }
        $url = $provider->getAuthorizationUrl($parameters);
        $verifier = $provider->getPkceCode();
        if (!\is_string($verifier)) {
            throw new LogicException('social.pkce_unavailable');
        }

        return new ProviderAuthorization($url, $verifier, $nonce, $reauthenticate);
    }

    public function identity(
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ProviderAuthorization $authorization,
    ): ProviderIdentity {
        if (!preg_match('/\A[A-Za-z0-9._~+\/=-]{1,2048}\z/', $code)
            || !preg_match(
                '/\A[A-Za-z0-9._~-]{43,128}\z/',
                $authorization->verifier(),
            )) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        try {
            return $this->exchange($code, $authorization);
        } catch (Throwable) {
            // Provider/client exceptions may contain access tokens, codes, email or full URLs.
            throw new OperationFailed(
                'social.provider_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    private function exchange(
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ProviderAuthorization $authorization,
    ): ProviderIdentity {
        $provider = ProviderClients::create($this->configuration, $this->http);
        $provider->setPkceCode($authorization->verifier());
        $token = $provider->getAccessToken('authorization_code', ['code' => $code]);
        if (!$token instanceof AccessToken) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return (new ProviderIdentities($this->configuration, $this->http, $this->clock))->resolve(
            $provider,
            $token,
            $authorization->nonce(),
            $authorization->reauthentication(),
        );
    }
}
