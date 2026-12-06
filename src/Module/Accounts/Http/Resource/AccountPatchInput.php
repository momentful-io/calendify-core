<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;

/** Omitted members remain unchanged; optional fields can be explicitly cleared. */
final class AccountPatchInput
{
    public string $displayName;
    public string $profileVisibility;
    public AccountPreferences $preferences;
    public ?string $biography;
    public ?string $website;
    public ?string $publicSlug;

    /** Translate initialized JSON members into the account's typed patch. */
    public function definition(): AccountPatch
    {
        $patch = AccountPatch::empty();
        $fields = get_object_vars($this);
        if (isset($this->displayName)) {
            $patch = $patch->withDisplayName($this->displayName);
        }
        if (isset($this->profileVisibility)) {
            $patch = $patch->withProfileVisibility($this->profileVisibility);
        }
        if (isset($this->preferences)) {
            $patch = $patch->withPreferences($this->preferences);
        }

        return $this->profilePatch($patch, $fields);
    }

    /** Apply the initialized optional profile fields, preserving explicit clearing.
     * @param array<string,mixed> $fields
     */
    private function profilePatch(AccountPatch $patch, array $fields): AccountPatch
    {
        if (array_key_exists('biography', $fields)) {
            $patch = null === $this->biography ? $patch->withoutBiography() : $patch->withBiography($this->biography);
        }
        if (array_key_exists('website', $fields)) {
            $patch = null === $this->website ? $patch->withoutWebsite() : $patch->withWebsite($this->website);
        }

        if (array_key_exists('publicSlug', $fields)) {
            $patch = null === $this->publicSlug
                ? $patch->withoutPublicSlug()
                : $patch->withPublicSlug(
                    $this->publicSlug,
                );
        }

        return $patch;
    }
}
