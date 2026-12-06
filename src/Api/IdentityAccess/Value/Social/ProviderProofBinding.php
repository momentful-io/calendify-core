<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Social;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Minimal private SQL proof witness. Never an anonymous session or HTTP input DTO. */
final readonly class ProviderProofBinding
{
    public function __construct(
        public SensitiveAccountAction $purpose,
        public string $provider,
        public Identity $link,
        #[SensitiveParameter] public string $subjectHash,
        public ?Identity $family,
        public string $accountVersion,
        public bool $ready = false,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $provider) || !preg_match('/\A[a-f0-9]{64}\z/', $subjectHash)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/', $accountVersion)) {
            throw new InvalidInput(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
