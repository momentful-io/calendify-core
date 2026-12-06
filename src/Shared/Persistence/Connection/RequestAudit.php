<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Persistence\Connection;

use Calendify\Core\Api\Host\AuditCorrelationInterface as AuditCorrelation;
use Doctrine\DBAL\Connection;

/** Adapts existing optional \Calendify\Core\Shared\Persistence\Connection\ReaderConnection metadata, including plain-DBAL no-op behavior.
 * @internal
 */
final readonly class RequestAudit implements AuditCorrelation
{
    public function __construct(private Connection $connection) {}

    public function auditCorrelation(): ?string
    {
        return $this->connection instanceof ReaderConnection ? $this->connection->auditCorrelation() : null;
    }

    public function setAuditCorrelation(?string $correlation): void
    {
        if ($this->connection instanceof ReaderConnection) {
            $this->connection->setAuditCorrelation($correlation);
        }
    }
}
