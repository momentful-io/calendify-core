<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaAttributionDeclaration;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Value\RightsDeclaration;

/** Sparse metadata edit; original bytes and original provenance stay immutable. */
final class MediaPatchInput
{
    public RightsDeclaration $rights;
    /** Null clears the query locale (default en); an object replaces its explicit locale. */
    public ?MediaTextInput $text;
    public MediaAttributionInput $attribution;

    /** Translate initialized JSON members into the media asset's typed patch. */
    public function definition(string $locale = 'en'): MediaPatch
    {
        $patch = MediaPatch::empty();
        if (isset($this->rights)) {
            $patch = $patch->withRights($this->rights);
        }
        if (array_key_exists('text', get_object_vars($this))) {
            $patch = null === $this->text ? $patch->withoutText($locale) : $patch->withText($this->text->value());
        }
        if (isset($this->attribution)) {
            $patch = $patch->withAttribution(
                new MediaAttributionDeclaration(
                    $this->attribution->creator,
                    $this->attribution->sourceUrl,
                    $this->attribution->confirmed,
                ),
            );
        }

        return $patch;
    }
}
