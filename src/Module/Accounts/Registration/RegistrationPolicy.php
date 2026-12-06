<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Registration;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Module\Accounts\Authentication\PasswordBlocklist;
use Calendify\Core\Module\Accounts\Authentication\PasswordPolicy;
use SensitiveParameter;

/** Trusted installation configuration, never populated from an HTTP payload.
 * @internal
 */
final readonly class RegistrationPolicy
{
    private PasswordPolicy $passwords;
    private RegistrationIdentityPolicy $identities;

    /**
     * @param list<string> $blockedPasswords Additional blocked words; requires a corpus when empty
     * @param list<string> $allowedEmailHosts Canonical IDNA ASCII domains; empty means unrestricted
     * @param list<string> $blockedEmailHosts
     * @param list<string> $blockedUsernameFragments ASCII case-insensitive fragments
     * @param list<string> $contextWords Installation/product password words
     */
    public function __construct(
        array $blockedPasswords,
        private bool $enabled = true,
        array $allowedEmailHosts = [],
        array $blockedEmailHosts = [],
        array $blockedUsernameFragments = [],
        ?PasswordBlocklist $passwordCorpus = null,
        array $contextWords = ['calendify', 'momentful'],
    ) {
        $this->identities = new RegistrationIdentityPolicy(
            $allowedEmailHosts,
            $blockedEmailHosts,
            $blockedUsernameFragments,
        );
        $this->passwords = new PasswordPolicy($blockedPasswords, $contextWords, $passwordCorpus);
    }

    /** @return array{username: string, email: string} */
    public function validate(#[SensitiveParameter] RegistrationInput $input): array
    {
        $this->assertEnabled();
        $username = $this->usernameKey($input->username);
        $email = $this->emailKey($input->email);
        $this->passwords->validate($input->password(), $username, $email);

        return ['username' => $username, 'email' => $email];
    }

    public function assertEnabled(): void
    {
        if (!$this->enabled) {
            throw new OperationFailed('registration.disabled');
        }
    }

    /** Shared policy also applies when local registration is disabled for identity editing. */
    public function usernameKey(string $display): string
    {
        return $this->identities->usernameKey($display);
    }

    public function emailKey(#[SensitiveParameter] string $display): string
    {
        return $this->identities->emailKey($display);
    }
}
