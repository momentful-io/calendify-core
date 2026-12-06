<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** No title/body/payload or other accounts' state. */
final readonly class PublicationStatus
{
    public function __construct(
        public Identity $id,
        public string $state,
        public string $moderationState,
        public string $version,
        public ?bool $discoveryEligible = null,
    ) {}
}
