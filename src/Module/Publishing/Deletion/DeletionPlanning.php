<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Deletion;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\DeletionPreview;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationViewMapper as PublicationWorkflow;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;

/** Current reference discovery shares execution's authorization/complete-plan checks.
 * Optional title hydration follows those checks and separate read admission.
 * The explicit identity/plan/transaction types and existing authority/reference/title
 * collaborators belong to this operation; another facade would conceal or duplicate that policy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class DeletionPlanning
{
    public function __construct(
        private TypeRegistry $types,
        private OperationAvailability $operationAvailability,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private DeletionQueries $deletionQueries,
        private DeletionReferences $deletionReferences,
        private PublicationWorkflow $publicationWorkflow,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
        private ?PublicationKind $expectedKind = null,
    ) {}

    public function preview(AuthenticatedAccount $actor, Identity $id, string $locale): DeletionPreview
    {
        if (!preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale) || \strlen($locale) > 35) {
            throw new InvalidInput('deletion.invalid_locale');
        }

        return $this->transactionManager->read(function () use ($actor, $id, $locale): DeletionPreview {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $root = $access->metadata(
                $id,
                mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                registered: true,
            )
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            if (null !== $this->expectedKind && $root['kind'] !== $this->expectedKind->value) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $access->requireAction($account, $root, CoreAction::PublicationDelete->value);
            $queries = $this->deletionQueries;
            $plan = new DeletionPlan([(string) $id => (string) $root['version']],
                $this->versions($queries->parentVersions((string) $root['id'])),
                $this->versions($queries->mainVersions((string) $root['id'])));
            $rows = (new DeletionAccess(
                types: $this->types,
                operationAvailability: $this->operationAvailability,
                publicationAccess: $this->publicationAccess,
                expectedKind: $this->expectedKind,
            ))->resources($account, $plan, write: false);
            $this->deletionReferences->validate($plan, [(string) $root['id']], $rows);
            $readable = $access->readable($root, $account);
            [$title, $titleLocale] = $readable ? ($this->publicationWorkflow)->title($root, $locale) : [null, null];

            return new DeletionPreview($id, $plan, $title, $titleLocale, $readable ? (string) $root['type_key'] : null);
        });
    }

    /** @param list<array<string,mixed>> $rows
     * @return array<string,string>
     */
    private function versions(array $rows): array
    {
        $versions = [];
        foreach ($rows as $row) {
            $versions[(string) Identity::fromBytes((string) $row['public_uuid'])] = (string) $row['version'];
        }

        return $versions;
    }
}
