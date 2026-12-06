<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;

/** Sparse collection fields, separate from memberships, media uses and room associations. */
final class CollectionPatch
{
    use AuthoredPatchFields;

    /** Rename the publisher-local speaking address while retaining the collection UUID. */
    public function withSlug(string $slug): static
    {
        if (!preg_match(PublicationDraft::SLUG_PATTERN, $slug)) {
            throw new InvalidInput('publication.invalid_patch');
        }

        return $this->changed(['slug' => $slug]);
    }

    /** Select whether supported audience writes propagate to eligible descendants. */
    public function withPropagateVisibility(bool $propagate): static
    {
        return $this->changed(['propagateVisibility' => $propagate]);
    }
}
