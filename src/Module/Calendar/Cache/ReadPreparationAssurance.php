<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Cache;

use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Closure;

/** Two presets and validated check overrides share this small behavioral boundary.
 * @internal
 */
final readonly class ReadPreparationAssurance implements PreparationAssurance
{
    public function __construct(private CollectionReadMetadata $metadata, private ReadFreshnessState $state) {}

    public function classification(string $root, Closure $source, bool $refresh = false): array
    {
        $maintained = $this->metadata->load($root, $this->state->checks->derived() ? $this->state : null);
        if (!$refresh && !$this->state->checks->source() && null !== $maintained) {
            return $maintained;
        }

        // Source discovery belongs to this read; publishing derived state belongs to maintenance.
        return $source();
    }
}
