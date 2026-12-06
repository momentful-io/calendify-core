<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use SensitiveParameter;

/** Private verified-exchange result. Missing/unverified evidence is never promoted to true. */
final readonly class ProviderEmailEvidence
{
    public function __construct(
        #[SensitiveParameter] private ?string $email,
        private ?bool $verified,
        private string $source,
    ) {
        if (!\in_array($source, ['google_id_token', 'github_email_api', 'facebook_email_contract', 'unavailable'], true)
            || (true === $verified && (null === $email || 'unavailable' === $source))
            || !self::validAddress($email)) {
            throw new InvalidInput(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    private static function validAddress(#[SensitiveParameter] ?string $email): bool
    {
        return null === $email
            || ('' !== $email && \strlen($email) <= 254
                && mb_check_encoding($email, 'UTF-8')
                && !preg_match('/[\x00-\x20\x7f]/u', $email));
    }

    public function verified(): ?bool
    {
        return $this->verified;
    }

    public function address(): ?string
    {
        return $this->email;
    }

    public function source(): string
    {
        return $this->source;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
