<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

/** Only caller-supplied target identities; never dependent-state owners/counts/details. */
final readonly class DeletionResult
{
    /** @param list<string> $deleted */
    public function __construct(public array $deleted) {}
}
