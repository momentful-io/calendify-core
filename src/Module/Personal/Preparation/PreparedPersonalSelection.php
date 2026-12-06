<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Preparation;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\IndexedOccurrenceSelection;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Persistence\UnitPreparationQueries;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Persistence\PersonalRemainderQueries;
use Calendify\Core\Module\Personal\Source\PersonalReadDiscovery;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\TimeDataVersion;

/** Choose prepared, indexed or canonical work within the operation-local source read. Selection remains autocommit; conditional preparation is separate.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PreparedPersonalSelection
{
    public function __construct(
        private PersonalReadDiscovery $readDiscovery,
        private RuleRegistry $providers,
        private PersonalEvaluation $evaluation,
        private PersonalSourceAdmission $personalSourceAdmission,
        private IndexedOccurrenceSelection $indexedOccurrenceSelection,
        private UnitPreparationQueries $unitPreparationQueries,
        private PersonalRemainderQueries $personalRemainderQueries,
        private RoleGrants $roleGrants,
        private PublicationAccess $publicationAccess,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private CalendarMemberships $calendarMembershipsForCompact,
    ) {}

    /** @return array{PersonalReadPlan,array{list<TemporalOccurrence>,?OccurrenceOrderKey}}|null */
    public function select(
        AuthenticatedAccount $actor,
        PersonalSourceSnapshot $source,
        CalendarPageRequest $page,
        ?ReadPolicy $policies,
        ?StreamProfile $profile,
    ): ?array {
        if (!$this->evaluation->supportsFixedOrdering()) {
            return null;
        }
        $admitted = $this->personalSourceAdmission->capture($actor, $source, $page, $policies, $profile);
        if (null === $admitted) {
            return null;
        }
        $plan = $admitted->plan;
        $fallback = [] !== $admitted->missing || $admitted->selections;
        $selected = $this->indexedOccurrenceSelection
            ->select(
                $admitted->roots,
                $admitted->runs,
                $plan->context,
                $page,
                $plan->ignores,
                $admitted->contents,
                $admitted->positive,
                retainExtra: $fallback,
                unitIdentity: $admitted->unitFacts ? $this->providers->preparationIdentity(
                    (new TimeDataVersion())->current(),
                ) : null,
            );
        if ($fallback) {
            $selected = (new MissingPersonalSources(
                readDiscovery: $this->readDiscovery,
                evaluation: $this->evaluation,
                providers: $this->providers,
                policies: $policies,
                profile: $profile,
                indexedOccurrenceSelection: $this->indexedOccurrenceSelection,
                unitPreparationQueries: $this->unitPreparationQueries,
                personalRemainderQueries: $this->personalRemainderQueries,
                roleGrants: $this->roleGrants,
                publicationAccess: $this->publicationAccess,
                occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
                calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
            ))->select($actor, $source, $admitted, $selected[0], $page);
        }

        return [$plan, $selected];
    }
}
