<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Access;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Shared\Extension\TypeRegistry;

/** Immutable installation policy for one Core service graph; independent of connections and actors. @internal */
final readonly class OperationAvailability
{
    /** @var array<string,true> */
    private array $disabled;

    public function __construct(private CoreCapabilities $capabilities, TypeRegistry $types)
    {
        $this->disabled = $capabilities->restrictions($types->definitions());
    }

    public function configured(): CoreCapabilities
    {
        return $this->capabilities;
    }

    public function require(string $operation): void
    {
        if (!$this->allows($operation)) {
            throw new OperationFailed(
                'capability.unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    public function allows(string $operation): bool
    {
        return !isset($this->disabled[$operation]);
    }
}
