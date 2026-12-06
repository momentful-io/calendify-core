<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations;

use Calendify\Core\Api\Host\ServingAdmissionInterface;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;

/** @internal No account selector, domain hydration or admission cache. */
final readonly class ServingAdmission implements ServingAdmissionInterface
{
    public function __construct(
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
    ) {}

    public function check(): void
    {
        $this->transactionManager->read(fn() => $this->installationGuard->check());
    }
}
