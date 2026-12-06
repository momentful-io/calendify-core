<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Psr\Log\AbstractLogger;
use Stringable;

/** SQL shape only, deliberately no parameter, identifier, credential or row logging. */
final class QueryRecording extends AbstractLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (isset($context['sql']) && \is_string($context['sql'])) {
            $this->statements[] = $context['sql'];
        }
    }
}
