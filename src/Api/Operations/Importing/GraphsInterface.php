<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportDocumentResult;
use Calendify\Core\Api\Operations\Dto\ImportResult;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportGraph;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface GraphsInterface
{
    public function apply(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        ImportGraph $graph,
    ): ImportResult;

    /** Caller declares one complete unit, with dependencies before dependants; no source-completion claim.
     * @param array<array-key,mixed> $graphs
     */
    public function applyAtomic(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        array $graphs,
    ): ImportDocumentResult;
}
