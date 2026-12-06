<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Publishing\Persistence\CollectionTimeQueries;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/**
 * Stored collection policy resolves an incoming relative value once, without content-type branches.
 * Common policy/capture/value collaborators keep current context access and clock semantics explicit.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CollectionTimeContext
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private RuleRegistry $providers,
        private CollectionTimeQueries $collectionTimeQueries,
        private PublicationAccess $publicationAccess,
        private InstallationGuard $installationGuard,
        private RoleGrants $roleGrants,
        private RuleQueries $ruleQueries,
    ) {}

    /** @param array<string,mixed>|null $parent Current creation context, never a caller policy verdict */
    public function resolve(PublicationDraft $draft, ?array $parent, AccountAuthority $account): PublicationDraft
    {
        if (null === $draft->time || $draft->time instanceof FixedTimeDefinition) {
            return $draft;
        }
        $time = $this->resolveTime($draft->time, $parent, $account, $draft->contextTimezone);

        return $time instanceof FixedTimeDefinition ? $draft->resolvedTime($time) : $draft;
    }

    /** @param array<string,mixed>|null $parent Current parent metadata; never a supplied policy verdict */
    public function resolveTime(
        RelativeTimeDefinition|ContextTimeInput $time,
        ?array $parent,
        AccountAuthority $account,
        ?string $timezone = null,
    ): FixedTimeDefinition|RelativeTimeDefinition {
        $queries = $this->collectionTimeQueries;
        $policy = null === $parent || 'collection' !== $parent['kind']
            ? false
            : $queries->context(
                (string) $parent['id'],
            );
        if (false === $policy || !(bool) $policy['resolve_relative_from_context']) {
            if (null !== $timezone || $time instanceof ContextTimeInput) {
                throw new OperationFailed(
                    'time.context_not_enabled',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'time.context_not_enabled',
                );
            }

            return $time;
        }
        [$date, $zone] = $this->contextAnchor($parent, $policy, $account);

        return $this->resolved($time, $date, $timezone ?? $zone);
    }

    /** @param array<string,mixed> $parent
     * @param array<string,mixed> $policy
     *
     * @return array{CivilDate,?string}
     */
    private function contextAnchor(array $parent, array $policy, AccountAuthority $account): array
    {
        $access = $this->publicationAccess;
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $access->requireCollection($parent, $account, $scope);
        if (null === $policy['context_uuid']) {
            throw new OperationFailed(
                'time.context_unavailable',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'time.context_unavailable',
            );
        }
        $contextId = Identity::fromBytes((string) $policy['context_uuid']);
        $context = $access->visibleTarget($access->metadata($contextId), $account, $contextId);
        if (false === $context) {
            throw new AuthorizationDenied($account, 'publication.read', $contextId, 'resource.not_found');
        }
        if (!$this->collectionTimeQueries->singleRule((string) $context['id'])) {
            throw new OperationFailed(
                'time.context_unavailable',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'time.context_unavailable',
            );
        }

        return $this->anchor($context);
    }

    /** @param array<string,mixed> $context Independently admitted current content metadata
     * @return array{CivilDate,?string}
     */
    private function anchor(array $context): array
    {
        $version = $this->installationGuard->checkTemporal();
        $this->providers->requireFixedReader();
        $definitions = (new AuthoredRuleDefinitions(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $this->seriesEvaluator,
            ruleQueries: $this->ruleQueries,
        ))->capture([$context], $version, semanticContext: false);
        $rules = $definitions['p' . $context['id']] ?? [];
        if (1 !== \count($rules) || FixedRuleProvider::KEY !== $rules[0]->rule->provider
            || null !== $rules[0]->rule->fields['rrule']
            || [] !== $rules[0]->exceptions) {
            throw new OperationFailed(
                'time.context_ambiguous',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'time.context_ambiguous',
            );
        }
        $rule = $rules[0]->rule;
        $zone = $rule->fields['timezone'];
        $date = 'zoned' === $rule->fields['shape'] ? substr((string) $rule->fields['local_start'], 0, 10)
            : (string) $rule->fields['start_date'];

        return [CivilDate::fromString($date), $zone];
    }

    private function resolved(
        RelativeTimeDefinition|ContextTimeInput $time,
        CivilDate $date,
        ?string $zone,
    ): FixedTimeDefinition {
        if ($time instanceof ContextTimeInput) {
            return $time->resolve(
                $zone ?? throw new OperationFailed(
                    'time.context_timezone_required',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'time.context_timezone_required',
                ),
            );
        }
        $data = json_decode($time->parameters(), true, flags: \JSON_THROW_ON_ERROR)['data'];
        if ('zoned' === $data['shape'] && null === $zone) {
            throw new OperationFailed(
                'time.context_timezone_required',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'time.context_timezone_required',
            );
        }

        return $time->resolveFixed($date, $zone ?? 'UTC');
    }
}
