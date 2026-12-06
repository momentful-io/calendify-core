<?php

declare(strict_types=1);

namespace Calendify\Core\Orchestration;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Calendar\Preparation\CandidateOrderPreparation;
use Calendify\Core\Module\Personal\PersonalMarkWorkflow;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAssignments;
use Calendify\Core\Module\Publishing\PublicationChangeMaintenance;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;

/** Create the authored aggregate, ownership, optional initial follow and derived preparation in one caller-owned transaction. @internal
 * One atomic creation protocol coordinates its authored, ownership, temporal, initial-follow and projection participants.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CreatePublication
{
    public function __construct(
        private PublicationQueries $publicationQueries,
        private SearchDocumentQueries $searchDocumentQueries,
        private PublicationAssignments $assignments,
        private OwnershipQueries $ownershipQueries,
        private PersonalMarkWorkflow $personalMarkWorkflow,
        private CollectionPeriods $collectionPeriods,
        private PublicationChangeMaintenance $classificationMaintenance,
        private CandidateOrderPreparation $candidatePreparation,
        private OperationLog $operationLog,
        private AuthoredRuleWorkflow $authoredRuleWorkflow,
    ) {}

    /** Creation keeps required optional associations and metadata in the same transaction.
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function create(
        Identity $id,
        string $publisher,
        PublicationDraft $draft,
        TypeDefinition $type,
        DateTimeImmutable $now,
        AccountAuthority $account,
        ?Identity $ruleId = null,
        bool $followCreator = true,
        ?string $context = null,
    ): void {
        $timestamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $this->publicationQueries->insertPublication($id, $publisher, $draft, $type, $timestamp);
        $internal = (string) $this->publicationQueries->insertedPublication();
        $this->publicationQueries->insertTypedRecord($type, $internal, $draft, $context);
        $this->publicationQueries->insertInitialText($internal, $draft);
        $this->searchDocumentQueries->initialize($internal, $id->bytes(), $draft);
        $this->assignments->apply($internal, $publisher, $draft, $type, $account, creating: true);
        // Ownership is the assigned publisher's editorial space, not the creating editor.
        $this->ownershipQueries->createScope(new OwnershipTarget('publication', $id), $internal, true);
        $this->createTime($internal, $draft, $ruleId);
        if (PublicationKind::Collection === $type->kind && $followCreator) {
            $this->personalMarkWorkflow->followCreatedCollection($account, $id, $now);
        }
        if ($type->derivePeriodFromMembers) {
            $this->collectionPeriods->changed([$internal]);
        }
        if (PublicationKind::Collection === $type->kind) {
            $this->classificationMaintenance->invalidate([$internal]);
            $this->candidatePreparation->initialize($internal, $now);
        }
        $this->operationLog->record('publication.create', 'success', $now, $account, $id);
    }

    private function createTime(string $internal, PublicationDraft $draft, ?Identity $ruleId): void
    {
        if ($draft->time instanceof ContextTimeInput) {
            throw new OperationFailed(
                'time.context_not_enabled',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'time.context_not_enabled',
            );
        }
        if (null !== $draft->time) {
            $this->authoredRuleWorkflow->insert($internal, $draft->time, $ruleId, newContent: true);
        }
    }
}
