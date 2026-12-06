<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\PublisherEditingContext;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\EditorialPage;
use Calendify\Core\Api\Publishing\Dto\MainCollectionChoices;
use Calendify\Core\Api\Publishing\Dto\PublicationEditingContext;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Publishing\Persistence\EditorialQueries as EditorialStore;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;

/**
 * Authoring query composition reuses the current Core authority, visibility and hydration boundaries.
 * These concrete persistence/DTO types are intentionally kept in one cohesive query facade.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class EditorialWorkspace implements EditorialWorkspaceInterface
{
    public function __construct(
        private Connection $connection,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private ActionAccess $actionAccess,
        private PublicationAccess $publicationAccess,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private Persistence\PublicationQueries $publicationQueries,
        private Persistence\CollectionTimeQueries $collectionTimeQueries,
        private PublicationCategories $publicationCategories,
        private PublicationViewMapper $publicationWorkflow,
        private OperationAvailability $operationAvailability,
        private RoleRules $roleRules,
        private EventRelationWorkflow $eventRelationWorkflow,
        private Membership\MembershipPolicy $membershipPolicy,
        private MainCollectionChoicesReader $mainCollectionChoicesReader,
    ) {}

    /** Shared editing choices for either authored family, under the same current policy. */
    public function mainCollectionChoices(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): MainCollectionChoices {
        $this->operationAvailability->require('collection.main');

        return $this->mainCollectionChoicesReader->read($actor, $publication, $locale, $after, $limit);
    }

    /** @return EditorialPage<PublisherEditingContext> */
    public function publishers(AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 30): EditorialPage
    {
        $this->pageLimit($limit);

        return $this->transactionManager->read(function () use ($actor, $after, $limit) {
            $account = $this->actor($actor);
            $store = new EditorialStore(
                connection: $this->connection,
                types: $this->types,
                account: $account,
                roleRules: $this->roleRules,
            );
            $rows = $store->publishers($after, $limit);
            $items = [];
            $more = \count($rows) > $limit;
            foreach (\array_slice($rows, 0, $limit) as $row) {
                $items[] = $this->publisherContext($account, $row);
            }

            $last = end($items);

            return new EditorialPage(
                $items, $more && false !== $last ? (string) $last->id : null,
                $this->actionAccess->allows($account, CoreAction::PublisherCreate->value),
            );
        });
    }

    private function pageLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('editorial.invalid_page_size');
        }
    }

    private function actor(AuthenticatedAccount $actor): AccountAuthority
    {
        $this->installationGuard->check();
        if (null !== $actor->clientCredential) {
            throw new AuthorizationDenied(null, 'editorial.interactive');
        }

        return $this->currentAccount->read($actor)['authority'];
    }

    /** @param array<string, mixed> $row
     * @param array<string, mixed>|null $context
     */
    private function publisherContext(
        AccountAuthority $account,
        array $row,
        ?array $context = null,
    ): PublisherEditingContext {
        $access = $this->actionAccess;
        $publisher = (string) $row['id'];
        $contextReadable = null === $context || $this->publicationAccess->readable($context, $account);
        [$creatable, $publishable, $linkable, $locatable] = $contextReadable
            ? $this->creationCapabilities($account, $publisher, $context) : [[], [], [], []];
        $rename = $access->allows($account, CoreAction::PublisherManage->value, $publisher);
        $readable = \in_array($row['visibility'], ['public', 'registered'], true)
            || $access->allows(
                $account,
                CoreAction::PublisherReadPrivate->value,
                $publisher,
            );
        $name = $readable ? $this->publicationQueries->editorialPublisherName(
            $publisher,
            (string) $row['version'],
            (string) $row['visibility'],
        ) : false;
        $name = false === $name ? null : (string) $name;

        $timePolicy = $this->creationTimePolicy($context, $contextReadable);

        return new PublisherEditingContext(
            Identity::fromBytes((string) $row['public_uuid']),
            $name,
            $rename || $readable ? (string) $row['version'] : null,
            $rename,
            $creatable,
            $publishable,
            $linkable,
            $locatable,
            null === $context ? null : (string) $context['version'],
            (bool) ($timePolicy['resolve_relative_from_context'] ?? false),
            (bool) ($timePolicy['derive_period_from_members'] ?? false),
            $this->creationRecurrence($creatable, $context),
        );
    }

    /** @param array<string,mixed>|null $context
     * @return array{list<TypeDefinition>,list<string>,list<string>,list<string>}
     */
    private function creationCapabilities(AccountAuthority $account, string $publisher, ?array $context = null): array
    {
        $access = $this->actionAccess;
        $creatable = [];
        $publishable = [];
        $linkable = [];
        $locatable = [];
        $target = null !== $context && (string) $context['publisher_id'] === $publisher ? (string) $context['id']
            : null;
        foreach ($this->creatableTypes($account, $publisher, $context) as $type) {
            $creatable[] = $type;
            if ($access->allows($account, $type->publishAction, $publisher, $target)) {
                $publishable[] = $type->key;
            }
            if ($this->linkable($account, $type, $publisher)) {
                $linkable[] = $type->key;
            }
            if ($this->locatable($account, $type, $publisher)) {
                $locatable[] = $type->key;
            }
        }

        return [$creatable, $publishable, $linkable, $locatable];
    }

    /** @param array<string,mixed>|null $context
     * @return list<TypeDefinition>
     */
    private function creatableTypes(AccountAuthority $account, string $publisher, ?array $context = null): array
    {
        $target = null !== $context && (string) $context['publisher_id'] === $publisher ? (string) $context['id']
            : null;
        $types = [];
        $parent = null === $context ? null : $this->types->definition((string) $context['type_key']);
        foreach ($this->types->definitions() as $type) {
            if ($type->acceptsCreationContext($parent)
                && $this->actionAccess->allows($account, $type->createAction, $publisher, $target)) {
                $types[] = $type;
            }
        }

        return $types;
    }

    private function linkable(
        AccountAuthority $account,
        TypeDefinition $type,
        string $publisher,
        ?string $publication = null,
    ): bool {
        return PublicationKind::Entry === $type->kind && null !== $type->linkAction
            && $this->actionAccess->allows($account, $type->linkAction, $publisher, $publication);
    }

    private function locatable(
        AccountAuthority $account,
        TypeDefinition $type,
        string $publisher,
        ?string $publication = null,
    ): bool {
        return PublicationKind::Entry === $type->kind && null !== $type->locationAction
            && $this->actionAccess->allows($account, $type->locationAction, $publisher, $publication);
    }

    /** @param array<string,mixed>|null $context
     * @return array<string,mixed>|false
     */
    private function creationTimePolicy(?array $context, bool $readable): array|false
    {
        if (!$readable || null === $context || 'collection' !== $context['kind']) {
            return false;
        }

        return $this->collectionTimeQueries->context((string) $context['id']);
    }

    /** @param list<TypeDefinition> $creatable
     * @param array<string,mixed>|null $context
     *
     * @return array<string,list<string>>
     */
    private function creationRecurrence(array $creatable, ?array $context): array
    {
        $recurrence = [];
        foreach ($creatable as $type) {
            $recurrence[$type->key] = $this->types->recurrenceFrequencies($type->key);
            if (null !== $context && 'collection' === $context['kind']) {
                $recurrence[$type->key] = array_values(
                    array_intersect(
                        $recurrence[$type->key],
                        $this->types->recurrenceFrequencies((string) $context['type_key']),
                    ),
                );
            }
        }

        return $recurrence;
    }

    public function publisher(AuthenticatedAccount $actor, Identity $id): PublisherEditingContext
    {
        return $this->transactionManager->read(function () use ($actor, $id): PublisherEditingContext {
            $account = $this->actor($actor);
            $store = new EditorialStore(
                connection: $this->connection,
                types: $this->types,
                account: $account,
                roleRules: $this->roleRules,
            );

            return $this->publisherContext($account, $this->publisherRow($store, $id, $account));
        });
    }

    /** @return array<string, mixed> */
    private function publisherRow(EditorialStore $store, Identity $id, AccountAuthority $account): array
    {
        $row = $store->publisher($id);
        if (false === $row) {
            throw new AuthorizationDenied($account, 'publisher.edit', $id, 'resource.not_found');
        }

        return $row;
    }

    /** Current Core authorization for the explicit publisher-creation form request. */
    public function publisherCreation(AuthenticatedAccount $actor): void
    {
        $this->transactionManager->read(function () use ($actor): void {
            $this->actionAccess->require($this->actor($actor), CoreAction::PublisherCreate->value);
        });
    }

    /** Explicit creation request, rather than treating a capability-list omission as a denial. */
    public function creation(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $type,
        ?Identity $context = null,
    ): PublisherEditingContext {
        $definition = $this->types->definition($type);

        return $this->transactionManager->read(
            function () use ($actor, $publisher, $definition, $context): PublisherEditingContext {
                $account = $this->actor($actor);
                $row = $this->publisherRow(
                    new EditorialStore(
                        connection: $this->connection,
                        types: $this->types,
                        account: $account,
                        roleRules: $this->roleRules,
                    ),
                    $publisher,
                    $account,
                );
                $parent = $this->creationParent($account, $definition, $context);
                $target = null !== $parent && (string) $parent['publisher_id'] === (string) $row['id']
                    ? (string) $parent['id'] : null;
                $this->actionAccess->require($account, $definition->createAction, (string) $row['id'], $target);

                return $this->publisherContext($account, $row, $parent);
            },
        );
    }

    /** @return array<string,mixed>|null */
    private function creationParent(AccountAuthority $account, TypeDefinition $type, ?Identity $context): ?array
    {
        if (null !== $type->contextType && null === $context) {
            throw new InvalidInput('publication.invalid_context');
        }
        if (null === $context) {
            return null;
        }
        $access = $this->publicationAccess;
        $parent = $access->metadata($context);
        if (false === $parent) {
            throw new AuthorizationDenied($account, $type->createAction, $context, 'resource.not_found');
        }
        $access->requireAction($account, $parent, $type->createAction);
        if (!$type->acceptsCreationContext($this->types->definition((string) $parent['type_key']))
            || 'clear' !== $parent['moderation_state']) {
            throw new AuthorizationDenied($account, $type->createAction, $context, 'resource.not_found');
        }
        $access->requireAction($account, $parent, $this->types->definition((string) $parent['type_key'])->manageAction);

        return $parent;
    }

    /** @return EditorialPage<PublicationEditingContext> */
    public function publications(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
        ?string $type = null,
    ): EditorialPage {
        $this->pageLimit($limit);
        $this->locale($locale);
        if (null !== $type) {
            $this->types->definition($type);
        }

        return $this->transactionManager->read(function () use ($actor, $publisher, $locale, $after, $limit, $type) {
            $account = $this->actor($actor);
            $store = new EditorialStore(
                connection: $this->connection,
                types: $this->types,
                account: $account,
                roleRules: $this->roleRules,
            );
            $row = $this->publisherRow($store, $publisher, $account);
            $items = [];
            $cursor = $after;
            do {
                $rows = $store->publications((string) $row['id'], $cursor, $limit, $type);
                foreach ($rows as $item) {
                    $cursor = Identity::fromBytes((string) $item['public_uuid']);
                    if (null !== $type && !$this->publicationAccess->readable($item, $account)) {
                        continue;
                    }
                    $items[] = $this->itemContext($account, $item, $locale, false);
                    if (\count($items) > $limit) {
                        break 2;
                    }
                }
            } while (\count($rows) > $limit);
            $more = \count($items) > $limit;
            $items = \array_slice($items, 0, $limit);

            $last = end($items);

            return new EditorialPage($items, $more && false !== $last ? (string) $last->id : null);
        });
    }

    private function locale(string $locale): void
    {
        if (\strlen($locale) > 35 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)) {
            throw new InvalidInput('publication.invalid_locale');
        }
    }

    /** @param array<string, mixed> $row */
    private function itemContext(
        AccountAuthority $account,
        array $row,
        string $locale,
        bool $preview,
        bool $categories = false,
    ): PublicationEditingContext {
        $type = $this->publicationAccess->managementType($this->types, $account, $row);
        $access = $this->publicationAccess;
        $readable = $access->readable($row, $account);
        $access->requireAction($account, $row, $type->manageAction);
        if ($categories) {
            $this->requireCategories($account, $row, $type, $readable);
        }
        if (!$readable) {
            return new PublicationEditingContext(
                Identity::fromBytes((string) $row['public_uuid']), (string) $row['version'],
                null, null, null, null, null, null, false,
                canUseCategories: $this->actionAccess->allows($account, CoreAction::CategoryUse->value, (string) $row['publisher_id']),
                canDelete: $this->actionAccess->allows(
                    $account,
                    CoreAction::PublicationDelete->value,
                    (string) $row['publisher_id'],
                    (string) $row['id'],
                ),
            );
        }

        return $this->readableItemContext($account, $row, $type, $locale, $preview);
    }

    /** @param array<string,mixed> $row */
    private function requireCategories(
        AccountAuthority $account,
        array $row,
        TypeDefinition $type,
        bool $readable,
    ): void {
        if (!$readable && !$this->fieldAllowed($account, $type->categoryAction, $row)) {
            throw new AuthorizationDenied(
                $account,
                $type->categoryAction ?? 'publication.edit',
                Identity::fromBytes((string) $row['public_uuid']),
                'resource.not_found',
            );
        }
        $this->publicationCategories->requireField($account, (string) $row['publisher_id'], $type, (string) $row['id']);
    }

    /** @param array<string,mixed> $row */
    private function fieldAllowed(AccountAuthority $account, ?string $action, array $row): bool
    {
        return null !== $action
            && $this->actionAccess->allows(
                $account,
                $action,
                (string) $row['publisher_id'],
                (string) $row['id'],
            );
    }

    /** @param array<string,mixed> $row Already admitted for reading */
    private function readableItemContext(
        AccountAuthority $account,
        array $row,
        TypeDefinition $type,
        string $locale,
        bool $preview,
    ): PublicationEditingContext {
        $view = null;
        $canEditRelations = false;
        $canUploadPublisherMedia = false;
        $children = $this->creatableTypes($account, (string) $row['publisher_id'], $row);
        if ($preview) {
            $canUploadPublisherMedia = $this->actionAccess->allows(
                $account,
                CoreAction::MediaManage->value,
                (string) $row['publisher_id'],
            );
            $canEditRelations = $this->eventRelationWorkflow->canEdit($row, $account);
            $view = $this->publicationWorkflow->view($row, $locale, true, $type->personallyStartable);
            $title = $view->title;
            $language = $view->textLocales['title'] ?? null;
        } else {
            [$title, $language] = $this->publicationWorkflow->title($row, $locale);
        }

        return new PublicationEditingContext(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['version'],
            $title,
            $language,
            $type->key,
            $type->kind,
            (string) $row['visibility'],
            (string) $row['state'],
            $this->actionAccess->allows(
                $account,
                $type->publishAction,
                (string) $row['publisher_id'],
                (string) $row['id'],
            ),
            $view,
            $this->linkable($account, $type, (string) $row['publisher_id'], (string) $row['id']),
            $this->locatable($account, $type, (string) $row['publisher_id'], (string) $row['id']),
            $this->peopleEditable($account, $type, (string) $row['publisher_id'], (string) $row['id']),
            $this->fieldAllowed($account, $type->categoryAction, $row),
            $this->actionAccess->allows($account, CoreAction::CategoryUse->value, (string) $row['publisher_id']),
            $this->actionAccess->allows(
                $account,
                CoreAction::PublicationDelete->value,
                (string) $row['publisher_id'],
                (string) $row['id'],
            ),
            $children,
            $this->fieldAllowed($account, $type->roomAction, $row),
            $this->contextualTime($account, $row),
            $this->recurrenceChoices($account, $row),
            $canEditRelations,
            $canUploadPublisherMedia,
        );
    }

    private function peopleEditable(
        AccountAuthority $account,
        TypeDefinition $type,
        string $publisher,
        string $publication,
    ): bool {
        $actions = $this->actionAccess;

        return PublicationKind::Entry === $type->kind && null !== $type->personAction
            && $actions->allows($account, $type->personAction, $publisher, $publication)
            && $actions->allows($account, CoreAction::PersonUse->value, $publisher);
    }

    /** @param array<string,mixed> $row */
    private function contextualTime(AccountAuthority $account, array $row): bool
    {
        if ('content' !== $row['kind']) {
            return false;
        }
        $queries = $this->collectionTimeQueries;
        $parentId = $queries->parent((string) $row['id']);
        $parent = null === $parentId
            ? false
            : ($this->publicationAccess)->metadata(
                $parentId,
                mainConsistency: true,
                registered: true,
            );
        if (false === $parent || !$this->publicationAccess->readable($parent, $account)) {
            return false;
        }

        return (bool) ($queries->context((string) $parent['id'])['resolve_relative_from_context'] ?? false);
    }

    /** @param array<string,mixed> $row
     * @return list<string>
     */
    private function recurrenceChoices(AccountAuthority $account, array $row): array
    {
        return $this->membershipPolicy->recurrenceFrequencies(
            $row,
            fn(array $parent): bool => $this->publicationAccess->readable($parent, $account),
        );
    }

    public function item(AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): PublicationEditingContext
    {
        return $this->editingItem($actor, $id, $locale, false);
    }

    private function editingItem(
        AuthenticatedAccount $actor,
        Identity $id,
        string $locale,
        bool $categories,
    ): PublicationEditingContext {
        $this->locale($locale);

        return $this->transactionManager->read(
            function () use ($actor, $id, $locale, $categories): PublicationEditingContext {
                $account = $this->actor($actor);
                $row = $this->publicationAccess->metadata($id, mainConsistency: true, registered: true);
                if (false === $row) {
                    throw new AuthorizationDenied($account, 'publication.edit', $id, 'resource.not_found');
                }

                return $this->itemContext($account, $row, $locale, true, $categories);
            },
        );
    }

    public function editableItem(
        AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
    ): ?PublicationEditingContext {
        $this->locale($locale);

        return $this->transactionManager->read(function () use ($actor, $id, $locale): ?PublicationEditingContext {
            $account = $this->actor($actor);
            $row = $this->publicationAccess->metadata($id, mainConsistency: true, registered: true);
            if (false === $row || !$this->publicationAccess->readable($row, $account)) {
                return null;
            }
            $type = $this->publicationAccess->managementType($this->types, $account, $row);
            if (!$this->actionAccess->allows(
                $account,
                $type->manageAction,
                (string) $row['publisher_id'],
                (string) $row['id'],
            )) {
                return null;
            }

            return $this->itemContext($account, $row, $locale, false);
        });
    }

    public function categoryItem(
        AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
    ): PublicationEditingContext {
        return $this->editingItem($actor, $id, $locale, true);
    }
}
