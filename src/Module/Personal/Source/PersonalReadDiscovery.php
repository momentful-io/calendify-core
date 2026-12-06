<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Fixed\RelativeMembershipCandidates;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use LogicException;

/** Current owner-local planning captures one authorized graph per distinct root, independently of run count.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalReadDiscovery
{
    public function __construct(
        private Connection $connection,
        private ReadFreshness $readFreshness,
        private PersonalGraphDiscovery $personalGraphDiscovery,
        private PublicationAccess $publicationAccess,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
    ) {}

    /** @param array<string,true> $relativeProviders */
    public function discover(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        bool $deferFixedFollows = false,
        ?ReadWindow $window = null,
        array $relativeProviders = [],
        ?ReadPolicy $policies = null,
        ?StreamProfile $profile = null,
    ): PersonalReadPlan {
        if ($source->connection !== $this->connection) {
            throw new LogicException('reader.source_transaction_mismatch');
        }
        $freshness = $this->readFreshness->acquire($policies);
        $pagination = $freshness->pagination;
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            compact: true,
            sourceContext: PaginationPolicy::StrictRestart === $pagination,
            policies: $freshness->view(),
            streamProfile: $profile,
        );
        $context->bind($actor, $source->owner);
        $ignored = [];
        foreach ($source->selections as $selection) {
            if ($context->capturesSource()) {
                $context->append(
                    'personal-selection',
                    [$selection->kind, (string) $selection->target->publication, $selection->target->tuple()],
                );
            }
            if ('ignore' === $selection->kind) {
                $ignored[] = $selection->target;
            }
        }
        $ignores = new PersonalIgnoreSet($ignored);
        $deferFixedFollows = $this->deferFixed($deferFixedFollows, $freshness->view(), $profile);
        $relative = RelativeMembershipCandidates::forRead(
            $source->owner->id,
            $source->runs,
            $context,
            $window,
            $relativeProviders,
        );
        [$metadata, $follows, $runs, $graphs, $time, $deferred] = $this->personalGraphDiscovery->capture(
            $source,
            $ignores,
            $context,
            $deferFixedFollows,
            $relative,
        );
        $policy = new PersonalSourcePolicy();
        $selected = $policy->selected($source->selections, $runs, $graphs, $metadata, $ignores);
        [$public, $whole] = $policy->publicContents($follows, $graphs, $ignores, $selected, $metadata);
        if (null !== $profile) {
            $public = array_filter($public, fn(array $row): bool => $profile->content((string) $row['type_key']));
            $whole = array_intersect_key($whole, $public);
        }

        return new PersonalReadPlan(
            $public,
            $whole,
            $selected,
            array_values($runs),
            $graphs,
            $ignores,
            $context,
            $this->connection,
            $time,
            $deferred,
        );
    }

    private function deferFixed(bool $requested, ReadPolicy $policy, ?StreamProfile $profile = null): bool
    {
        return $requested && (null === $profile || $profile->fixed()) && !$policy->checks->source()
            && PaginationPolicy::LiveKeyset === $policy->pagination;
    }

    /** Fixed own agenda context, admitted before any time evaluation or result paging. */
    public function withinContext(PersonalReadPlan $plan, Identity $context): PersonalReadPlan
    {
        $access = $this->publicationAccess;
        $root = $access->metadata($context);
        $authority = $plan->context->authority();
        if (false === $root || 'collection' !== $root['kind'] || !$access->readable($root, $authority)) {
            throw new AuthorizationDenied($authority, 'publication.read', $context, 'resource.not_found');
        }
        $plan->context->publication($root, true);
        $public = [];
        foreach ($plan->publicContents as $key => $row) {
            if ((string) $row['canonical_schedule_id'] === (string) $root['id']) {
                $public[$key] = $row;
            }
        }
        $selected = array_values(
            array_filter(
                $plan->selections,
                static fn(PersonalSelectionSource $selection): bool => isset($public['p' . $selection->publicationKey]),
            ),
        );

        return new PersonalReadPlan(
            $public,
            array_intersect_key($plan->wholePublic, $public),
            $selected,
            [],
            [],
            $plan->ignores,
            $plan->context,
            $this->connection,
        );
    }
}
