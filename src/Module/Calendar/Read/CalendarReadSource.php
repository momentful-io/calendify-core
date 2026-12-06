<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Closure;
use DateTimeImmutable;

/** @internal Comparison sources share the same authorized temporal consumer. */
interface CalendarReadSource
{
    /** Defaults, authorization, selection and hydration share one ordinary view.
     * @template T
     *
     * @param Closure():T $read
     *
     * @return T
     */
    public function display(?AuthenticatedAccount $actor, Closure $read): mixed;

    /** Optional collection defaults require current root authority; one request time covers selection/presentation.
     * @return array{OccurrenceQuery,DateTimeImmutable,?CalendarPreparationScope}
     */
    public function prepareQuery(?AuthenticatedAccount $actor, Identity $root, OccurrenceQuery $query): array;

    /** Current known-root metadata and optional complete authored envelope, before temporal selection.
     * @return array{kind:string,type:string,bounds:array{string,string}|null,now:DateTimeImmutable}
     */
    public function exportScope(
        ?AuthenticatedAccount $actor,
        Identity $root,
        string $timezone,
        bool $sourceScope,
        bool $rolling,
        ?Closure $guard = null,
    ): array;

    /**
     * @template T
     *
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return T
     */
    public function consume(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ReadWindow $window,
        Closure $consume,
        bool $captureContext = true,
        ?CalendarPageRequest $page = null,
        ?CalendarPreparationScope $admission = null,
    ): mixed;
}
