<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use SensitiveParameter;

/** Shared new-password admission policy; login always verifies the unchanged original bytes.
 * @internal
 */
final readonly class PasswordPolicy
{
    /** @var array<string, true> */
    private array $blockedPasswords;

    /**
     * @param list<string> $blockedPasswords Additional local exact words, or an explicit synthetic test corpus
     * @param list<string> $contextWords Installation/product words; compare simple number/symbol adornments too
     */
    public function __construct(
        array $blockedPasswords,
        private array $contextWords = ['calendify', 'momentful'],
        private ?PasswordBlocklist $corpus = null,
    ) {
        if (([] === $blockedPasswords && null === $corpus) || \in_array('', $blockedPasswords, true)
            || \in_array(
                '',
                $contextWords,
                true,
            )) {
            throw new InvalidInput('registration.invalid_policy');
        }
        $this->blockedPasswords = array_fill_keys(array_map(mb_strtolower(...), $blockedPasswords), true);
    }

    public function validate(
        #[SensitiveParameter] string $password,
        string $username,
        #[SensitiveParameter] string $email,
    ): void {
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 8 || \strlen($password) > 1024
            || str_contains($password, "\0")) {
            throw new InvalidInput('registration.invalid_password');
        }
        $folded = mb_strtolower($password, 'UTF-8');
        $localPart = explode('@', $email, 2)[0];
        if (isset($this->blockedPasswords[$folded]) || $this->corpus?->contains($password)
            || $folded === mb_strtolower($email, 'UTF-8')
            || $this->matchesContext($folded, [$username, $localPart, ...$this->contextWords])) {
            throw new InvalidInput('registration.common_password');
        }
    }

    /** @param list<string> $words */
    private function matchesContext(#[SensitiveParameter] string $folded, #[SensitiveParameter] array $words): bool
    {
        // Comparison only: do not trim, normalize or otherwise alter the password being hashed.
        $letters = preg_replace('/[\p{N}\p{P}\p{Z}\p{S}]/u', '', $folded);
        foreach ($words as $word) {
            $context = preg_replace('/[\p{N}\p{P}\p{Z}\p{S}]/u', '', mb_strtolower($word, 'UTF-8'));
            if ('' !== $context && $letters === $context) {
                return true;
            }
        }

        return false;
    }
}
