<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Value\Visibility;

/** An immutable sparse aggregate update with typed field methods. */
final class AccountPatch
{
    /** @var array<string,mixed> */
    private array $changes = [];

    /** Keep construction empty and expose only the typed builder methods. */
    private function __construct() {}

    /** Start an empty aggregate update. */
    public static function empty(): static
    {
        return new static();
    }

    /** Replace the owner display name. */
    public function withDisplayName(string $name): static
    {
        return $this->changed(['displayName' => $name]);
    }

    /** Copy the patch with the selected typed values.
     * @param array<string,mixed> $values
     */
    private function changed(array $values): static
    {
        $next = clone $this;
        $next->changes = array_replace($this->changes, $values);

        return $next;
    }

    /** Select the owner profile audience. */
    public function withProfileVisibility(Visibility|string $visibility): static
    {
        $visibility = $visibility instanceof Visibility ? $visibility->value : $visibility;

        return $this->changed(['profileVisibility' => $visibility]);
    }

    /** Replace the complete owner preference value. */
    public function withPreferences(AccountPreferences $preferences): static
    {
        return $this->changed(['preferences' => $preferences]);
    }

    /** Replace the optional biography. */
    public function withBiography(string $biography): static
    {
        return $this->changed(['biography' => $biography]);
    }

    /** Clear the optional biography. */
    public function withoutBiography(): static
    {
        return $this->changed(['biography' => null]);
    }

    /** Replace the optional website. */
    public function withWebsite(string $website): static
    {
        return $this->changed(['website' => $website]);
    }

    /** Clear the optional website. */
    public function withoutWebsite(): static
    {
        return $this->changed(['website' => null]);
    }

    /** Select the initial fixed public address independently of the login username. */
    public function withPublicSlug(string $slug): static
    {
        return $this->changed(['publicSlug' => $slug]);
    }

    /** Keep an unclaimed address empty, refusing removal of an already fixed address. */
    public function withoutPublicSlug(): static
    {
        return $this->changed(['publicSlug' => null]);
    }

    /** Return the closed field selection for the Core operation.
     * @return array<string,mixed>
     * @internal
     *
     */
    public function values(): array
    {
        return $this->changes;
    }
}
