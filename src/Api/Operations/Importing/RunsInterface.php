<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface RunsInterface
{
    public function begin(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        string $expectedVersion,
        BoundedDocument $document,
    ): ImportRunView;

    /** Status is recorded progress, not a claim that another operation has not changed the source. */
    public function current(AuthenticatedAccount $actor, Identity $source, Identity $run): ImportRunView;

    /** Parse once; atomic=true commits the complete chosen block and cursor together.
     * Uncertain atomic acknowledgements require current progress before resuming.
     */
    public function advance(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        int $expectedNextGraph,
        BoundedDocument $document,
        int $maxGraphs = 1,
        bool $atomic = false,
    ): ImportRunView;
}
