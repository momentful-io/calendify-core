<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Lock actual owners in UUID order; navigation and membership confer no authority.
 * @internal
 */
final readonly class MembershipAccess
{
    public function __construct(
        private TypeRegistry $types,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
    ) {}

    /** @return array{AccountAuthority, array<string, mixed>, array<string, mixed>|null} */
    public function lock(AuthenticatedAccount $actor, Identity $collection, ?Identity $child): array
    {
        [$account, $rows] = $this->resources($actor, null === $child ? [$collection] : [$collection, $child]);
        $parent = $rows[(string) $collection];
        $target = null === $child ? null : $rows[(string) $child];
        $this->requirePair($parent, $target, $account);

        return [$account, $parent, $target];
    }

    /**
     * @param list<Identity> $identities
     *
     * @return array{AccountAuthority, array<string, array<string, mixed>>}
     */
    public function resources(AuthenticatedAccount $actor, array $identities, bool $mainConsistency = false): array
    {
        $access = $this->publicationAccess;
        $account = $access->actor($actor, true);
        usort($identities, static fn(Identity $left, Identity $right): int => strcmp((string) $left, (string) $right));
        $rows = [];
        foreach ($identities as $identity) {
            if (!isset($rows[(string) $identity])) {
                $rows[(string) $identity] = $access->metadata(
                    $identity,
                    true,
                    mainConsistency: $mainConsistency,
                    registered: true,
                )
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
            }
        }

        return [$account, $rows];
    }

    /** Same current permissions for a pair already locked by the owning atomic operation.
     * @param array<string,mixed> $parent
     * @param array<string,mixed>|null $target
     */
    public function requirePair(array $parent, ?array $target, AccountAuthority $account): void
    {
        if ('collection' !== $parent['kind']) {
            throw new OperationFailed('membership.not_collection');
        }
        $this->requireManage($parent, $account);
        if ('clear' !== $parent['moderation_state']) {
            throw new AuthorizationDenied($account, 'collection.manage', Identity::fromBytes($parent['public_uuid']));
        }
        if (null !== $target && !$this->publicationAccess->readable($target, $account)) {
            throw new AuthorizationDenied($account, 'publication.read', Identity::fromBytes($target['public_uuid']));
        }
    }

    /** @param array<string, mixed> $row */
    public function requireManage(array $row, AccountAuthority $account): void
    {
        $definition = $this->types->definition((string) $row['type_key']);
        $this->actionAccess->require(
            $account,
            $definition->manageAction,
            (string) $row['publisher_id'],
            (string) $row['id'],
        );
    }

    /** @param array<string, mixed> $row */
    public function requireVersion(array $row, string $version): void
    {
        $this->publicationAccess->requireVersion($row, $version);
    }
}
