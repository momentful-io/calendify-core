<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\MembershipItem;
use Calendify\Core\Api\Publishing\Dto\MembershipPage;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Publishing\Persistence\MembershipQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationContextReader;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;

/** Collection placements, with current parent admission and atomic read/write rules.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Memberships
{
    public function __construct(
        private Connection $connection,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private MembershipQueries $membershipQueries,
        private PublicationQueries $publicationQueries,
        private MembershipAccess $membershipAccess,
        private MembershipWorkflow $membershipWorkflow,
        private MembershipEdits $membershipEdits,
        private RoleGrants $roleGrants,
        private int $maxMembers = 100000,
        private int $topologyTimeoutSeconds = 1,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
    ) {
        if ($maxMembers < 1 || $topologyTimeoutSeconds < 0 || $topologyTimeoutSeconds > 5) {
            throw new InvalidInput('limits.invalid');
        }
    }

    /** Authored entries are readable independently of editor authority and occurrence windows. */
    public function entries(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): MembershipPage {
        $this->query($locale, $limit);

        return $this->transactionManager->read(
            function () use ($actor, $collection, $locale, $after, $limit): MembershipPage {
                $access = $this->publicationAccess;
                $account = $access->actor($actor);
                $root = $access->metadata(
                    $collection,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: null !== $account,
                );
                $parent = $access->visibleTarget(
                    false !== $root && 'collection' === $root['kind'] ? $root : false,
                    $account,
                    $collection,
                );
                if (false === $parent) {
                    throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                }
                $rows = $this->readablePlacements((string) $parent['id'], $account, $after, $limit, entriesOnly: true);
                $more = \count($rows) > $limit;
                $items = $this->items(\array_slice($rows, 0, $limit), $account, $locale, managed: false);
                $last = end($items);

                return new MembershipPage(
                    $collection,
                    (string) $parent['version'],
                    true,
                    $items,
                    $more && false !== $last ? (string) $last->id : null,
                );
            },
        );
    }

    private function query(string $locale, int $limit): void
    {
        if ($limit < 1 || $limit > 100 || \strlen($locale) > 35
            || !preg_match(
                '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                $locale,
            )) {
            throw new InvalidInput('membership.invalid_query');
        }
    }

    /** @return list<array<string,mixed>> */
    private function readablePlacements(
        string $parent,
        ?AccountAuthority $account,
        ?Identity $after,
        int $limit,
        bool $entriesOnly = false,
    ): array {
        $access = $this->publicationAccess;
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $result = [];
        do {
            $placements = $this->membershipQueries->members($parent, $after, 100);
            $rows = $this->publicationQueries->readMetadata(
                array_values(array_unique(array_column($placements, 'child_uuid'))),
                InheritanceScope::SamePublisher === $this->inheritanceScope,
                null !== $account,
            );
            if ($entriesOnly) {
                $rows = array_values(array_filter($rows, static fn(array $row): bool => 'content' === $row['kind']));
            }
            $visible = [];
            foreach ($access->readableBatch($rows, $account, $scope) as $row) {
                $visible[bin2hex((string) $row['public_uuid'])] = $row;
            }
            foreach ($placements as $placement) {
                $child = $visible[bin2hex((string) $placement['child_uuid'])] ?? null;
                if (null !== $child) {
                    $result[] = $placement + ['child' => $child];
                    if (\count($result) > $limit) {
                        return $result;
                    }
                }
            }
            $last = end($placements);
            $after = false === $last ? null : Identity::fromBytes((string) $last['public_uuid']);
        } while (100 === \count($placements));

        return $result;
    }

    /** Validate the closed query and current root admission within the same read boundary.
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function members(
        AuthenticatedAccount $actor,
        Identity $collection,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): MembershipPage {
        $this->query($locale, $limit);

        return $this->transactionManager->read(
            function () use ($actor, $collection, $locale, $after, $limit): MembershipPage {
                $access = $this->publicationAccess;
                $account = $access->actor($actor);
                $parent = $access->metadata(
                    $collection,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: true,
                )
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                if ('collection' !== $parent['kind']) {
                    throw new OperationFailed('membership.not_collection');
                }
                $this->membershipAccess->requireManage($parent, $account);
                if ('clear' !== $parent['moderation_state']) {
                    throw new AuthorizationDenied($account, 'collection.manage', $collection);
                }
                if (!$access->readable($parent, $account)) {
                    return new MembershipPage($collection, (string) $parent['version'], false, [], null);
                }
                $rows = $this->readablePlacements((string) $parent['id'], $account, $after, $limit);
                $more = \count($rows) > $limit;
                $rows = \array_slice($rows, 0, $limit);
                $items = $this->items($rows, $account, $locale);
                $last = end($items);

                return new MembershipPage(
                    $collection,
                    (string) $parent['version'],
                    true,
                    $items,
                    $more && false !== $last ? (string) $last->id : null,
                );
            },
        );
    }

    /** @param list<array<string,mixed>> $rows Already admitted placement/child metadata
     * @return list<MembershipItem>
     */
    private function items(array $rows, ?AccountAuthority $account, string $locale, bool $managed = true): array
    {
        $children = array_column($rows, 'child');
        $links = PublicationContextReader::links(
            rows: $children,
            locale: $locale,
            publicationQueries: $this->publicationQueries,
        );
        $deletable = $manageable = [];
        if ($managed && null !== $account) {
            $deletable = $this->actionAccess->allowedPublications($account, CoreAction::PublicationDelete->value, $children);
            $manageable = $this->manageable($account, $children);
        }
        $items = [];
        foreach ($rows as $index => $row) {
            $child = $row['child'];
            $items[] = new MembershipItem(
                Identity::fromBytes((string) $row['public_uuid']),
                $links[$index],
                (string) $child['version'],
                (int) $row['position'],
                null === $row['offset_days'] ? null : (int) $row['offset_days'],
                null === $row['offset_seconds'] ? null : (int) $row['offset_seconds'],
                $managed && (!(bool) $row['clears_main'] || isset($manageable[(string) $child['id']])),
                isset($deletable[(string) $child['id']]),
                (bool) $row['clears_main'],
            );
        }

        return $items;
    }

    /** @param list<array<string,mixed>> $children
     * @return array<string,true>
     */
    private function manageable(AccountAuthority $account, array $children): array
    {
        $groups = [];
        foreach ($children as $child) {
            $type = $this->types->find((string) $child['type_key']);
            if (null !== $type) {
                $groups[$type->describe()->manageAction][] = $child;
            }
        }
        $allowed = [];
        foreach ($groups as $action => $rows) {
            $allowed += $this->actionAccess->allowedPublications($account, $action, $rows);
        }

        return $allowed;
    }

    /** Client-supplied actor-scoped placement UUID; an identical retry requires the current parent revision and acknowledges that revision. */
    public function attach(
        AuthenticatedAccount $actor,
        Identity $request,
        MembershipDraft $draft,
        string $version,
    ): MembershipChangeResult {
        return (new MembershipTopology(
            connection: $this->connection,
            membershipQueries: $this->membershipQueries,
            transactionManager: $this->transactionManager,
            membershipAccess: $this->membershipAccess,
            timeoutSeconds: $this->topologyTimeoutSeconds,
        ))->attach(
            $actor,
            $draft->collection,
            $draft->child,
            fn(): MembershipChangeResult => $this->membershipWorkflow->attach(
                $actor,
                $request,
                $draft,
                $version,
                $this->maxMembers,
            ),
        );
    }

    public function remove(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $version,
        ?string $contentVersion = null,
    ): MembershipChangeResult {
        return (new MembershipTopology(
            connection: $this->connection,
            membershipQueries: $this->membershipQueries,
            transactionManager: $this->transactionManager,
            membershipAccess: $this->membershipAccess,
            timeoutSeconds: $this->topologyTimeoutSeconds,
        ))->remove(
            $actor,
            $collection,
            $placement,
            fn(): MembershipChangeResult => $this->membershipEdits->remove(
                $actor,
                $collection,
                $placement,
                $version,
                $contentVersion,
            ),
        );
    }

    public function reposition(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $version,
        int $position,
    ): MembershipChangeResult {
        MembershipDraft::validatePosition($position);

        return $this->transactionManager->run(
            fn(): MembershipChangeResult => $this->membershipEdits->reposition(
                $actor,
                $collection,
                $placement,
                $version,
                $position,
            ),
        );
    }

    public function revise(
        AuthenticatedAccount $actor,
        Identity $placement,
        MembershipDraft $draft,
        string $version,
    ): MembershipChangeResult {
        return $this->transactionManager->run(
            fn(): MembershipChangeResult => $this->membershipEdits->revise($actor, $placement, $draft, $version),
        );
    }
}
