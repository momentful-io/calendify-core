<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Definition;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;

/** Display-only patches do not belong in the temporal fingerprint. */
final readonly class OccurrenceException
{
    /** @param array<string, string|null> $authoredTime */
    public function __construct(
        public string $originalKey,
        public string $action,
        public ?OccurrenceTime $replacement,
        public array $authoredTime = [],
    ) {
        if (!preg_match('/\A[\x20-\x7e]{1,160}\z/', $originalKey)
            || !\in_array($action, ['include', 'exclude', 'move', 'replace'], true)
            || (\in_array($action, ['include', 'move'], true) && null === $replacement)
            || ('exclude' === $action && null !== $replacement)) {
            throw new InvalidInput('time.invalid_exception');
        }
    }

    /** @return array{string, string, array<string, string|null>|null, array<string, string|null>} */
    public function temporalInputs(): array
    {
        return [$this->originalKey, $this->action, $this->replacement?->columns(), $this->authoredTime];
    }
}
