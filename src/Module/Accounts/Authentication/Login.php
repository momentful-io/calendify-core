<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Shared\Security\SecurityLimits;
use DomainException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * @internal
 */
final readonly class Login
{
    public function __construct(
        private LoginWorkflow $workflow,
        private PasswordHasherInterface $hasher,
        private SecurityLimits $limits,
        private ClockInterface $clock,
        #[SensitiveParameter] private string $dummyHash,
    ) {
        if ('' === $dummyHash) {
            throw new InvalidInput('authentication.dummy_hash_required');
        }
    }

    public function password(
        #[SensitiveParameter] string $identifier,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
    ): AuthenticatedAccount {
        $candidate = $this->workflow->candidate($identifier);
        $key = null === $candidate
            ? 'missing:' . hash('sha256', substr($identifier, 0, 1024))
            : 'account:' . bin2hex(
                (string) $candidate['public_uuid'],
            );
        try {
            $this->limits->login($address, $key);
        } catch (LimitExceeded $failure) {
            $this->workflow->failed('limited', $this->clock->now());
            throw $failure;
        }
        $hash = $this->verifiedHash($candidate, $password);
        $replacement = $this->hasher->needsRehash($hash) ? $this->hasher->hash($password) : null;
        try {
            $actor = $this->workflow->complete($candidate, $replacement, $this->clock->now());
        } catch (DomainException $failure) {
            $this->workflow->failed(
                match ($failure->getMessage()) {
                    'authentication.blocked' => 'blocked',
                    'authentication.not_active' => 'not_active',
                    default => 'invalid',
                },
                $this->clock->now(),
            );
            throw $failure;
        }
        $this->limits->loginSucceeded($key);

        return $actor;
    }

    /**
     * @param array<string, mixed>|null $candidate
     *
     * @phpstan-assert array<string, mixed> $candidate
     */
    private function verifiedHash(?array $candidate, #[SensitiveParameter] string $password): string
    {
        $hash = null === $candidate || !\is_string($candidate['password_hash']) ? $this->dummyHash
            : $candidate['password_hash'];
        try {
            $verified = $this->hasher->verify($hash, $password);
        } catch (InvalidPasswordException) {
            $verified = false;
        }
        if (!$verified || null === $candidate || null === $candidate['password_hash']) {
            $this->workflow->failed('invalid', $this->clock->now());
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $hash;
    }
}
