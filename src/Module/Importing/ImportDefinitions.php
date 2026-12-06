<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\Membership\MembershipPolicy;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationAssignments;
use Calendify\Core\Module\Publishing\VisibilityInheritanceWorkflow;
use Calendify\Core\Orchestration\CreatePublication;
use Calendify\Core\Shared\Extension\TypeRegistry;
use DateTimeImmutable;

/** Create or replace source-owned definitions with current type and permission checks.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ImportDefinitions
{
    public function __construct(
        private PublicationAssignments $publicationAssignments,
        private CreatePublication $createPublication,
        private TypeRegistry $types,
        private PublicationAccess $publicationAccess,
        private Persistence\ImportPublicationQueries $importPublicationQueries,
        private PublicationQueries $publicationQueries,
        private ActionAccess $actionAccess,
        private MembershipPolicy $membershipPolicy,
        private ImportItemUpdates $importItemUpdates,
        private VisibilityInheritanceWorkflow $visibilityInheritanceWorkflow,
    ) {}

    /** @param array<string, mixed> $source
     * @param array<string,mixed>|null $context Already locked current canonical parent
     *
     * @return array{version:string,warnings:list<string>,timeChanged:bool}
     */
    public function create(
        AuthenticatedAccount $actor,
        array $source,
        ImportPublication $item,
        Identity $id,
        DateTimeImmutable $now,
        int $maxCollections,
        ?array $context = null,
    ): array {
        $type = $this->types->definition($item->draft->type);
        $access = $this->publicationAccess;
        if (null === $context) {
            $context = $access->creationContext($actor, $item->draft, $type, $this->types);
        } else {
            $access->requireCreationContext($source['authority'], $context, $item->draft, $type, $this->types);
        }
        $access->requireCreation($source['authority'], (string) $source['publisher_id'], $item->draft, $type, $context);
        $this->requireWebsite($source['authority'], $item->draft, $type, (string) $source['publisher_id']);
        $this->types->validate($item->draft, $actor->id);
        if (false !== $this->importPublicationQueries->lockCreatedIdentity($id)) {
            throw new OperationFailed('import.identity_collision');
        }
        if (PublicationKind::Collection === $type->kind
            && (int) $this->importPublicationQueries->collectionCount($source) >= $maxCollections) {
            throw new OperationFailed('limits.collections_exhausted');
        }
        $this->createPublication->create(
            $id,
            (string) $source['publisher_id'],
            $item->draft,
            $type,
            $now,
            $source['authority'],
            Identity::forSource($id, ['time_rule', 'fixed']),
            followCreator: false,
            context: null === $context ? null : (string) $context['id'],
        );
        if (null !== $context && 'content' === $context['kind']) {
            $this->publicationQueries->advance((string) $context['id'], $now);
        }

        return ['version' => '1', 'warnings' => [], 'timeChanged' => false];
    }

    private function requireWebsite(
        AccountAuthority $account,
        PublicationDraft $draft,
        TypeDefinition $type,
        string $publisher,
        ?string $publication = null,
    ): void {
        if (null === $draft->website) {
            return;
        }
        if (PublicationKind::Entry !== $type->kind || null === $type->linkAction) {
            throw new OperationFailed('publication.website_not_supported');
        }
        $this->actionAccess->require($account, $type->linkAction, $publisher, $publication);
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $mapping
     *
     * @return array{version:string,warnings:list<string>,timeChanged:bool}
     */
    public function update(
        AuthenticatedAccount $actor,
        array $source,
        array $mapping,
        ImportPublication $item,
        Identity $id,
        DateTimeImmutable $now,
        string $managedHash,
    ): array {
        $row = $this->current($source, $mapping, $item, $id);
        $type = $this->types->definition((string) $row['type_key']);
        $this->requireContext($row, $item);
        $actions = $this->actionAccess;
        $actions->require(
            $source['authority'],
            $type->manageAction,
            (string) $row['publisher_id'],
            (string) $row['id'],
        );
        if ('published' === $item->draft->state) {
            $actions->require(
                $source['authority'],
                $type->publishAction,
                (string) $row['publisher_id'],
                (string) $row['id'],
            );
        }
        $this->requireWebsite(
            $source['authority'],
            $item->draft,
            $type,
            (string) $row['publisher_id'],
            (string) $row['id'],
        );
        $this->types->validate($item->draft, $actor->id);
        if ((string) $row['version'] !== (string) $mapping['last_target_version']) {
            throw new OperationFailed('import.local_edit_conflict', failureCode: 'import.local_edit_conflict');
        }
        if (hash_equals((string) $mapping['last_source_hash'], $managedHash)) {
            return ['version' => (string) $row['version'], 'warnings' => [], 'timeChanged' => false];
        }
        if ($item->draft->time instanceof FixedTimeDefinition) {
            $this->membershipPolicy->requireRecurrenceForContent($row, $item->draft->time->recurrence?->frequency);
        }
        $kind = 'content' === $row['kind'] ? 'content' : 'collection';
        $payload = $this->importPublicationQueries->managedPayload($kind, $row);
        $this->types->validatePayload((string) $row['type_key'], (string) $payload);
        $this->publicationAssignments->apply(
            (string) $row['id'],
            (string) $row['publisher_id'],
            $item->draft,
            $type,
            $source['authority'],
        );
        if (null !== $item->draft->website) {
            $this->publicationQueries->website((string) $row['id'], $item->draft->website);
        }
        $update = $this->importItemUpdates->replace($row, $item->draft, $id, $now);
        $warnings = [];
        if ($row['visibility'] !== $item->draft->visibility || $row['state'] !== $item->draft->state) {
            $warnings = $this->visibilityInheritanceWorkflow->reconcile(
                (string) $row['id'],
                $source['authority'],
                $now,
            );
        }

        return ['version' => $update['version'], 'warnings' => $warnings, 'timeChanged' => $update['timeChanged']];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $mapping
     *
     * @return array<string, mixed>
     */
    private function current(array $source, array $mapping, ImportPublication $item, Identity $id): array
    {
        $row = $this->publicationAccess->metadata($id, true);
        if (false === $row || (string) $row['id'] !== (string) $mapping['publication_id']
            || (string) $row['publisher_id'] !== (string) $source['publisher_id']
            || $row['type_key'] !== $item->draft->type) {
            throw new OperationFailed('import.target_conflict');
        }

        return $row;
    }

    /** @param array<string,mixed> $row */
    private function requireContext(array $row, ImportPublication $item): void
    {
        $parent = $item->draft->context;
        if (null === $parent && null !== $this->types->definition($item->draft->type)->contextType) {
            throw new InvalidInput('publication.context_required');
        }
        $current = 'content' === $row['kind'] ? $row['canonical_schedule_id'] : $row['context_content_id'];
        $target = null === $parent ? null : $this->publicationAccess->metadata($parent, true);
        $internal = null === $target || false === $target ? null : (string) $target['id'];
        if ((null === $current ? null : (string) $current) !== $internal) {
            throw new OperationFailed(
                'import.context_change_requires_resolution',
                failureCode: 'import.context_change_requires_resolution',
            );
        }
    }
}
