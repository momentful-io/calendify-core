<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;

/** Internal owned authored reason; target visibility/run/path eligibility is still required.
 * @internal
 */
final readonly class PersonalSelectionSource
{
    public function __construct(
        public string $kind,
        public string $publicationKey,
        public ?string $seriesKey,
        public ?string $runKey,
        public SelectionTarget $target,
    ) {}
}
