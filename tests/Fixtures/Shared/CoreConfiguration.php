<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;

/** Trusted construction settings corresponding to the existing operation constructor arguments. */
final readonly class CoreConfiguration
{
    /** @param list<string> $recurrenceFrequencies
     * @param array<string,list<string>> $recurrenceByType
     */
    public function __construct(
        public int $maxCollectionsPerPublisher = 1000,
        public int $maxMembers = 100000,
        public int $topologyTimeoutSeconds = 1,
        public InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
        public array $recurrenceFrequencies = RecurrenceRule::FREQUENCIES,
        public array $recurrenceByType = [],
        public ?CoreCapabilities $capabilities = null,
        public string $defaultLocale = 'en',
    ) {}
}
