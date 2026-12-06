<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;

/** The stream belongs to this schedule/room association, not to the reusable location. */
final readonly class ScheduleRoom
{
    public function __construct(public Location $location, public ?string $liveStreamUrl = null)
    {
        if (null !== $liveStreamUrl) {
            new PublicationWebsite($liveStreamUrl);
        }
    }
}
