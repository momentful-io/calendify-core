<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

/** Own exact state and separately identified whole-publication state; no subscription inference. */
final readonly class PersonalMarkState
{
    public function __construct(
        public bool $favorite = false,
        public bool $ignored = false,
        public bool $publicationFavorite = false,
        public bool $publicationIgnored = false,
    ) {}
}
