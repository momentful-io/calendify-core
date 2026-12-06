<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use SensitiveParameter;

/** Stable subject, with no email/username/avatar/roles treated as authority. */
final readonly class ProviderIdentity
{
    public function __construct(
        public string $provider,
        #[SensitiveParameter] private string $subject,
        private ?ProviderEmailEvidence $email = null,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $provider) || '' === $subject
            || !mb_check_encoding(
                $subject,
                'UTF-8',
            )
            || mb_strlen($subject, 'UTF-8') > 255
            || preg_match('/[\x00-\x20\x7f]/u', $subject)) {
            throw new InvalidInput(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function emailEvidence(): ?ProviderEmailEvidence
    {
        return $this->email;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
