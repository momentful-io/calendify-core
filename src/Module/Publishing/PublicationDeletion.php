<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\DeletionApiInterface;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\DeletionPreview;
use Calendify\Core\Api\Publishing\Dto\DeletionResult;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Deletion\DeletionAccess;
use Calendify\Core\Module\Publishing\Deletion\DeletionWorkflow;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Psr\Clock\ClockInterface;

/** Deletion preview and execution share current authorization, dependency discovery and topology checks.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PublicationDeletion implements DeletionApiInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private OperationAvailability $operationAvailability,
        private TopologyLock $topologyLock,
        private PublicationAccess $publicationAccess,
        private Deletion\DeletionAccounts $deletionAccounts,
        private Persistence\DeletionQueries $deletionQueries,
        private Deletion\DeletionReferences $deletionReferences,
        private Deletion\DeletionChanges $deletionChanges,
        private PublicationViewMapper $publicationWorkflow,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
        private ?PublicationKind $expectedKind = null,
    ) {}

    /** Client supplies only target aggregate versions; dependent current versions stay inside Core. */
    public function deleteOne(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): DeletionResult
    {
        return $this->deleteMany($actor, [(string) $id => $expectedVersion]);
    }

    /** @param array<string,string> $targets */
    public function deleteMany(AuthenticatedAccount $actor, array $targets): DeletionResult
    {
        $selection = new DeletionPlan($targets);
        $workflow = new DeletionWorkflow(
            clock: $this->clock,
            access: new DeletionAccess(
                types: $this->types,
                operationAvailability: $this->operationAvailability,
                publicationAccess: $this->publicationAccess,
                expectedKind: $this->expectedKind,
            ),
            publicationAccess: $this->publicationAccess,
            deletionAccounts: $this->deletionAccounts,
            deletionQueries: $this->deletionQueries,
            deletionReferences: $this->deletionReferences,
            deletionChanges: $this->deletionChanges,
        );
        $preview = $this->transactionManager->run(fn() => $workflow->prepare($actor, $selection));
        $recipients = $workflow->recipients($preview['targets']);
        $execute = fn(): DeletionResult => $this->transactionManager->run(
            fn() => $workflow->execute($actor, $selection, $recipients),
        );

        return $preview['topology'] ? ($this->topologyLock)->run($execute) : $execute();
    }

    public function plan(AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): DeletionPreview
    {
        return (new Deletion\DeletionPlanning(
            types: $this->types,
            operationAvailability: $this->operationAvailability,
            transactionManager: $this->transactionManager,
            publicationAccess: $this->publicationAccess,
            deletionQueries: $this->deletionQueries,
            deletionReferences: $this->deletionReferences,
            publicationWorkflow: $this->publicationWorkflow,
            inheritanceScope: $this->inheritanceScope,
            expectedKind: $this->expectedKind,
        ))->preview($actor, $id, $locale);
    }
}
