<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\RuleInput;

/** Internal captured context. Mutation guards are distinct from temporal freshness.
 * @internal
 */
final readonly class SeriesSnapshot
{
    /** @param list<OccurrenceException> $exceptions */
    public function __construct(
        public string $contentKey,
        public string $seriesKey,
        public string $sourceGuard,
        public ?string $previousGeneration,
        public RuleInput $rule,
        public array $exceptions,
        public string $fingerprint,
        public ReadWindow $window,
        public bool $writeLocked,
        public ?string $preparationIdentity = null,
    ) {}

    public function sameInputs(self $other): bool
    {
        return $this->contentKey === $other->contentKey && $this->seriesKey === $other->seriesKey
            && $this->preparationIdentity === $other->preparationIdentity
            && $this->sourceGuard === $other->sourceGuard
            && $this->fingerprint === $other->fingerprint
            && $this->window->contains($other->window)
            && $other->window->contains($this->window);
    }
}
