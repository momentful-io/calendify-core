<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

/** SQL erasure has committed. A log failure never rolls back or replays that erasure. */
final readonly class AccountErasureResult
{
    /** logRecorded: true persisted, false write failure, null configured zero-retention policy. */
    public function __construct(public bool $cleanupPending, public ?bool $logRecorded) {}
}
