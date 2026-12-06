<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

/** Optional ordered search capability. Original slots are nondecreasing by evaluated occurrence start (DATE and unknown-clock values use the local day boundary; zoned values use their instant)
 * in any supported viewer zone. This permits stopping at the first accepted original when
 * selecting an earliest appointment. Existing unordered search providers need not implement it;
 * Core must exhaust them to prove a minimum, using complete canonical evaluation.
 */
interface ChronologicalTimeRule extends SearchableTimeRule {}
