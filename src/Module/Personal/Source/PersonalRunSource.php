<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Value\Identity;

/** Current active owned participation only; current root/graph policy remains separate.
 * @internal
 */
final readonly class PersonalRunSource
{
    public function __construct(
        public string $key,
        public Identity $id,
        public string $collectionKey,
        public Identity $collection,
        public CivilDate $anchor,
        public string $timezone,
    ) {}
}
