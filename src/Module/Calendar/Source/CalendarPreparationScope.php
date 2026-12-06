<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Source;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;

/** Admit the current root before provider and reader selection. Authorization verdicts are not cached.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CalendarPreparationScope
{
    /**
     * @param array<string, mixed> $root
     */
    private function __construct(
        public array $root,
        public ?AccountAuthority $account,
        public PublicationReadScope $scope,
        public CalendarReadContext $context,
        public ReadFreshnessState $freshness,
    ) {}

    public static function admit(
        Connection $connection,
        ?AuthenticatedAccount $actor,
        Identity $root,
        ReadFreshnessState $freshness,
        PublicationAccess $publicationAccess,
        RoleGrants $roleGrants,
        FreshnessQueries $freshnessQueries,
        OccurrenceMetadataQueries $occurrenceMetadataQueries,
        bool $contentRoot = false,
        bool $deferMetadata = false,
    ): self {
        $access = $publicationAccess;
        $account = $access->actor($actor);
        $metadata = $access->metadata($root, snapshot: true);
        if (false === $metadata || ($contentRoot ? 'content' : 'collection') !== $metadata['kind']) {
            throw new AuthorizationDenied($account, 'publication.read', $root, 'resource.not_found');
        }
        $scope = new PublicationReadScope(account: $account, roleGrants: $roleGrants);
        if ($contentRoot) {
            if (!$access->readable($metadata, $account, $scope)) {
                throw new AuthorizationDenied($account, 'publication.read', $root, 'resource.not_found');
            }
        } else {
            $access->requireCollection($metadata, $account, $scope);
        }
        self::maintenance(parent: (string) $metadata['id'], freshnessQueries: $freshnessQueries);
        $policies = $freshness->view();
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $occurrenceMetadataQueries,
            compact: true,
            metadataConnection: $deferMetadata ? $connection : null,
            sourceContext: $policies->pagination->capturesSource(),
            policies: $policies,
        );
        $context->bind($actor, $account);
        $scope->recordContext($metadata, $context, true);

        return new self($metadata, $account, $scope, $context, $freshness);
    }

    /** Shared temporal-metadata admission after independent root authorization. */
    public static function maintenance(string $parent, FreshnessQueries $freshnessQueries): void
    {
        $row = $freshnessQueries->scopedMaintenance($parent);
        if (false !== $row) {
            if ((bool) $row['maintenance']) {
                throw new OperationFailed(
                    'installation.read_freshness_maintenance',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'installation.unavailable',
                );
            }
        }
    }
}
