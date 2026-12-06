<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Discovery;

/** Core-validated request; section scope/rank cannot be replaced by HTTP input. */
final readonly class SectionRequest
{
    public function __construct(
        public string $section,
        public string $locale,
        public int $pageSize,
        public ?string $cursor = null,
        public ?string $seed = null,
        public ?int $page = null,
    ) {}
}
