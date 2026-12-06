<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;

/** Same first-window/cursor admission for calendar and owner-bound personal reads, before SQL.
 * @internal
 */
final readonly class PageWindowAdmission
{
    public function __construct(private SignedReadCursor $cursors, private int $maxWindowDays) {}

    public function admit(OccurrenceQuery $query, ?DateTimeImmutable $now = null): CalendarPageRequest
    {
        $window = ViewerWindow::create(
            CivilDate::fromString($query->dateFrom),
            CivilDate::fromString($query->dateUntil),
            (new LocalTimeResolver())->timezone($query->timezone),
            $this->maxWindowDays,
        );
        $continuation = null === $query->after ? null : $this->cursors->decode($query->after);

        return new CalendarPageRequest($window, $continuation, $query->pageSize, $query->requiresSelection(), $now);
    }
}
