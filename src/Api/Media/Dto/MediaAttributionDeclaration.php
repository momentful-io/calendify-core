<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Exception\InvalidInput;

/** Explicit consent to the minimal public attribution fields; provenance remains Core-owned. */
final readonly class MediaAttributionDeclaration
{
    public function __construct(public string $creator, public string $sourceUrl, bool $confirmed)
    {
        if (!$confirmed) {
            throw new InvalidInput('media.attribution_confirmation_required');
        }
    }
}
