<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Source;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Read\CollectionReadMembers;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use Generator;

/** Absolute-calendar facade. Authored offsets require an anchored caller.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CalendarDiscovery
{
    private CollectionDiscovery $collections;

    public function __construct(
        private Connection $connection,
        private PublicationAccess $publicationAccess,
        private CalendarMemberships $calendarMembershipsForCompact,
        private RoleGrants $roleGrants,
        private bool $compact = false,
        private bool $deferFixedDirect = false,
        private bool $contentRoot = false,
    ) {
        $this->collections = new CollectionDiscovery(
            connection: $connection,
            publicationAccess: $this->publicationAccess,
            compact: $compact,
        );
    }

    /** @return Generator<int, list<array<string, mixed>>> */
    public function batches(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ?CalendarReadContext $context = null,
        ?CalendarPreparationScope $admission = null,
    ): Generator {
        [$account, $row, $scope] = $this->admittedRoot($actor, $root, $admission);
        if (null !== $context) {
            $context->bind($actor, $account);
        }
        if ($this->contentRoot) {
            $this->recordContentContext($row, $scope, $context);
            yield [$row];

            return;
        }
        $collections = $this->collections;
        if ($this->deferFixedDirect) {
            $members = new CollectionReadMembers(
                connection: $this->connection,
                publicationAccess: $this->publicationAccess,
                calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
                deferred: [(string) $row['id']],
            );
            $members->load([(string) $row['id']]);
            $members->expand($account, $scope);
            $collections = new CollectionDiscovery(
                connection: $this->connection,
                publicationAccess: $this->publicationAccess,
                compact: $this->compact,
                preloaded: $members,
            );
        }
        yield from $collections->fromRoot($row, $account, $scope, $context);
    }

    /** @return array{?AccountAuthority,array<string,mixed>,PublicationReadScope} */
    private function admittedRoot(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ?CalendarPreparationScope $admission,
    ): array {
        if (null !== $admission) {
            return [$admission->account, $admission->root, $admission->scope];
        }
        $access = $this->publicationAccess;
        $account = $access->actor($actor);
        $row = $access->metadata($root);
        if (false === $row || ($this->contentRoot ? 'content' : 'collection') !== $row['kind']) {
            throw new AuthorizationDenied($account, 'publication.read', $root, 'resource.not_found');
        }
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        if ($this->contentRoot) {
            if (!$access->readable($row, $account, $scope)) {
                throw new AuthorizationDenied($account, 'publication.read', $root, 'resource.not_found');
            }
        } else {
            $access->requireCollection($row, $account, $scope);
        }

        return [$account, $row, $scope];
    }

    /** @param array<string,mixed> $row */
    private function recordContentContext(array $row, PublicationReadScope $scope, ?CalendarReadContext $context): void
    {
        if (null !== $context) {
            $scope->recordContext($row, $context, true);
        }
    }
}
