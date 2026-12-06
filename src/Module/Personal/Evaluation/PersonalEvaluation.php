<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Evaluation;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Fixed\FixedRuleIterator;
use Calendify\Core\Module\Calendar\Fixed\PreparedFixedScope;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarOrdering;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\CalendarPageSelection;
use Calendify\Core\Module\Calendar\Page\ExportSelection;
use Calendify\Core\Module\Calendar\Page\FixedOccurrenceSelection;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedSourceContext;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedSourceVerification;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Personal\Read\PersonalDefinitionCapture;
use Calendify\Core\Module\Personal\Read\PersonalFixedSelection;
use Calendify\Core\Module\Personal\Read\PersonalRuleScope;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\OccurrenceSet;
use Calendify\Core\Module\Time\RelativeUnitMemo;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Current public/run union, with shared fixed facts and one canonical exceptional-unit evaluator.
 * Page selection reuses the calendar iterator/merge; general providers and runs retain their contracts.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalEvaluation
{
    public function __construct(
        private RunEvaluation $runEvaluation,
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private RuleRegistry $providers,
        private TypeRegistry $types,
        private ReadFreshness $readFreshness,
        private FixedSourceContext $fixedSourceContext,
        private FixedSourceVerification $fixedSourceVerification,
        private InstallationGuard $installationGuard,
        private RuleQueries $ruleQueries,
        private PublicationAccess $publicationAccess,
        private SelectionQueries $selectionQueries,
        private RoleGrants $roleGrants,
        private FixedReadQueries $fixedReadQueries,
        private PublicationReadRows $publicationReadRowsForCompact,
    ) {}

    /** Share the existing pure time memo across bounded fallback batches, with a finite retained set. */
    public function fallbackUnits(ReadWindow $window): RelativeUnitMemo
    {
        return new RelativeUnitMemo(
            $this->seriesEvaluator,
            $this->providers->relativeUnitReaders(),
            $window,
            maxEntries: 512,
        );
    }

    /** @return array<string,true> Installed common semantics only; no SQL supplied by extensions. */
    public function relativeUnitReaders(): array
    {
        return $this->providers->relativeUnitReaders();
    }

    /** @return array{list<TemporalOccurrence>,?OccurrenceOrderKey} */
    public function page(
        PersonalReadPlan $plan,
        CalendarPageRequest $page,
        bool $retainExtra = false,
        ?RelativeUnitMemo $memo = null,
    ): array {
        if (null !== $page->exportSelection?->simpleLimit()) {
            return (new CalendarOrdering())->page(
                $this->export(
                    $plan,
                    $page->window->evaluation,
                    $page->exportSelection->fork(),
                    $page->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
                ),
                $page->window,
                $page->continuation,
                $page->size,
                retainExtra: $retainExtra,
            );
        }
        // A provider with another implementation keeps the authoritative contract and its fault checks.
        if (!$this->ordered($plan)) {
            return (new CalendarOrdering())->page(
                $this->evaluate($plan, $page->window->evaluation, $memo),
                $page->window,
                $page->continuation,
                $page->size,
                retainExtra: $retainExtra,
            );
        }
        $freshness = $this->readFreshness;
        $state = $plan->context->policies ?? $freshness->acquire()->view();
        $environment = $freshness->environment($this->providers);
        $shared = new PersonalFixedSelection(plan: $plan, selectionQueries: $this->selectionQueries);
        if ([] === $shared->contents && [] === $plan->directFollows) {
            return (new CalendarOrdering())->page(
                $this->evaluate($plan, $page->window->evaluation, $memo),
                $page->window,
                $page->continuation,
                $page->size,
                retainExtra: $retainExtra,
            );
        }
        [$where, $parameters, $types] = $shared->sourceScope();
        if (!$this->sourceSupported(shared: $shared, state: $state)) {
            return (new CalendarOrdering())->page(
                $this->evaluate($plan, $page->window->evaluation, $memo),
                $page->window,
                $page->continuation,
                $page->size,
                retainExtra: $retainExtra,
            );
        }
        $this->providers->requireFixedReader();
        $plan->context->append('personal-ordering', ['shared-fixed/3']);
        $plan->context->appendDigest('personal-fixed-environment', $environment);
        if (PaginationPolicy::StrictRestart === $state->pagination) {
            $plan->context->appendDigest(
                'personal-fixed-source',
                $this->fixedSourceContext->digest($where, $parameters, $types),
            );
        }
        $capture = new PersonalDefinitionCapture(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $this->seriesEvaluator,
            types: $this->types,
            installationGuard: $this->installationGuard,
            ruleQueries: $this->ruleQueries,
        );
        [$definitions, $roots, $timeVersion, $ruleScope] = $capture->capture(
            $plan,
            true,
            $shared,
            $page->window->evaluation,
        );
        $sharedPublic = $this->publicSources($plan, $shared);
        $set = new OccurrenceSet();
        $set->add(
            (new PublicUnitEvaluation($this->seriesEvaluator))->evaluate(
                $plan,
                $definitions,
                $ruleScope,
                $page->window->evaluation,
                $sharedPublic,
            ),
        );
        $set->add(
            $this->runEvaluation->evaluateCaptured(
                $plan,
                $definitions,
                $roots,
                $page->window->evaluation,
                $memo,
            ),
        );
        $capture->finish($timeVersion);
        $policy = new PublicationReadScope(account: $plan->context->authority(), roleGrants: $this->roleGrants);
        $scope = PreparedFixedScope::forSelection(
            connection: $plan->connection,
            wholeContents: $shared->whole,
            rules: $shared->rules,
            account: $plan->context->authority(),
            policy: $policy,
            publicationAccess: $this->publicationAccess,
            fixedReadQueries: $this->fixedReadQueries,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            filter: fn(array $row): bool => $this->fixedCandidate($plan, $ruleScope, $row),
            followedRoots: $plan->directFollows,
        );
        $ordered = new FixedOccurrenceSelection(
            new FixedRuleIterator(
                connection: $plan->connection,
                prepared: $scope,
                fixedReadQueries: $this->fixedReadQueries,
            ),
        );
        $selection = new CalendarPageSelection($page->size);
        $selection->offer($ordered->candidates($set->values(), $page->window, $page->continuation, $page->size));
        $selected = $selection->finish($retainExtra);
        $rows = $scope->pageMetadata($selected[0]);
        $plan->context->preparedMetadata($rows, array_map(strval(...), array_column($rows, 'publisher_id')));

        return $selected;
    }

    /** @return list<TemporalOccurrence> */
    public function export(
        PersonalReadPlan $plan,
        ReadWindow $window,
        ExportSelection $selection,
        DateTimeImmutable $now,
    ): array {
        $evaluator = $this->seriesEvaluator;
        $capture = new PersonalDefinitionCapture(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $evaluator,
            types: $this->types,
            installationGuard: $this->installationGuard,
            ruleQueries: $this->ruleQueries,
        );
        [$definitions, $roots, $timeVersion, $scope] = $capture->capture($plan, true, window: $window);
        $snapshot = new CalendarReadSnapshot([], $plan->context, $plan->connection, now: $now);
        $selection->offer(
            $snapshot,
            (new PublicUnitEvaluation($evaluator))->iterate($plan, $definitions, $scope, $window),
        );
        $selection->offer($snapshot, $this->runEvaluation->iterateCaptured($plan, $definitions, $roots, $window));
        $capture->finish($timeVersion);

        return $selection->items();
    }

    private function ordered(PersonalReadPlan $plan): bool
    {
        return $this->supportsFixedOrdering()
            && (null === $plan->context->streamProfile
                || $plan->context->streamProfile->fixed());
    }

    public function supportsFixedOrdering(): bool
    {
        return ($this->providers->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            === RuleRegistry::FIXED_PREPARATION_IDENTITY;
    }

    /** @return list<TemporalOccurrence> */
    public function evaluate(PersonalReadPlan $plan, ReadWindow $window, ?RelativeUnitMemo $memo = null): array
    {
        $evaluator = $this->seriesEvaluator;
        $capture = new PersonalDefinitionCapture(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $evaluator,
            types: $this->types,
            installationGuard: $this->installationGuard,
            ruleQueries: $this->ruleQueries,
        );
        [$definitions, $roots, $timeVersion, $scope] = $capture->capture($plan, true, window: $window);
        $set = new OccurrenceSet();
        $set->add((new PublicUnitEvaluation($evaluator))->evaluate($plan, $definitions, $scope, $window));
        $set->add($this->runEvaluation->evaluateCaptured($plan, $definitions, $roots, $window, $memo));
        $capture->finish($timeVersion);

        return $set->values();
    }

    private function sourceSupported(
        PersonalFixedSelection $shared,
        ReadPolicy $state,
    ): bool {
        [$where, $parameters, $types] = $shared->sourceScope();

        return !$state->checks->source()
            || $this->fixedSourceVerification->check(
                $where,
                $parameters,
                $types,
            )['supported'];
    }

    /** @return array<string,true> */
    private function publicSources(PersonalReadPlan $plan, PersonalFixedSelection $shared): array
    {
        $sharedPublic = [];
        foreach ($plan->publicContents as $key => $row) {
            if (isset($shared->contents[$key])) {
                $sharedPublic[(string) Identity::fromBytes((string) $row['public_uuid'])] = true;
            }
        }

        return $sharedPublic;
    }

    /** @param array<string,mixed> $row Current-authorized native candidate, before page truncation. */
    private function fixedCandidate(
        PersonalReadPlan $plan,
        PersonalRuleScope $ruleScope,
        array $row,
    ): bool {
        if (null !== $plan->context->streamProfile
            && !$plan->context->streamProfile->content(
                (string) $row['source_type_key'],
            )) {
            return false;
        }
        $target = SelectionTarget::occurrence(
            Identity::fromBytes((string) $row['content_uuid']),
            Identity::fromBytes((string) $row['series_uuid']),
            'unit',
        );

        return ((bool) ($row['source_followed'] ?? false) || $ruleScope->includes($target))
            && !$plan->ignores->target(
                $target,
            );
    }
}
