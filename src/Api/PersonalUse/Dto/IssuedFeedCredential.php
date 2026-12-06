<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\PersonalUse\Value\FeedSecret;

/** One-time credential delivery result plus public management metadata; keep the secret out of URLs and logs. */
final readonly class IssuedFeedCredential
{
    public function __construct(public FeedCredential $credential, public FeedSecret $secret) {}
}
