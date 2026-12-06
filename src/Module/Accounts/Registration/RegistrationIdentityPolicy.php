<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Registration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use SensitiveParameter;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validation;

/** Trusted shared local identity policy; no password or provider claim is an identity link. @internal */
final readonly class RegistrationIdentityPolicy
{
    /** @param list<string> $allowedEmailHosts
     * @param list<string> $blockedEmailHosts
     * @param list<string> $blockedUsernameFragments
     */
    public function __construct(
        private array $allowedEmailHosts = [],
        private array $blockedEmailHosts = [],
        private array $blockedUsernameFragments = [],
    ) {
        if (\in_array('', $blockedUsernameFragments, true)) {
            throw new InvalidInput('registration.invalid_policy');
        }
    }

    /** Shared handle policy for local/social registration and an authenticated identity change. */
    public function usernameKey(string $display): string
    {
        if (!preg_match('/\A[A-Za-z0-9]{1,64}\z/', $display)) {
            throw new InvalidInput('registration.invalid_username');
        }
        $username = (new AccountKeys())->username($display);
        foreach ($this->blockedUsernameFragments as $fragment) {
            if (str_contains($username, strtolower($fragment))) {
                throw new InvalidInput('registration.blocked_username');
            }
        }

        return $username;
    }

    public function emailKey(#[SensitiveParameter] string $display): string
    {
        $key = (new AccountKeys())->email($display);
        $this->validateEmail($display, $key);

        return $key;
    }

    private function validateEmail(#[SensitiveParameter] string $display, #[SensitiveParameter] string $key): void
    {
        if (mb_strlen($display, 'UTF-8') > 254
            || \count(Validation::createValidator()->validate($key, new Email())) > 0) {
            throw new InvalidInput('registration.invalid_email');
        }
        $domain = substr($key, (int) strrpos($key, '@') + 1);
        if (([] !== $this->allowedEmailHosts && !\in_array($domain, $this->allowedEmailHosts, true))
            || \in_array($domain, $this->blockedEmailHosts, true)) {
            throw new InvalidInput('registration.blocked_email_host');
        }
    }

    /** A configured domain restriction cannot be bypassed by withholding contact evidence. */
    public function requiresVerifiedContact(): bool
    {
        return [] !== $this->allowedEmailHosts || [] !== $this->blockedEmailHosts;
    }
}
