<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use DateTimeImmutable;
use SensitiveParameter;

/** Outbound mail data stays inside the installed local delivery adapter. */
final readonly class ConfirmationMessage
{
    public function __construct(
        #[SensitiveParameter] public string $email,
        #[SensitiveParameter] public ConfirmationToken $token,
        public DateTimeImmutable $expiresAt,
        public string $purpose = 'confirm',
    ) {
        if (!\in_array($purpose, ['confirm', 'reset', 'email-change'], true)) {
            throw new InvalidInput('confirmation.invalid_purpose');
        }
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
