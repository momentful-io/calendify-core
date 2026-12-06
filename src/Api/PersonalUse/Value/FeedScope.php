<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Value;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Time\LocalTimeResolver;

/** Exactly one read source; preferences never grant access or widen a fixed favorite/context scope. */
final readonly class FeedScope
{
    public function __construct(
        public string $kind,
        public ?Identity $target = null,
        public bool $favoritesOnly = false,
        public ?Identity $context = null,
        public string $timezone = 'UTC',
        public string $locale = 'en',
    ) {
        if (!\in_array($kind, ['collection', 'content', 'programme_run', 'agenda'], true)
            || ('agenda' === $kind) !== (null === $target)
            || ($favoritesOnly && 'collection' !== $kind)
            || (null !== $context && 'agenda' !== $kind)
            || \strlen($locale) > 35
            || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)) {
            throw new InvalidInput('feed.invalid_scope');
        }
        (new LocalTimeResolver())->timezone($timezone);
    }
}
