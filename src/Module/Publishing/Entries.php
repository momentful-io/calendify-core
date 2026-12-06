<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\Entry;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\EventRelationChoices;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Orchestration\Publications;

/** Typed entry facade over authored, main-collection and catalogue operations.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Entries extends AuthoredPublications implements EntryApiInterface
{
    public function __construct(
        Publications $publications,
        PublicationEdits $edits,
        PublicationDeletion $deletion,
        ?CatalogueReaderInterface $catalogue = null,
    ) {
        parent::__construct($publications, $edits, $deletion, $catalogue);
    }

    /** Apply this resource's typed fields through the common guarded Core operation. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        EntryPatch $patch,
    ): PublicationRevision {
        return $this->edits->update($actor, $id, $expectedVersion, $patch);
    }

    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?Entry
    {
        $view = $this->publications->get($actor, $id, $locale);

        return $view instanceof Entry ? $view : null;
    }

    public function relationChoices(
        AuthenticatedAccount $actor,
        Identity $source,
        CatalogueQuery $query,
    ): EventRelationChoices {
        return ($this->catalogue ?? throw new OperationFailed(
            'capability.unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        ))->relationChoices($actor, $source, $query);
    }

    public function related(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $relation,
        bool $incoming = false,
        string $locale = 'en',
        ?string $cursor = null,
        int $limit = 20,
    ): CataloguePage {
        return ($this->catalogue ?? throw new OperationFailed(
            'capability.unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        ))->related($actor, $id, $relation, $incoming, $locale, $cursor, $limit);
    }

    protected function kind(): string
    {
        return 'content';
    }
}
