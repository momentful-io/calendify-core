<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use SensitiveParameter;

/** Trusted operator configuration. A stable namespace must retain its original provider app. */
final readonly class SocialProviderConfiguration
{
    public function __construct(
        public string $key,
        public SocialProviderType $type,
        #[SensitiveParameter] private string $clientId,
        #[SensitiveParameter] private string $clientSecret,
        public string $redirectUri,
        public ?string $graphVersion = null,
        public bool $requestEmail = false,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $key) || !$this->validCredential($clientId, 512)
            || !$this->validCredential($clientSecret, 2048)
            || !$this->validRedirect($redirectUri)) {
            throw new InvalidInput(
                'social.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        if (SocialProviderType::Facebook === $type ? !preg_match(
            '/\Av[1-9][0-9]{0,2}\.[0-9]{1,2}\z/',
            $graphVersion ?? '',
        ) : null !== $graphVersion) {
            throw new InvalidInput(
                'social.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        if (SocialProviderType::Facebook === $type && $requestEmail) {
            throw new InvalidInput('social.email_evidence_unavailable');
        }
    }

    private function validCredential(#[SensitiveParameter] string $value, int $limit): bool
    {
        return '' !== $value && \strlen($value) <= $limit && !preg_match('/[\x00-\x20\x7f]/', $value);
    }

    private function validRedirect(string $uri): bool
    {
        if (\strlen($uri) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)
            || false === filter_var(
                $uri,
                \FILTER_VALIDATE_URL,
            )) {
            return false;
        }
        $parts = parse_url($uri);

        return \is_array($parts) && 'https' === ($parts['scheme'] ?? null) && isset($parts['host'])
            && [] === array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts));
    }

    /** @return array{clientId: string, clientSecret: string, redirectUri: string} Secrets: trusted composition only. */
    public function credentials(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientSecret' => $this->clientSecret,
            'redirectUri' => $this->redirectUri,
        ];
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    /** Trusted composition keeps the same app and persistent identity namespace across delivery callbacks. */
    public function withRedirect(string $redirectUri): self
    {
        return new self(
            $this->key,
            $this->type,
            $this->clientId,
            $this->clientSecret,
            $redirectUri,
            $this->graphVersion,
            $this->requestEmail,
        );
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
