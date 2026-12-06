<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Doctrine\DBAL\Connection;

/** Internal current authorized source/path plan. Original-slot/provider validity is still temporal work.
 * @internal
 */
final readonly class PersonalReadPlan
{
    /**
     * @param array<string, array<string, mixed>> $publicContents
     * @param array<string, true> $wholePublic
     * @param list<PersonalSelectionSource> $selections
     * @param list<PersonalRunSource> $runs
     * @param array<string, array<string, array<string, mixed>>> $graphs Root key -> actual path -> current readable leaf
     * @param list<string> $directFollows Current roots whose direct fixed contents use ordered source selection
     * @param array<string, string> $graphTimeDigests Per-request semantic edge sets for active run roots
     */
    public function __construct(
        public array $publicContents,
        public array $wholePublic,
        public array $selections,
        public array $runs,
        public array $graphs,
        public PersonalIgnoreSet $ignores,
        public CalendarReadContext $context,
        public Connection $connection,
        public array $graphTimeDigests = [],
        public array $directFollows = [],
    ) {}
}
