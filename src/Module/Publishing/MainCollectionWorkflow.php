<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** Maintain the main-collection reference and its audit atomically under current authority.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MainCollectionWorkflow
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private OperationLog $operationLog,
        private OperationAvailability $operationAvailability,
        private Membership\MembershipAccess $membershipAccess,
        private PublicationAccess $publicationAccess,
        private Persistence\MembershipQueries $membershipQueries,
        private PublicationChangeMaintenance $classificationMaintenance,
        private VisibilityInheritanceWorkflow $visibilityInheritanceWorkflow,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
    ) {}

    public function set(
        AuthenticatedAccount $actor,
        Identity $content,
        string $version,
        ?Identity $collection,
    ): PublicationRevision {
        $access = $this->membershipAccess;
        [$account, $rows] = $access->resources(
            $actor,
            null === $collection ? [$content] : [$content, $collection],
            InheritanceScope::SamePublisher === $this->inheritanceScope,
        );

        return $this->setLocked(
            $account,
            $rows[(string) $content],
            $version,
            $collection,
            null === $collection ? null : $rows[(string) $collection],
        );
    }

    /** Same Main policy/effects with metadata already locked by the owning atomic operation.
     * @param array<string,mixed> $child
     * @param array<string,mixed>|null $lockedParent
     */
    public function setLocked(
        AccountAuthority $account,
        array $child,
        string $version,
        ?Identity $collection,
        ?array $lockedParent = null,
    ): PublicationRevision {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        $this->membershipAccess->requireManage($child, $account);
        $this->publicationAccess->requireVersion($child, $version);
        $content = Identity::fromBytes($child['public_uuid']);
        if (null === $collection && null === $child['main_collection_id']) {
            return new PublicationRevision($content, $version);
        }
        [$changed, $warnings] = $this->replace($account, $child, $collection, $lockedParent);

        return new PublicationRevision(
            $content,
            $changed ? $this->finish($account, $child, $content, $warnings) : (string) $child['version'],
            $warnings,
        );
    }

    /** Shared aggregate mutation after current child admission; the caller advances its version once.
     * @param array<string,mixed> $child Locked child metadata
     * @param array<string,mixed>|null $lockedParent Optional parent from this same transaction
     *
     * @return array{bool,list<string>}
     */
    public function replace(
        AccountAuthority $account,
        array $child,
        ?Identity $collection,
        ?array $lockedParent = null,
        bool $reconcile = true,
    ): array {
        $target = null === $collection ? null : $this->target($account, $child, $collection, $lockedParent);
        $queries = $this->membershipQueries;
        $current = $queries->currentMainCollection($child);
        if ((null === $current ? null : (string) $current) === $target) {
            return [false, []];
        }
        if (null !== $target) {
            $this->operationAvailability->require('collection.main');
        }
        $queries->setMainCollection($target, $child);
        $warnings = $reconcile ? ($this->visibilityInheritanceWorkflow)->reconcile(
            (string) $child['id'],
            $account,
            $this->clock->now(),
        ) : [];

        return [true, $warnings];
    }

    /** Admit a current readable collection containing the child before changing its main selection.
     * @param array<string,mixed> $child
     * @param array<string,mixed>|null $lockedParent
     */
    private function target(AccountAuthority $account, array $child, Identity $collection, ?array $lockedParent): string
    {
        $parent = $lockedParent ?? (($this->publicationAccess)->metadata(
            $collection,
            true,
            mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
            registered: true,
        )
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            ));
        if ('collection' !== $parent['kind'] || !$this->publicationAccess->readable($parent, $account)) {
            throw new AuthorizationDenied($account, 'publication.read', $collection);
        }
        if (false === $this->membershipQueries->requiredMainMembership($parent, $child)) {
            throw new OperationFailed('membership.main_requires_membership');
        }

        return (string) $parent['id'];
    }

    /** @param array<string, mixed> $child
     * @param list<string> $warnings
     */
    private function finish(AccountAuthority $account, array $child, Identity $identity, array $warnings = []): string
    {
        $this->classificationMaintenance->invalidate([(string) $child['id']]);
        $now = $this->clock->now();
        $this->membershipQueries->advanceMainCollectionVersion($now, $child);
        $version = (string) $this->membershipQueries->mainCollectionVersion($child);
        $this->operationLog->record(
            'publication.main_calendar',
            'success',
            $now,
            $account,
            $identity,
            reason: \in_array('visibility.inheritance_skipped', $warnings, true) ? 'visibility.inheritance_skipped'
            : null,
            resourceVersion: $version,
        );

        return $version;
    }

    /**
     * @param array<string, mixed> $parent
     * @param array<string, mixed> $child
     */
    public function clearRemovedMembership(
        AccountAuthority $account,
        array $parent,
        array $child,
        Identity $placement,
        ?string $version,
    ): ?string {
        $current = $this->membershipQueries->mainCollectionBeforeDetach($child);
        if (null === $current || false === $current || (string) $current !== (string) $parent['id']) {
            return null;
        }
        if (false !== $this->membershipQueries->otherMainMembership($parent, $child, $placement)) {
            return null;
        }
        $this->membershipAccess->requireManage($child, $account);
        if (null !== $version) {
            $this->publicationAccess->requireVersion($child, $version);
        }
        $this->membershipQueries->clearMainCollection($child);

        return $this->finish($account, $child, Identity::fromBytes((string) $child['public_uuid']));
    }
}
