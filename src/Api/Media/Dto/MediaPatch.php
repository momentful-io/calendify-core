<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Media\Value\RightsDeclaration;

/** An immutable sparse aggregate update with typed field methods. */
final class MediaPatch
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

    /** Replace the explicit usage-rights declaration. */
    public function withRights(RightsDeclaration $rights): static
    {
        return $this->changed(['rights' => $rights]);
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

    /** Replace the complete localized default-text value. */
    public function withText(MediaText $text): static
    {
        return $this->changed(['text' => $text]);
    }

    /** Clear the localized default text to inherited values. */
    public function withoutText(string $locale): static
    {
        return $this->changed(['text' => new MediaText($locale)]);
    }

    /** Replace the consented public attribution declaration. */
    public function withAttribution(MediaAttributionDeclaration $attribution): static
    {
        return $this->changed(['attribution' => $attribution]);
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
