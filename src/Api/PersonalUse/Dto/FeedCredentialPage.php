<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current owner's feed-credential metadata results; stored credential secrets are never returned. */
final readonly class FeedCredentialPage
{
    /** @param list<FeedCredential> $items */
    public function __construct(public array $items, public ?Identity $nextAfter) {}
}
