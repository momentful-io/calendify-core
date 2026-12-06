<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Configuration;

/** Trusted registration settings; admission and password policy remain in the existing implementation. */
final readonly class RegistrationConfiguration
{
    /** @param list<string> $blockedPasswords
     * @param list<string> $allowedEmailHosts
     * @param list<string> $blockedEmailHosts
     * @param list<string> $blockedUsernameFragments
     * @param list<string> $contextWords
     */
    public function __construct(
        public array $blockedPasswords = [],
        public bool $acceptRequests = true,
        public array $allowedEmailHosts = [],
        public array $blockedEmailHosts = [],
        public array $blockedUsernameFragments = [],
        public array $contextWords = ['calendify', 'momentful'],
    ) {}
}
