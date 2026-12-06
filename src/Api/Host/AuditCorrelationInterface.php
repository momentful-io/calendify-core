<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Host;

/** Request-scoped diagnostic metadata, never identity or authorization. */
interface AuditCorrelationInterface
{
    public function auditCorrelation(): ?string;

    public function setAuditCorrelation(?string $correlation): void;
}
