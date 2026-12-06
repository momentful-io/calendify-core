<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use GuzzleHttp\ClientInterface;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessToken;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** One stable-subject/ID-token boundary, shared by both maintained transport clients. @internal */
final readonly class ProviderIdentities
{
    public function __construct(
        private SocialProviderConfiguration $configuration,
        private ClientInterface $http,
        private ClockInterface $clock,
    ) {}

    public function resolve(
        AbstractProvider $provider,
        #[SensitiveParameter] AccessToken $token,
        #[SensitiveParameter] string $nonce,
        bool $identityOnly = false,
    ): ProviderIdentity {
        $subject = $provider->getResourceOwner($token)->getId();
        if (!\is_int($subject) && !\is_string($subject)) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        if (SocialProviderType::Google === $this->configuration->type) {
            return $this->google($token, $nonce, (string) $subject, $identityOnly);
        }

        $email = SocialProviderType::GitHub === $this->configuration->type && $this->configuration->requestEmail
        && !$identityOnly
            ? GitHubEmailEvidence::fetch($provider, $token) : null;

        return new ProviderIdentity($this->configuration->key, (string) $subject, $email);
    }

    private function google(
        #[SensitiveParameter] AccessToken $token,
        #[SensitiveParameter] string $nonce,
        string $subject,
        bool $identityOnly,
    ): ProviderIdentity {
        $idToken = $token->getValues()['id_token'] ?? null;
        if (!\is_string($idToken)) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $identity = (new GoogleIdTokens($this->http, $this->clock))->identity(
            $idToken,
            $this->configuration->clientId(),
            $nonce,
            $this->configuration->key,
            $this->configuration->requestEmail && !$identityOnly,
        );
        if (!hash_equals($subject, $identity->subject())) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $identity;
    }
}
