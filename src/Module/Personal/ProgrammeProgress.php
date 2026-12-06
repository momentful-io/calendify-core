<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\OccurrenceExceptions;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Generator;
use InvalidArgumentException;

/**
 * Read-only span/envelope projection reuses current authorized graphs, prepared units and exception policy.
 * The explicit temporal/value/capture dependencies avoid another evaluator, copied run or stored end.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ProgrammeProgress
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private RuleRegistry $providers,
        private InstallationGuard $installationGuard,
        private CollectionDiscovery $collectionDiscoveryForAnchored,
        private ReadFreshness $readFreshness,
        private RuleQueries $ruleQueries,
        private ?ReadPolicy $policies = null,
    ) {}

    /** @return array{int,?int,?string} Civil day, known span and inclusive derived end; no activity state. */
    public static function fields(string $anchorDate, string $timezone, DateTimeImmutable $now, ?int $spanDays): array
    {
        $anchor = CivilDate::fromString($anchorDate);
        $today = CivilDate::fromString($now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));

        return [
            max(0, $anchor->daysUntil($today) + 1),
            $spanDays,
            null !== $spanDays && $spanDays > 0 ? (string) $anchor->plusDays($spanDays - 1) : null,
        ];
    }

    /** @param list<array<string,mixed>> $runs Own rows only
     * @param list<array<string,mixed>> $roots Independently readable, currently startable roots only
     *
     * @return array<string,int|null> Run UUID -> current visible scheduled span, null when unavailable
     */
    public function spans(array $runs, array $roots, AccountAuthority $account, PublicationReadScope $scope): array
    {
        return array_map(static fn(array $projection): ?int => $projection[0],
            $this->projections($runs, $roots, $account, $scope));
    }

    /** @param list<array<string,mixed>> $runs
     * @param list<array<string,mixed>> $roots
     *
     * @return array<string,array{?int,?CollectionPeriod}>
     */
    private function projections(
        array $runs,
        array $roots,
        AccountAuthority $account,
        PublicationReadScope $scope,
    ): array {
        if ([] === $roots) {
            return [];
        }
        $version = $this->version();
        if (null === $version) {
            return [];
        }
        $groups = [];
        foreach ($runs as $run) {
            $groups['p' . $run['collection_id']][] = $run;
        }
        $result = [];
        foreach ($roots as $root) {
            [$leaves, $definitions] = $this->capture($root, $account, $scope, $version);
            foreach ($groups['p' . $root['id']] ?? [] as $run) {
                $key = (string) Identity::fromBytes((string) $run['public_uuid']);
                try {
                    $result[$key] = null === $definitions ? [null, null] : $this->project($run, $leaves, $definitions);
                } catch (InvalidArgumentException) {
                    // Invalid/unsupported authored time cannot invent a finite completion total.
                    $result[$key] = [null, null];
                }
            }
        }
        if ($version !== $this->installationGuard->checkTemporal()) {
            throw new OperationFailed('time.data_changed_during_resolution');
        }

        return $result;
    }

    private function version(): ?string
    {
        try {
            return $this->installationGuard->checkTemporal();
        } catch (DomainException $failure) {
            if ('time.data_upgrade_required' !== $failure->getMessage()) {
                throw $failure;
            }

            return null;
        }
    }

    /** @param array<string,mixed> $root
     * @return array{list<array<string,mixed>>,array<string,list<PreparedRuleDefinition>>|null}
     */
    private function capture(
        array $root,
        AccountAuthority $account,
        PublicationReadScope $scope,
        string $version,
    ): array {
        $leaves = $owners = [];
        foreach (($this->collectionDiscoveryForAnchored)->fromRoot($root, $account, $scope) as $batch) {
            foreach ($batch as $leaf) {
                $leaves[] = $leaf;
                $owners['p' . $leaf['id']] = $leaf;
            }
        }
        $definitions = [];
        $policy = $this->policies ?? $this->readFreshness->configuration();
        $capture = new AuthoredRuleDefinitions(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $this->seriesEvaluator,
            ruleQueries: $this->ruleQueries,
            temporalOnly: !$policy->checks->source(),
        );
        try {
            foreach (array_chunk(array_values($owners), 500) as $batch) {
                $definitions += $capture->capture($batch, $version, semanticContext: false);
            }
        } catch (InvalidArgumentException) {
            return [$leaves, null];
        } catch (DomainException $failure) {
            if (!\in_array($failure->getMessage(), ['time.provider_unavailable', 'payload.unsupported'], true)) {
                throw $failure;
            }

            return [$leaves, null];
        }

        return [$leaves, $definitions];
    }

    /** @param array<string,mixed> $run
     * @param list<array<string,mixed>> $leaves
     * @param array<string,list<PreparedRuleDefinition>> $definitions
     *
     * @return array{?int,?CollectionPeriod}
     */
    private function project(array $run, array $leaves, array $definitions): array
    {
        $date = CivilDate::fromString((string) $run['anchor_date']);
        $zone = new DateTimeZone((string) $run['timezone']);
        $units = $this->providers->relativeUnitReaders();
        $days = 0;
        $bounds = [
            'dateFrom' => (string) $date,
            'dateUntil' => (string) $date->plusDays(1),
            'startUtc' => null,
            'endUtc' => null,
        ];
        foreach ($leaves as $leaf) {
            $rules = $definitions['p' . $leaf['id']] ?? [];
            if ([] === $rules) {
                return [null, null];
            }
            $anchor = new RuleAnchor(
                Identity::fromBytes((string) $run['public_uuid']),
                Identity::fromBytes((string) $run['collection_uuid']),
                $date,
                (string) $run['timezone'],
                PlacementPath::fromString((string) $leaf['placement_path']),
                (int) $leaf['composed_days'],
                (int) $leaf['composed_seconds'],
            );
            foreach ($rules as $rule) {
                if (!isset($units[$rule->rule->provider]) || 'relative' !== $rule->rule->fields['shape']) {
                    return [null, null];
                }
                $slots = $this->slots($rule, $anchor);
                if (null === $slots) {
                    return [null, null];
                }
                foreach ($slots as $slot) {
                    $days = max($days, $date->daysUntil($this->lastDate($slot->time, $zone)) + 1);
                    $bounds = $this->extend($bounds, $slot->time);
                }
            }
        }

        $until = $date->plusDays(max(1, $days));
        $resolver = new LocalTimeResolver();
        $bounds['dateUntil'] = max($bounds['dateUntil'], (string) $until);
        $bounds['startUtc'] = min(
            $bounds['startUtc'] ?? '9999',
            $resolver
                ->startOfDate($date, $zone)->format('Y-m-d H:i:s.u'),
        );
        $bounds['endUtc'] = max(
            $bounds['endUtc'] ?? '',
            $resolver
                ->startOfDate($until, $zone)->format('Y-m-d H:i:s.u'),
        );

        return [
            $days,
            new CollectionPeriod(
                true, $bounds['dateFrom'], $bounds['dateUntil'], $bounds['startUtc'], $bounds['endUtc'],
            ),
        ];
    }

    /** @return Generator<int,OccurrenceSlot>|null */
    private function slots(PreparedRuleDefinition $rule, RuleAnchor $anchor): ?Generator
    {
        try {
            $time = $rule->prepared->original($anchor, 'unit');
        } catch (DomainException $failure) {
            if ('time.date_seconds_unsupported' !== $failure->getMessage()) {
                throw $failure;
            }

            return null;
        }

        return (static function () use ($rule, $anchor, $time): Generator {
            $policy = new OccurrenceExceptions();
            if (null !== $time && $policy->keepsOriginal('unit', $rule->exceptions)) {
                yield new OccurrenceSlot('unit', $time);
            }
            yield from $policy->replacements(
                $rule->exceptions,
                null,
                static fn(string $key): bool => null !== $rule->prepared->original($anchor, $key),
            );
        })();
    }

    private function lastDate(OccurrenceTime $time, DateTimeZone $zone): CivilDate
    {
        if ('zoned' !== $time->shape) {
            return null === $time->endDate
                ? CivilDate::fromString((string) $time->startDate)
                : CivilDate::fromString(
                    $time->endDate,
                )->plusDays(-1);
        }
        $instant = new DateTimeImmutable($time->endUtc ?? (string) $time->startUtc, new DateTimeZone('UTC'));
        if (null !== $time->endUtc) {
            $instant = $instant->modify('-1 microsecond');
        }

        return CivilDate::fromString($instant->setTimezone($zone)->format('Y-m-d'));
    }

    /** @param array{dateFrom:string,dateUntil:string,startUtc:?string,endUtc:?string} $bounds
     * @return array{dateFrom:string,dateUntil:string,startUtc:?string,endUtc:?string}
     */
    private function extend(array $bounds, OccurrenceTime $time): array
    {
        if ('zoned' === $time->shape) {
            $from = (string) $time->startUtc;
            $until = $time->endUtc ?? (new DateTimeImmutable($from . ' UTC'))
                ->modify('+1 microsecond')->format('Y-m-d H:i:s.u');
            $bounds['startUtc'] = null === $bounds['startUtc'] ? $from : min($bounds['startUtc'], $from);
            $bounds['endUtc'] = null === $bounds['endUtc'] ? $until : max($bounds['endUtc'], $until);
        } else {
            $bounds['dateFrom'] = min($bounds['dateFrom'], (string) $time->startDate);
            $bounds['dateUntil'] = max(
                $bounds['dateUntil'],
                $time->endDate ?? (string) CivilDate::fromString((string) $time->startDate)->plusDays(1),
            );
        }

        return $bounds;
    }

    /** Complete run envelopes include common moved/included times before the anchor; no today cutoff.
     * @param list<array<string,mixed>> $runs
     * @param list<array<string,mixed>> $roots
     *
     * @return array<string,CollectionPeriod|null>
     */
    public function periods(array $runs, array $roots, AccountAuthority $account, PublicationReadScope $scope): array
    {
        return array_map(
            static fn(array $projection): ?CollectionPeriod => $projection[1],
            $this->projections($runs, $roots, $account, $scope),
        );
    }
}
