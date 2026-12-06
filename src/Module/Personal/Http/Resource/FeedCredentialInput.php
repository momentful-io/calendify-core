<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

final readonly class FeedCredentialInput
{
    public function __construct(
        public string $kind,
        public ?string $target = null,
        public bool $favoritesOnly = false,
        public ?string $context = null,
        public string $timezone = 'UTC',
        public string $locale = 'en',
        public ?string $expiresAt = null,
    ) {}
}
