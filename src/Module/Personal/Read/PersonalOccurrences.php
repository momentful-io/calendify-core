<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\ExportSelection;
use Calendify\Core\Module\Calendar\Preparation\CandidateRecovery;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Personal\Preparation\PreparedPersonalSelection;
use Calendify\Core\Module\Personal\ProgrammeProgress;
use Calendify\Core\Module\Personal\Source\PersonalReadDiscovery;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Personal\Source\PersonalSources;
use Calendify\Core\Module\Personal\Source\PersonalSourceSnapshot;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** Complete current owner's public/run temporal union within one authorized read operation.
 * Ordinary reads use autocommit; derived repair runs in a separate transaction.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final class PersonalOccurrences
{
    public function __construct(
        private readonly SeriesEvaluator $seriesEvaluator,
        private readonly SeriesDefinitions $seriesDefinitions,
        private readonly PersonalReadDiscovery $readDiscovery,
        private readonly Connection $connection,
        private readonly PersonalEvaluation $evaluation,
        private readonly PreparedPersonalSelection $prepared,
        private readonly CandidateRecovery $recovery,
        private readonly OperationScope $operationScope,
        private readonly PublicationAccess $publicationAccess,
        private readonly ProgrammeRunQueries $programmeRunQueries,
        private readonly TransactionManager $transactionManager,
        private readonly ReadFreshness $readFreshness,
        private readonly PersonalSources $personalSources,
        private readonly RoleGrants $roleGrants,
        private readonly RuleQueries $ruleQueries,
        private readonly InstallationGuard $installationGuard,
        private readonly CollectionDiscovery $collectionDiscoveryForAnchored,
        private readonly CollectionPeriods $collectionPeriods,
        private readonly ReadLimits $readLimits = new ReadLimits(),
        private ?ReadPolicy $policies = null,
        private ?StreamProfile $profile = null,
        private readonly ?ClockInterface $clock = null,
    ) {}

    /** Current owned-run/context facts needed to choose an export policy, without publication display hydration.
     * @return array{kind:string,type:string,bounds:array{string,string}|null,now:DateTimeImmutable}
     */
    public function exportScope(
        AuthenticatedAccount $actor,
        ?Identity $run,
        ?Identity $context,
        RuleRegistry $rules,
        bool $needBounds,
        string $timezone = 'UTC',
        ?Closure $guard = null,
    ): array {
        $now = $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $work = function () use ($actor, $run, $context, $rules, $needBounds, $guard, $now, $timezone): array {
            $guard?->__invoke();
            if (null !== $actor->clientCredential) {
                throw new AuthorizationDenied(
                    null,
                    'personal.interactive',
                    publicCode: 'selection.interactive_owner_required',
                );
            }
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $owned = null;
            $target = $context;
            if (null !== $run) {
                $owned = $this->programmeRunQueries->owned($account->id, $run);
                if (false === $owned || 'active' !== $owned['state']) {
                    throw new AuthorizationDenied($account, 'programme.read', $run, 'resource.not_found');
                }
                $target = Identity::fromBytes((string) $owned['collection_uuid']);
            }
            [$type, $bounds] = $this->scopeBounds($target, $owned, $account, $rules, $needBounds, $timezone);

            return [
                'kind' => null === $run ? 'agenda' : 'programme_run',
                'type' => $type,
                'bounds' => $bounds,
                'now' => $now,
            ];
        };

        return $this->connection->isTransactionActive() ? $work() : ($this->transactionManager)->read($work);
    }

    /** @param array<string,mixed>|null $owned
     * @return array{string,array{string,string}|null}
     */
    private function scopeBounds(
        ?Identity $target,
        ?array $owned,
        AccountAuthority $account,
        RuleRegistry $rules,
        bool $needBounds,
        string $timezone,
    ): array {
        if (null === $target) {
            return [ScheduleType::KEY, null];
        }
        $access = $this->publicationAccess;
        $policy = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $root = $access->metadata($target);
        if (false === $root) {
            throw new AuthorizationDenied($account, 'publication.read', $target, 'resource.not_found');
        }
        $access->requireCollection($root, $account, $policy);
        $bounds = null;
        if ($needBounds) {
            $bounds = null === $owned ? ($this->collectionPeriods)
                ->view((string) $root['id'], (string) $root['access_version'])?->viewerBounds($timezone)
                : $this->runBounds($owned, $root, $account, $policy, $rules, $timezone);
        }

        return [(string) $root['type_key'], $bounds];
    }

    /** @param array<string,mixed> $run
     * @param array<string,mixed> $root
     *
     * @return array{string,string}|null
     */
    private function runBounds(
        array $run,
        array $root,
        AccountAuthority $account,
        PublicationReadScope $policy,
        RuleRegistry $rules,
        string $timezone,
    ): ?array {
        $id = (string) Identity::fromBytes((string) $run['public_uuid']);
        $periods = (new ProgrammeProgress(
            seriesEvaluator: $this->seriesEvaluator,
            seriesDefinitions: $this->seriesDefinitions,
            providers: $rules,
            installationGuard: $this->installationGuard,
            collectionDiscoveryForAnchored: $this->collectionDiscoveryForAnchored,
            readFreshness: $this->readFreshness,
            ruleQueries: $this->ruleQueries,
            policies: $this->policies,
        ))
            ->periods([$run], [$root], $account, $policy);

        return ($periods[$id] ?? null)?->viewerBounds($timezone);
    }

    /** @return list<TemporalOccurrence> */
    public function read(AuthenticatedAccount $actor, ReadWindow $window): array
    {
        return $this->consume(
            $actor,
            $window,
            static fn(CalendarReadSnapshot $snapshot): array => $snapshot->occurrences,
        );
    }

    /**
     * @param Closure(CalendarReadSnapshot,list<PersonalRunSource>,PersonalReadPlan): T $consume
     *
     * @return T
     * @internal Core-only continuation of the admitted owner/source operation
     *
     * @template T
     *
     */
    public function consume(
        AuthenticatedAccount $actor,
        ReadWindow $window,
        Closure $consume,
        ?CalendarPageRequest $page = null,
        ?Identity $run = null,
        ?Identity $context = null,
    ): mixed {
        $now = $page->now ?? $this->clock?->now();
        $export = $page?->exportSelection;
        $guard = $page?->readGuard;
        $page = $page?->completeWindow ? null : $page;
        $window = $this->readWindow($window, null !== $export);

        $work = function (PersonalSourceSnapshot $source) use (
            $actor,
            $window,
            $consume,
            $page,
            $now,
            $context,
            $export,
            $guard,
        ) {
            $guard?->__invoke();
            $export?->reset();
            if (null !== $page && null === $context) {
                $indexed = $this->prepared->select($actor, $source, $page, $this->policies, $this->profile);
                if (null !== $indexed) {
                    [$plan, $selected] = $indexed;

                    return $consume(new CalendarReadSnapshot([], $plan->context, $plan->connection, $selected, $now),
                        $plan->runs,
                        $plan);
                }
            }
            $plan = $this->readDiscovery
                ->discover(
                    $actor,
                    $source,
                    null !== $page && $this->evaluation->supportsFixedOrdering(),
                    $window,
                    $this->evaluation->relativeUnitReaders(),
                    policies: $this->policies,
                    profile: $this->profile,
                );
            if (null !== $context) {
                $plan = $this->readDiscovery->withinContext($plan, $context);
            }
            if (null !== $page) {
                return $consume(
                    new CalendarReadSnapshot([],
                        $plan->context,
                        $plan->connection,
                        $this->evaluation->page($plan, $page),
                        $now),
                    $plan->runs,
                    $plan,
                );
            }

            return $consume($this->completeSnapshot($plan, $window, $export, $now), $plan->runs, $plan);
        };
        $requests = [];
        $result = $this->personalSources->consume(
            $actor,
            function (PersonalSourceSnapshot $source) use ($work, &$requests): mixed {
                $result = $work($source);
                $operation = $this->operationScope->current() ?? throw new LogicException(
                    'transaction.metadata_missing',
                );
                $requests = $operation->candidateRecovery;

                return $result;
            },
            $run,
        );
        if ([] !== $requests) {
            $this->recovery->advance($actor, $requests, $this->policies);
        }

        return $result;
    }

    private function readWindow(ReadWindow $window, bool $export): ReadWindow
    {
        $maximum = $export ? max($this->readLimits->maxWindowDays, $window->dateFrom->daysUntil($window->dateUntil))
            : $this->readLimits->maxWindowDays;

        return new ReadWindow($window->dateFrom, $window->dateUntil, $window->utcFrom, $window->utcUntil, $maximum);
    }

    private function completeSnapshot(
        PersonalReadPlan $plan,
        ReadWindow $window,
        ?ExportSelection $export,
        ?DateTimeImmutable $now,
    ): CalendarReadSnapshot {
        $items = null !== $export
            ? $this->evaluation->export(
                $plan,
                $window,
                $export,
                $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
            )
            : $this->evaluation->evaluate($plan, $window);

        return new CalendarReadSnapshot($items, $plan->context, $plan->connection, now: $now);
    }

    /** Keep trusted installed content/provider restrictions; only explicit session likes are sources. */
    public function favoriteSessions(): self
    {
        $base = $this->profile ?? new StreamProfile('unrestricted/1');
        $types = $base->content(SessionType::KEY) ? [SessionType::KEY] : [];
        $profile = new StreamProfile('favorite-sessions/1', $types, [], $base->providers, $base->capabilities);

        $reader = clone $this;
        $reader->profile = $profile;
        $reader->policies = $this->policies;

        return $reader;
    }

    public function forSearch(): self
    {
        $policy = ($this->policies ?? $this->readFreshness->configuration())->forSearch();

        $reader = clone $this;
        $reader->profile = $this->profile;
        $reader->policies = $policy;

        return $reader;
    }
}
