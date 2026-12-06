<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderAuthorization;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialAccountBrowserProvider;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialSignupBrowserProvider;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use GuzzleHttp\ClientInterface;
use KnpU\OAuth2ClientBundle\Client\OAuth2PKCEClient;
use League\OAuth2\Client\Token\AccessToken;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/** Optional Symfony composition. KnpU performs PKCE and state exchange; Core enforces stable identity and account policy.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class KnpSocialProvider implements SocialSignupBrowserProvider, SocialAccountBrowserProvider
{
    private ClientInterface $http;
    private OAuth2PKCEClient $client;
    private string $binding;

    public function __construct(
        private SocialProviderConfiguration $configuration,
        private RequestStack $requests,
        private ClockInterface $clock,
        private int $lifetimeSeconds = 300,
        ?ClientInterface $http = null,
        string $context = 'native',
    ) {
        if (!class_exists(OAuth2PKCEClient::class)) {
            throw new LogicException('social.symfony_client_required');
        }
        if ($lifetimeSeconds < 30 || $lifetimeSeconds > 900 || !preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $context)) {
            throw new InvalidInput(
                'social.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        // This transient fingerprint is deliberately independent of persistent account/link identity.
        $this->binding = hash('sha256', implode("\0", [
            $context,
            $configuration->key,
            $configuration->type->value,
            $configuration->clientId(),
            $configuration->redirectUri,
            $configuration->graphVersion ?? '',
            $configuration->requestEmail ? 'email' : 'identity',
        ]));
        $this->http = $http ?? OAuthHttp::client();
        $this->client = new OAuth2PKCEClient(
            ProviderClients::create($configuration, $this->http, externalPkce: true),
            $requests,
        );
    }

    public function type(): string
    {
        return $this->configuration->type->value;
    }

    public function authorization(
        #[SensitiveParameter] string $state,
        bool $reauthenticate = false,
    ): ProviderAuthorization {
        return $this->authorize($state, $reauthenticate, false);
    }

    private function authorize(
        #[SensitiveParameter] string $state,
        bool $reauthenticate,
        bool $signupAdmitted,
        #[SensitiveParameter] string $intent = '',
    ): ProviderAuthorization {
        if (!preg_match('/\A[A-Za-z0-9_-]{43}\z/', $state)) {
            throw new InvalidInput(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $this->request();
        $nonce = SocialProviderType::Google === $this->configuration->type ? rtrim(
            strtr(base64_encode(random_bytes(32)), '+/', '-_'),
            '=',
        ) : '';
        $options = ['state' => $state];
        if ('' !== $nonce) {
            $options['nonce'] = $nonce;
        }
        if ($reauthenticate && SocialProviderType::Facebook !== $this->configuration->type) {
            $options['prompt'] = 'select_account';
        }
        $url = $this->client
            ->redirect(ProviderClients::scopes($this->configuration, $reauthenticate), $options)->getTargetUrl();
        $verifier = $this->request()->getSession()->get(OAuth2PKCEClient::VERIFIER_KEY);
        if (!\is_string($verifier)) {
            throw new LogicException('social.pkce_unavailable');
        }
        $authorization = new ProviderAuthorization($url, $verifier, $nonce, $reauthenticate, $signupAdmitted, $intent);
        $this->state()->remember($this->key(), $authorization);

        return $authorization;
    }

    private function request(): Request
    {
        $request = $this->requests->getCurrentRequest();
        if (null === $request || !$request->hasSession() || !$request->isSecure()) {
            throw new OperationFailed(
                'social.protected_request_required',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $request;
    }

    private function state(): BrowserProviderState
    {
        return new BrowserProviderState(
            $this
                ->request()->getSession(), $this->clock, $this->lifetimeSeconds, $this->binding,
        );
    }

    public function key(): string
    {
        return $this->configuration->key;
    }

    public function authorizationForSignup(#[SensitiveParameter] string $state): ProviderAuthorization
    {
        return $this->authorize($state, false, true);
    }

    public function authorizationForAccount(
        #[SensitiveParameter] string $state,
        #[SensitiveParameter] string $intent,
    ): ProviderAuthorization {
        if (!preg_match('/\A[0-9a-f-]{36}\.[A-Za-z0-9_-]{43}\z/', $intent)) {
            throw new InvalidInput(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $this->authorize($state, true, false, $intent);
    }

    public function pendingAuthorization(): ProviderAuthorization
    {
        return $this->state()->pending($this->key());
    }

    public function identity(
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ProviderAuthorization $authorization,
    ): ProviderIdentity {
        try {
            $state = $this->state();
            $state->consume($this->key(), $authorization, $this->request(), $code);
            try {
                if (!preg_match('/\A[A-Za-z0-9._~+\/=-]{1,2048}\z/', $code)) {
                    throw new OperationFailed(
                        'social.invalid_identity',
                        failureKind: FailureKind::Authentication,
                        failureCode: 'authentication.invalid',
                    );
                }
                $token = $this->client->getAccessToken();
                if (!$token instanceof AccessToken) {
                    throw new OperationFailed(
                        'social.invalid_identity',
                        failureKind: FailureKind::Authentication,
                        failureCode: 'authentication.invalid',
                    );
                }

                return (new ProviderIdentities($this->configuration, $this->http, $this->clock))
                    ->resolve(
                        $this->client->getOAuth2Provider(),
                        $token,
                        $authorization->nonce(),
                        $authorization->reauthentication(),
                    );
            } finally {
                $state->discard();
            }
        } catch (Throwable) {
            throw new OperationFailed(
                'social.provider_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }
}
