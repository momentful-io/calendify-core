<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Orchestration\Persistence\PublicationSourceLocks;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use LogicException;

/** Admit metadata and current authority before hydrating text or payloads. Membership never confers access.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PublicationAccess
{
    public function __construct(
        private Connection $connection,
        private OperationLog $operationLog,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private PublicationSourceLocks $publicationSourceLocks,
        private ActionAccess $actionAccess,
        private PublisherQueries $publisherQueries,
        private Persistence\PublicationQueries $publicationQueries,
        private RoleGrants $roleGrants,
    ) {}

    /** Canonical API family of a current metadata row; this is not an authorization decision.
     * @param array<string,mixed> $row
     */
    public static function matchesResource(array $row, ?string $resource): bool
    {
        return match ($resource) {
            null => true,
            'entry' => 'content' === $row['kind'],
            'collection' => 'collection' === $row['kind'],
            default => throw new InvalidInput('resource.invalid_kind'),
        };
    }

    /** Resolve an operation's provider only after protecting unreadable stored targets.
     * @param array<string,mixed> $row
     */
    public function managementType(TypeRegistry $types, AccountAuthority $account, array $row): TypeDefinition
    {
        $provider = $types->find((string) $row['type_key']);
        if (null === $provider && !$this->readable($row, $account)) {
            throw new AuthorizationDenied(
                $account,
                'publication.edit',
                Identity::fromBytes((string) $row['public_uuid']),
                'resource.not_found',
            );
        }

        return $types->require((string) $row['type_key'])->describe();
    }

    /** @param array<string,mixed>|null $context Current locked canonical parent, when required by the type
     * @return array{AccountAuthority, string}
     */
    public function createScope(
        AuthenticatedAccount $actor,
        PublicationDraft $draft,
        TypeDefinition $type,
        ?array $context = null,
    ): array {
        $account = $this->actor($actor, true);
        $publisher = $this->publisherQueries->key($draft->publisher, true);
        if (null === $publisher) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $this->requireCreation($account, $publisher, $draft, $type, $context);

        return [$account, $publisher];
    }

    /** @return ($actor is null ? null : AccountAuthority) */
    public function actor(?AuthenticatedAccount $actor, bool $write = false): ?AccountAuthority
    {
        $this->installationGuard->check();

        return null === $actor
            ? null
            : ($write
                ? ($this->currentAccount)->lock($actor)
                : ($this->currentAccount)->read(
                    $actor,
                ))['authority'];
    }

    /** @return array{array<string, mixed>, AccountAuthority} */
    public function lock(
        AuthenticatedAccount $actor,
        Identity $id,
        bool $serializeActor = true,
        bool $sourceChanges = false,
    ): array {
        $account = $this->actor($actor, $serializeActor);
        $sources = $sourceChanges ? $this->publicationSourceLocks : null;
        $captured = $sources?->acquire($id);
        $row = $this->metadata($id, true);
        if (false === $row) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $sources?->validate($captured);

        return [$row, $account];
    }

    /** @return array<string, mixed>|false */
    public function metadata(
        Identity $id,
        bool $write = false,
        bool $snapshot = false,
        bool $mainConsistency = false,
        bool $registered = false,
    ): array|false {
        return $this->publicationQueries->metadata($id, $write, $snapshot, $mainConsistency, $registered);
    }

    /** Reuse an actor and publisher already locked by the same atomic write, without caching permissions.
     * @param array<string,mixed>|null $context
     */
    public function requireCreation(
        AccountAuthority $account,
        string $publisher,
        PublicationDraft $draft,
        TypeDefinition $type,
        ?array $context = null,
    ): void {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        $actions = $this->actionAccess;
        // A parent-specific grant applies only in that parent's publishing space.
        // A different child publisher still needs its own creation/publish authority.
        $target = null !== $context && (string) $context['publisher_id'] === $publisher ? (string) $context['id']
            : null;
        $actions->require($account, $type->createAction, $publisher, $target);
        if ('published' === $draft->state) {
            $actions->require($account, $type->publishAction, $publisher, $target);
        }
    }

    /** @return array<string,mixed>|null */
    public function creationContext(
        AuthenticatedAccount $actor,
        PublicationDraft $draft,
        TypeDefinition $type,
        TypeRegistry $types,
    ): ?array {
        if (null === $type->contextType && null === $draft->context) {
            return null;
        }
        if (null === $draft->context || null === $draft->contextVersion) {
            throw new InvalidInput('publication.context_required');
        }
        $access = $this;
        [$parent, $account] = $access->lock($actor, $draft->context);
        $this->requireCreationContext($account, $parent, $draft, $type, $types);

        return $parent;
    }

    /** Same validation for a canonical parent already locked in this write transaction.
     * @param array<string,mixed> $parent
     */
    public function requireCreationContext(
        AccountAuthority $account,
        array $parent,
        PublicationDraft $draft,
        TypeDefinition $type,
        TypeRegistry $types,
    ): void {
        if (null === $draft->context || null === $draft->contextVersion) {
            throw new InvalidInput('publication.context_required');
        }
        if (!$this->connection->isTransactionActive() || $parent['public_uuid'] !== $draft->context->bytes()) {
            throw new LogicException('write.locked_context_required');
        }
        $this->requireAction($account, $parent, $type->createAction);
        if (!$type->acceptsCreationContext($types->definition((string) $parent['type_key']))) {
            throw new OperationFailed('publication.context_type_mismatch');
        }
        $this->requireAction($account, $parent, $types->definition((string) $parent['type_key'])->manageAction);
        if ('clear' !== $parent['moderation_state']) {
            throw new AuthorizationDenied($account, $type->createAction, $draft->context);
        }
        $this->requireVersion($parent, $draft->contextVersion);
    }

    /** @param array<string, mixed> $row Current locked publication metadata */
    public function requireAction(AccountAuthority $account, array $row, string $action): void
    {
        try {
            $this->actionAccess->require($account, $action, (string) $row['publisher_id'], (string) $row['id']);
        } catch (AuthorizationDenied $failure) {
            throw new AuthorizationDenied(
                $failure->actor,
                $failure->action,
                $failure->resource,
                $this->readable($row, $account) ? 'access.denied' : 'resource.not_found',
            );
        }
    }

    /** @param array<string, mixed> $row */
    public function readable(array $row, ?AccountAuthority $account, ?PublicationReadScope $scope = null): bool
    {
        $scope?->requireAccount($account);
        if (null !== $account && !$account->readsPublication((string) $row['publisher_id'], (string) $row['id'])) {
            return false;
        }

        return $this->ownReadable($row, $account, $scope);
    }

    /** @param array<string, mixed> $row */
    private function ownReadable(array $row, ?AccountAuthority $account, ?PublicationReadScope $scope): bool
    {
        if ('clear' !== $row['moderation_state'] || null === $row['type_key']) {
            return false;
        }
        if (null !== $account
            && (null !== $scope
                ? $scope->allowsPrivate($account, $row)
                : ($this->actionAccess)->allows(
                    $account,
                    CoreAction::PublicationReadPrivate->value,
                    (string) $row['publisher_id'],
                    (string) $row['id'],
                ))) {
            return true;
        }

        return $this->ordinaryReadable($row, $account);
    }

    /** @param array<string, mixed> $row */
    private function ordinaryReadable(array $row, ?AccountAuthority $account): bool
    {
        return (!isset($row['main_audience_ok']) || (bool) $row['main_audience_ok'])
            && 'published' === $row['state']
            && ('public' === $row['visibility'] || ('registered' === $row['visibility'] && null !== $account));
    }

    /** @param array<string, mixed> $row */
    public function requireVersion(array $row, string $version): void
    {
        if ((string) $row['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    public function readableBatch(array $rows, ?AccountAuthority $account, ?PublicationReadScope $scope = null): array
    {
        $scope ??= new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $scope->requireAccount($account);
        $visible = [];
        foreach ($rows as $row) {
            if ($this->readable($row, $account, $scope)) {
                $visible[] = $row;
            }
        }

        return $visible;
    }

    /** Explicit singular read: missing/unreadable targets have the same opaque audited result.
     * @param array<string, mixed>|false $row
     *
     * @return array<string, mixed>|false
     */
    public function visibleTarget(array|false $row, ?AccountAuthority $account, Identity $target): array|false
    {
        if (false === $row || !$this->readable($row, $account)) {
            $this->operationLog->denied('publication.read', $account, $target);

            return false;
        }

        return $row;
    }

    /** @param array<string, mixed> $row Current root metadata, never an ordinary filtered candidate. */
    public function requireCollection(array $row, ?AccountAuthority $account, PublicationReadScope $scope): void
    {
        if ('collection' !== $row['kind'] || !$this->readable($row, $account, $scope)) {
            throw new AuthorizationDenied(
                $account,
                'publication.read',
                Identity::fromBytes((string) $row['public_uuid']),
                'resource.not_found',
            );
        }
    }
}
