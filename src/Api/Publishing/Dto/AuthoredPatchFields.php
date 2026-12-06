<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Publication\PublishingState;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use SensitiveParameter;

/** Common authored fields with an immutable, closed public builder surface. */
trait AuthoredPatchFields
{
    /** @var array<string,mixed> */
    private array $changes = [];

    /** Bind an empty patch to the stored translation being edited. */
    private function __construct(public readonly string $locale)
    {
        if (strlen($locale) > 35 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)) {
            throw new InvalidInput('publication.invalid_patch');
        }
    }

    /** Start an empty patch for one authored language. */
    public static function in(string $locale): static
    {
        return new static($locale);
    }

    /** Select an existing main collection without altering membership. */
    public function withMainCollection(Identity $collection): static
    {
        return $this->changed(['mainCollection' => $collection]);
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

    /** Clear the optional main collection. */
    public function withoutMainCollection(): static
    {
        return $this->changed(['mainCollection' => null]);
    }

    /** Replace the localized title while preserving omitted text. */
    public function withTitle(string $title): static
    {
        return $this->changed(['title' => $title]);
    }

    /** Replace the localized summary, including an explicit empty string. */
    public function withSummary(string $summary): static
    {
        return $this->changed(['summary' => $summary]);
    }

    /** Clear the localized summary. */
    public function withoutSummary(): static
    {
        return $this->changed(['summary' => null]);
    }

    /** Replace the localized body, including an explicit empty string. */
    public function withBody(string $body): static
    {
        return $this->changed(['body' => $body]);
    }

    /** Clear the localized body. */
    public function withoutBody(): static
    {
        return $this->changed(['body' => null]);
    }

    /** Replace the complete installed-type payload without decoding its opaque values. */
    public function withPayload(#[SensitiveParameter] string $payload): static
    {
        return $this->changed(['payload' => $payload]);
    }

    /** Select the object's explicit audience. */
    public function withVisibility(Visibility|string $visibility): static
    {
        $visibility = $visibility instanceof Visibility ? $visibility : Visibility::tryFrom($visibility);
        if (null === $visibility) {
            throw new InvalidInput('publication.invalid_state');
        }

        return $this->changed(['visibility' => $visibility->value]);
    }

    /** Select the object's release state. */
    public function withState(PublishingState|string $state): static
    {
        $state = $state instanceof PublishingState ? $state : PublishingState::tryFrom($state);
        if (null === $state) {
            throw new InvalidInput('publication.invalid_state');
        }

        return $this->changed(['state' => $state->value]);
    }

    /** Clear all category assignments. */
    public function withoutCategories(): static
    {
        return $this->withCategories(new CategorySelection());
    }

    /** Replace the category selection with typed vocabulary identities. */
    public function withCategories(CategorySelection $categories): static
    {
        return $this->changed(['categories' => $categories]);
    }

    /** Select explicit main-audience inheritance behavior. */
    public function withInheritanceMode(string $mode): static
    {
        if (!in_array($mode, ['normal', 'follow_main', 'locked'], true)) {
            throw new InvalidInput('publication.invalid_visibility_inheritance');
        }

        return $this->changed(['inheritanceMode' => $mode]);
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
