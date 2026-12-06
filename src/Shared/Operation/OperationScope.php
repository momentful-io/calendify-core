<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Operation;

use LogicException;

/** One explicitly injected scope per Core service graph. Reads nest within one operation;
 * write attempts start fresh, flush before commit, and always discard facts on exit.
 * This object retains no actor or read facts between operations.
 *
 * @internal
 */
final class OperationScope
{
    private ?OperationMetadata $active = null;

    public function begin(): void
    {
        if (null !== $this->active) {
            throw new LogicException('transaction.metadata_already_active');
        }
        $this->active = new OperationMetadata();
    }

    public function current(): ?OperationMetadata
    {
        return $this->active;
    }

    public function end(): void
    {
        $this->active = null;
    }

    public function installationChanged(): void
    {
        if (null !== $this->active) {
            $this->active->installation = null;
        }
    }
}
