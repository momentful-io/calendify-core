<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Social;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/** Existing random token syntax with a separate digest domain; explicit reveal only. */
final readonly class ProviderReauthenticationToken
{
    public Identity $selector;

    private function __construct(#[SensitiveParameter] private ConfirmationToken $token)
    {
        $this->selector = $token->selector;
    }

    public static function issue(): self
    {
        return new self(ConfirmationToken::issue());
    }

    public static function parse(#[SensitiveParameter] string $wire): self
    {
        try {
            return new self(ConfirmationToken::parse($wire));
        } catch (InvalidArgumentException) {
            throw new InvalidInput(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    public function reveal(): string
    {
        return $this->token->reveal();
    }

    public function digest(): string
    {
        return hash('sha256', "calendify.provider-proof.v1\0" . $this->token->digest(), true);
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('credential.serialization_forbidden');
    }
}
