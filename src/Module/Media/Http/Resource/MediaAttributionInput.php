<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/** Only declared public fields and explicit consent, never a provenance/schema/owner override. */
final readonly class MediaAttributionInput
{
    #[Assert\IsTrue]
    public bool $confirmed;

    public function __construct(
        #[Assert\Length(max: 255)] public string $creator,
        #[Assert\Length(max: 2048)] public string $sourceUrl,
        mixed $confirmed = false,
    ) {
        // Constructor invocation must never turn a truthy wire string/array into consent.
        // The closed XML codec first maps only actual XML boolean literals to bool.
        $this->confirmed = true === $confirmed;
    }
}
