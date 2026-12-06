<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\Dto\PublicationState;
use Calendify\Core\Api\Publishing\PublicationStateApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Orchestration\Publications;

/** Existing current-policy reads and atomic audience edits, exposed without authored-object CRUD. @internal */
final readonly class PublicationStates implements PublicationStateApiInterface
{
    public function __construct(private Publications $reads, private PublicationEdits $edits) {}

    public function get(?AuthenticatedAccount $actor, Identity $id): ?PublicationState
    {
        return $this->reads->publicationState($actor, $id);
    }

    public function currentVersion(AuthenticatedAccount $actor, Identity $id): PublicationRevision
    {
        return $this->edits->currentVersion($actor, $id);
    }
}
