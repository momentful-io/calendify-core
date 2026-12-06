<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess\Dto;

use SensitiveParameter;

/** Private exchange state; never an HTTP resource or automatically serialized credential. */
final readonly class ProviderAuthorization
{
    public function __construct(
        #[SensitiveParameter] private string $url,
        #[SensitiveParameter] private string $verifier,
        #[SensitiveParameter] private string $nonce = '',
        private bool $reauthentication = false,
        private bool $signupAdmitted = false,
        #[SensitiveParameter] private string $accountIntent = '',
    ) {}

    public function url(): string
    {
        return $this->url;
    }

    public function verifier(): string
    {
        return $this->verifier;
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    public function reauthentication(): bool
    {
        return $this->reauthentication;
    }

    public function signupAdmitted(): bool
    {
        return $this->signupAdmitted;
    }

    public function accountIntent(): string
    {
        return $this->accountIntent;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
