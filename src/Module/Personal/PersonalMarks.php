<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\PersonalMarkState;
use Calendify\Core\Api\PersonalUse\PersonalMarksInterface;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use LogicException;
use Psr\Clock\ClockInterface;

/**
 * Own personal actions and page state share current authority, source and exact tuple admission.
 * Existing time/graph/value/SQL collaborators stay explicit; no parallel selection subsystem.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalMarks implements PersonalMarksInterface
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private ClockInterface $clock,
        private TypeRegistry $types,
        private PublicationAccess $publicationAccess,
        private ProgrammeRunQueries $programmeRunQueries,
        private PersonalMarkWorkflow $personalMarkWorkflow,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private RuleQueries $ruleQueries,
        private OperationAvailability $operationAvailability,
        private CollectionDiscovery $collectionDiscoveryForCompactForAnchored,
        private PublicationReadRows $publicationReadRowsForCompact,
        private FreshnessQueries $freshnessQueries,
        private RoleGrants $roleGrants,
        private PersonalSourceQueries $personalSourceQueries,
    ) {}

    public function has(AuthenticatedAccount $actor, Identity|SelectionTarget $target, string $kind): bool
    {
        $target = $target instanceof Identity ? SelectionTarget::publication($target) : $target;
        $read = function () use ($actor, $target, $kind): bool {
            [$row, $account, $normalized] = $this->context($actor, $target, $kind);
            if (false === $this->publicationAccess->visibleTarget($row, $account, $target->publication)) {
                return false;
            }
            if (null !== $target->run && false === $this->programmeRunQueries->owned($account->id, $target->run)) {
                return false;
            }

            return $this->personalMarkWorkflow->has($account->id, $row, $normalized, $target);
        };
        $transactions = $this->transactionManager;

        return $transactions->read($read);
    }

    /** @return array{array<string, mixed>, AccountAuthority, string} */
    private function context(AuthenticatedAccount $actor, SelectionTarget $target, string $kind): array
    {
        $this->kind($kind);
        if ('follow' === $kind && null !== $target->series) {
            throw new InvalidInput('selection.collection_target_required');
        }
        [$row, $account] = $this->publicationAccess->lock($actor, $target->publication);
        self::requireHuman(account: $account, personalSourceQueries: $this->personalSourceQueries);

        return [$row, $account, self::normalized($kind, $row)];
    }

    private function kind(string $kind): void
    {
        if (!\in_array($kind, ['follow', 'like', 'agenda', 'ignore', 'share'], true)) {
            throw new InvalidInput('selection.invalid_kind');
        }
    }

    private static function requireHuman(AccountAuthority $account, PersonalSourceQueries $personalSourceQueries): void
    {
        if (null !== $account->client || 'user' !== $personalSourceQueries->personalOwnerKind($account)) {
            throw new AuthorizationDenied(
                $account,
                'selection.interactive',
                publicCode: 'selection.interactive_owner_required',
            );
        }
    }

    /** @param array<string,mixed> $row */
    private static function normalized(string $kind, array $row): string
    {
        return 'like' === $kind && SessionType::KEY === $row['type_key'] ? 'agenda' : $kind;
    }

    public function clearFavorite(
        AuthenticatedAccount $actor,
        SelectionTarget $target,
        bool $includePublication = false,
    ): void {
        $this->transactionManager->run(function () use ($actor, $target, $includePublication): void {
            [$row, $account, $normalized] = $this->context($actor, $target, 'like');
            $targets = [$target->key() => $target];
            if ($includePublication) {
                $whole = SelectionTarget::publication($target->publication);
                $targets[$whole->key()] = $whole;
            }
            $workflow = $this->personalMarkWorkflow;
            $now = $this->clock->now();
            foreach ($targets as $removed) {
                $workflow->set($account->id, $row, $normalized, false, $now, $removed);
            }
        });
    }

    public function set(
        AuthenticatedAccount $actor,
        Identity|SelectionTarget $target,
        string $kind,
        bool $enabled,
    ): void {
        $target = $target instanceof Identity ? SelectionTarget::publication($target) : $target;
        $this->transactionManager->run(function () use ($actor, $target, $kind, $enabled): void {
            [$row, $account, $normalized] = $this->context($actor, $target, $kind);
            $series = $run = null;
            if ($enabled) {
                if (!$this->publicationAccess->readable($row, $account)) {
                    throw new AuthorizationDenied($account, 'selection.' . $kind, $target->publication);
                }
                if ('follow' === $kind) {
                    $this->operationAvailability->require((string) $row['type_key'] . '.subscribe');
                    $this->requireFollowable($row);
                }
                [$series, $run] = $this->requireOriginal($row, $account, $target);
            }
            $this->personalMarkWorkflow->set(
                $account->id,
                $row,
                $normalized,
                $enabled,
                $this->clock->now(),
                $target,
                $series,
                $run,
            );
        });
    }

    /** @param array<string,mixed> $row */
    private function requireFollowable(array $row): void
    {
        if ('collection' !== $row['kind']) {
            throw new OperationFailed('selection.not_followable');
        }
        if ($this->types->definition((string) $row['type_key'])->personallyStartable) {
            throw new OperationFailed('programme.start_required');
        }
    }

    /** @param array<string,mixed> $row
     * @return array{?string,?string}
     */
    private function requireOriginal(array $row, AccountAuthority $account, SelectionTarget $target): array
    {
        if (null === $target->series) {
            return [null, null];
        }
        if ('content' !== $row['kind']) {
            throw new InvalidInput('selection.content_required');
        }
        $version = $this->installationGuard->checkTemporal();
        $size = $this->ruleQueries->singleRuleSize($target->series, $row, false);
        if (false === $size) {
            throw new InvalidInput('selection.invalid_target');
        }
        $capture = new AuthoredRuleDefinitions(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $this->seriesEvaluator,
            ruleQueries: $this->ruleQueries,
        );
        $definitions = $capture->capture([$row],
            $version,
            static fn(string $content, string $series): bool => $content === (string) $row['id']
                && $series === (string) $size['id'],
            semanticContext: false);
        $definitions = $definitions['p' . $row['id']] ?? [];
        if (1 !== \count($definitions)) {
            throw new OperationFailed('selection.target_identity_conflict');
        }
        [$anchor, $run] = $this->anchor($account, $target);
        $definition = $definitions[0];
        $original = $definition->prepared->original($anchor, (string) $target->originalKey);
        $added = array_any(
            $definition->exceptions,
            static fn(OccurrenceException $exception): bool => $exception->originalKey === $target->originalKey
                && 'add' === $exception->action,
        );
        if (null === $original && !$added) {
            throw new InvalidInput('selection.invalid_original_key');
        }

        return [(string) $size['id'], $run];
    }

    /** @return array{?RuleAnchor,?string} */
    private function anchor(AccountAuthority $account, SelectionTarget $target): array
    {
        if (null === $target->run) {
            return [null, null];
        }
        $run = $this->programmeRunQueries->owned($account->id, $target->run);
        if (false === $run || 'active' !== $run['state']) {
            throw new AuthorizationDenied($account, 'selection.personal', $target->run, 'resource.not_found');
        }
        $access = $this->publicationAccess;
        $root = $access->visibleTarget(
            $access->metadata(Identity::fromBytes((string) $run['collection_uuid'])),
            $account,
            $target->run,
        );
        if (false === $root) {
            throw new AuthorizationDenied($account, 'selection.personal', $target->run, 'resource.not_found');
        }

        return $this->pathAnchor($account, $target, $root, $run);
    }

    /** @param array<string,mixed> $root Independently authorized run collection
     * @param array<string,mixed> $run Current own active participation
     *
     * @return array{RuleAnchor,string}
     */
    private function pathAnchor(AccountAuthority $account, SelectionTarget $target, array $root, array $run): array
    {
        CalendarPreparationScope::maintenance(parent: (string) $root['id'], freshnessQueries: $this->freshnessQueries);
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $anchor = null;
        foreach (($this->collectionDiscoveryForCompactForAnchored)->fromRoot($root, $account, $scope) as $rows) {
            foreach ($rows as $row) {
                if ($row['placement_path'] === (string) $target->path
                    && $row['public_uuid'] === $target->publication->bytes()) {
                    $anchor = new RuleAnchor(
                        $target->run ?? throw new LogicException('selection.run_required'),
                        Identity::fromBytes((string) $run['collection_uuid']),
                        CivilDate::fromString((string) $run['anchor_date']),
                        (string) $run['timezone'],
                        PlacementPath::fromString((string) $row['placement_path']),
                        (int) $row['composed_days'],
                        (int) $row['composed_seconds'],
                    );
                }
            }
        }
        if (null === $anchor) {
            throw new AuthorizationDenied($account, 'selection.personal', $target->run, 'resource.not_found');
        }

        return [$anchor, (string) $run['id']];
    }

    /** @param array<array-key,mixed> $targets Validated at this public operation boundary
     * @return array<string,PersonalMarkState>
     */
    public function states(AuthenticatedAccount $actor, array $targets): array
    {
        return $this->transactionManager->read(
            fn(): array => self::currentStates(
                account: ($this->publicationAccess)->actor($actor),
                targets: $targets,
                publicationAccess: $this->publicationAccess,
                publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
                personalSourceQueries: $this->personalSourceQueries,
                roleGrants: $this->roleGrants,
            ),
        );
    }

    /** Shared internal read using the caller's admitted account; never an adapter entry point.
     * Outermost public operation admission stays mandatory.
     *
     * @param array<array-key,mixed> $targets
     *
     * @return array<string,PersonalMarkState>
     */
    public static function currentStates(
        AccountAuthority $account,
        array $targets,
        PublicationAccess $publicationAccess,
        PublicationReadRows $publicationReadRowsForCompact,
        PersonalSourceQueries $personalSourceQueries,
        RoleGrants $roleGrants,
    ): array {
        if (\count($targets) > 100 || !array_is_list($targets)) {
            throw new InvalidInput('selection.invalid_batch');
        }
        self::requireHuman(account: $account, personalSourceQueries: $personalSourceQueries);
        $access = $publicationAccess;
        $unique = [];
        foreach ($targets as $target) {
            if (!$target instanceof SelectionTarget) {
                throw new InvalidInput('selection.invalid_target');
            }
            $key = $target->key();
            if (isset($unique[$key]) && !$unique[$key]->sameAs($target)) {
                throw new OperationFailed('selection.hash_collision');
            }
            $unique[$key] = $target;
        }
        $rows = $publicationReadRowsForCompact->loadPublic(
            array_values(
                array_unique(
                    array_map(static fn(SelectionTarget $target): string => $target->publication->bytes(), $unique),
                ),
            ),
        );
        $readable = $access->readableBatch(
            $rows,
            $account,
            new PublicationReadScope(account: $account, roleGrants: $roleGrants),
        );

        $states = self::pageStates(
            account: $account,
            targets: self::includingPublications($unique),
            readable: $readable,
            personalSourceQueries: $personalSourceQueries,
        );

        return self::withPublicationStates($unique, $states);
    }

    /** @param array<string,SelectionTarget> $targets
     * @param list<array<string,mixed>> $readable
     *
     * @return array<string,PersonalMarkState>
     */
    private static function pageStates(
        AccountAuthority $account,
        array $targets,
        array $readable,
        PersonalSourceQueries $personalSourceQueries,
    ): array {
        $metadata = [];
        foreach ($readable as $row) {
            $metadata[bin2hex((string) $row['public_uuid'])] = $row;
        }
        $wanted = [];
        $byTuple = [];
        $result = array_fill_keys(array_keys($targets), new PersonalMarkState());
        foreach ($targets as $target) {
            $row = $metadata[bin2hex($target->publication->bytes())] ?? null;
            if (null !== $row) {
                $wanted[] = [(string) $row['id'], $target];
                $byTuple[$row['id'] . ':' . self::normalized('like', $row) . ':' . $target->key()] = $target;
                $byTuple[$row['id'] . ':ignore:' . $target->key()] = $target;
            }
        }
        $kinds = ['like', 'agenda', 'ignore'];
        foreach (($personalSourceQueries)->pageSelections($account->id, $wanted, $kinds) as $row) {
            $target = $byTuple[$row['publication_id'] . ':' . $row['kind'] . ':' . bin2hex((string) $row['target_key'])]
                ?? null;
            if (null !== $target) {
                $result[$target->key()] = self::savedState($row, $target, $result[$target->key()]);
            }
        }

        return $result;
    }

    /** @param array<string,mixed> $row Current own selection, including current participation ownership */
    private static function savedState(array $row, SelectionTarget $target, PersonalMarkState $prior): PersonalMarkState
    {
        PersonalMarkWorkflow::requireTarget($row, $target);
        if (null !== $target->run && null === $row['owned_run']) {
            return $prior;
        }

        return new PersonalMarkState(
            $prior->favorite || 'ignore' !== $row['kind'],
            $prior->ignored || 'ignore' === $row['kind'],
        );
    }

    /** @param array<string,SelectionTarget> $targets
     * @return array<string,SelectionTarget>
     */
    private static function includingPublications(array $targets): array
    {
        $expanded = $targets;
        foreach ($targets as $target) {
            $publication = SelectionTarget::publication($target->publication);
            $expanded[$publication->key()] = $publication;
        }

        return $expanded;
    }

    /** @param array<string,SelectionTarget> $targets
     * @param array<string,PersonalMarkState> $states
     *
     * @return array<string,PersonalMarkState>
     */
    private static function withPublicationStates(array $targets, array $states): array
    {
        $result = [];
        foreach ($targets as $key => $target) {
            $own = $states[$key];
            $publication = $states[SelectionTarget::publication($target->publication)->key()];
            $result[$key] = new PersonalMarkState(
                $own->favorite,
                $own->ignored,
                null !== $target->series && $publication->favorite,
                null !== $target->series && $publication->ignored,
            );
        }

        return $result;
    }
}
