<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;

/** Typed content columns; editorial publication state and moderation remain separate. */
final readonly class ContentDetails
{
    public function __construct(public string $eventStatus = 'scheduled', public ?string $spokenLocale = null)
    {
        if (!\in_array(
            $eventStatus,
            ['tentative', 'scheduled', 'postponed', 'rescheduled', 'movedOnline', 'cancelled'],
            true,
        )
            || (null !== $spokenLocale
            && (!preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $spokenLocale)
                || \strlen($spokenLocale) > 35))) {
            throw new InvalidInput('publication.invalid_content_details');
        }
    }

    /** @return array{event_status: string, spoken_locale: ?string} */
    public function columns(): array
    {
        return ['event_status' => $this->eventStatus, 'spoken_locale' => $this->spokenLocale];
    }
}
