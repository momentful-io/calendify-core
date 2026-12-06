<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use SensitiveParameter;

/** Human registration request input; Core validates credentials, installed policy and address limits. */
final readonly class RegistrationInput
{
    public function __construct(
        public string $username,
        #[SensitiveParameter] public string $email,
        #[SensitiveParameter] private string $password,
        #[SensitiveParameter] public ?CaptchaAnswer $captcha = null,
    ) {}

    public function password(): string
    {
        return $this->password;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
