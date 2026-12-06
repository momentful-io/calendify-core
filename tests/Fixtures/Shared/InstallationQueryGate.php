<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Closure;
use Psr\Log\AbstractLogger;
use Stringable;

/** Test scheduling at a fixed SQL boundary; the default precedes owner locks. No logging. */
final class InstallationQueryGate extends AbstractLogger
{
    private bool $entered = false;

    public function __construct(
        private readonly Closure $gate,
        private readonly string $queryPrefix = 'SELECT normalization_policy, storage_contract, maintenance',
        private readonly bool $contains = false,
    ) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (!$this->entered && isset($context['sql']) && \is_string($context['sql'])
            && ($this->contains
                ? str_contains($context['sql'], $this->queryPrefix)
                : str_starts_with(
                    $context['sql'],
                    $this->queryPrefix,
                ))) {
            $this->entered = true;
            ($this->gate)();
        }
    }
}
