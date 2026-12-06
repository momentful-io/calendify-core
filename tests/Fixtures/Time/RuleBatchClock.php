<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Time;

use Psr\Log\AbstractLogger;
use Stringable;

/** Deterministic elapsed time between locked classification batches; no SQL values are recorded. */
final class RuleBatchClock extends AbstractLogger
{
    public float $now = 0.0;

    public function __construct(private readonly float $interval) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (isset($context['sql']) && \is_string($context['sql'])
            && str_contains(
                $context['sql'],
                'AND (content_id>',
            )) {
            $this->now += $this->interval;
        }
    }
}
