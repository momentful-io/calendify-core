<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Calendar;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Fixed\FixedCalendarPreparation;
use Calendify\Core\Module\Calendar\Fixed\FixedRuleIterator;
use Calendify\Core\Module\Calendar\Fixed\PreparedFixedScope;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\CalendarPageSelection;
use Calendify\Core\Module\Calendar\Page\FixedOccurrenceSelection;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CalendarReadSource;
use Calendify\Core\Module\Calendar\Source\CalendarDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\RuleOverrides;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\OccurrenceExceptions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Tests\Fixtures\Calendar\ReferenceFixedRuleCatalogue as FixedRuleCatalogue;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Exhaustive fixed-authoritative comparison source; no projection read/write or capacity acceptance.
 * Its explicit domain/DTO/persistence dependencies compose one ordinary consistent read operation.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ReferenceFixedCalendarOccurrences implements CalendarReadSource
{
    public function __construct(
        private Connection $connection,
        private RuleRegistry $providers,
        private int $maxWindowDays = 366,
        private bool $ordered = false,
        private bool $setBased = false,
        private ?ReadPolicy $policies = null,
    ) {}

    /** Query defaults share current admission, independently of this fixture's time-selection algorithm.
     * @return array{OccurrenceQuery,DateTimeImmutable,?CalendarPreparationScope}
     */
    public function prepareQuery(?AuthenticatedAccount $actor, Identity $calendar, OccurrenceQuery $query): array
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('now', new DateTimeZone('UTC'));
            }
        };

        return InjectedServices::make(
            CalendarOccurrences::class,
            [
                $this->connection,
                $clock,
                $this->providers,
                'readLimits' => new ReadLimits($this->maxWindowDays),
                'policies' => $this->policies,
            ],
        )->prepareQuery($actor, $calendar, $query);
    }

    /** @return array{kind:string,type:string,bounds:array{string,string}|null,now:DateTimeImmutable} */
    public function exportScope(
        ?AuthenticatedAccount $actor,
        Identity $calendar,
        string $timezone,
        bool $sourceScope,
        bool $rolling,
        ?Closure $guard = null,
    ): array {
        return InjectedServices::make(
            CalendarOccurrences::class,
            [
                $this->connection,
                new NativeClock(),
                $this->providers,
                'readLimits' => new ReadLimits($this->maxWindowDays),
                'policies' => $this->policies,
            ],
        )->exportScope($actor, $calendar, $timezone, $sourceScope, $rolling, $guard);
    }

    /**
     * @template T
     *
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return T
     */
    public function consume(
        ?AuthenticatedAccount $actor,
        Identity $calendar,
        ReadWindow $window,
        Closure $consume,
        bool $captureContext = true,
        ?CalendarPageRequest $page = null,
        ?CalendarPreparationScope $admission = null,
    ): mixed {
        $page?->requireWindow($window);
        $consumer = $consume;
        $consume = static fn(CalendarReadSnapshot $snapshot) => $consumer(
            new CalendarReadSnapshot(
                $snapshot->occurrences, $snapshot->context,
                $snapshot->connection, $snapshot->selectedPage, $page->now ?? $snapshot->now,
            ),
        );
        if ($this->ordered && null === $page) {
            throw new LogicException('reader.page_selection_required');
        }
        $window = new ReadWindow(
            $window->dateFrom,
            $window->dateUntil,
            $window->utcFrom,
            $window->utcUntil,
            $this->maxWindowDays,
        );
        if (!$this->connection instanceof ReaderConnection) {
            throw new LogicException('sql.reader_connection_required');
        }

        return $this->display($actor, function () use ($actor, $calendar, $window, $consume, $captureContext, $page) {
            $snapshot = $this->snapshot($actor, $calendar, $window, $captureContext, $page);
            $result = $consume($snapshot);

            return $result;
        });
    }

    /** @template T
     * @param Closure():T $read
     *
     * @return T
     */
    public function display(?AuthenticatedAccount $actor, Closure $read): mixed
    {
        return InjectedServices::make(
            CalendarOccurrences::class,
            [
                $this->connection,
                new NativeClock(),
                $this->providers,
                'readLimits' => new ReadLimits($this->maxWindowDays),
                'policies' => $this->policies,
            ],
        )->display($actor, $read);
    }

    private function snapshot(
        ?AuthenticatedAccount $actor,
        Identity $calendar,
        ReadWindow $window,
        bool $captureContext,
        ?CalendarPageRequest $page,
    ): CalendarReadSnapshot {
        $prepared = $this->prepareDirect($actor, $calendar, $captureContext, $page);

        return $prepared ?? $this->generalSnapshot($actor, $calendar, $window, $captureContext, $page);
    }

    private function prepareDirect(
        ?AuthenticatedAccount $actor,
        Identity $calendar,
        bool $captureContext,
        ?CalendarPageRequest $page,
    ): ?CalendarReadSnapshot {
        if (!$this->ordered || !$this->setBased || !$captureContext || null === $page) {
            return null;
        }

        $admission = CalendarPreparationScope::admit(
            connection: $this->connection,
            actor: $actor,
            root: $calendar,
            freshness: (InjectedServices::make(ReadFreshness::class, [$this->connection]))->acquire($this->policies),
            publicationAccess: InjectedServices::service(
                $this->connection,
                PublicationAccess::class,
                'calendify.core.module.publishing.publicationaccess',
            ),
            roleGrants: InjectedServices::service(
                $this->connection,
                RoleGrants::class,
                'calendify.core.module.access.persistence.rolegrants',
            ),
            freshnessQueries: InjectedServices::service(
                $this->connection,
                FreshnessQueries::class,
                'calendify.core.module.calendar.persistence.freshnessqueries',
            ),
            occurrenceMetadataQueries: InjectedServices::service(
                $this->connection,
                OccurrenceMetadataQueries::class,
                'calendify.core.module.calendar.persistence.occurrencemetadataqueries',
            ),
        );

        return InjectedServices::make(FixedCalendarPreparation::class, [$this->connection, $this->providers])->snapshot(
            $admission,
            $page,
        );
    }

    private function generalSnapshot(
        ?AuthenticatedAccount $actor,
        Identity $calendar,
        ReadWindow $window,
        bool $captureContext,
        ?CalendarPageRequest $page,
    ): CalendarReadSnapshot {
        $context = InjectedServices::make(
            CalendarReadContext::class,
            [true, $this->connection, 'policies' => $this->policies],
        );
        $catalogue = new FixedRuleCatalogue($this->connection, $this->providers);
        $seen = [];
        $output = [];
        $selection = $this->ordered && null !== $page ? new CalendarPageSelection($page->size) : null;
        $timeVersion = null;
        foreach (
            (InjectedServices::make(CalendarDiscovery::class, [$this->connection, true]))->batches(
                $actor,
                $calendar,
                $captureContext ? $context : null,
            ) as $reasons
        ) {
            $timeVersion ??= InjectedServices::make(InstallationGuard::class, [$this->connection])->checkTemporal();
            $owners = $this->owners($reasons, $seen);
            foreach ($catalogue->batches(array_values($owners)) as $rules) {
                $this->requireProvider();
                [$batchOutput, $ids] = $this->evaluateBatch(
                    $owners,
                    $rules,
                    $window,
                    $captureContext ? $context : null,
                );
                if (null !== $selection) {
                    $selection->offer(
                        (new FixedOccurrenceSelection(
                            InjectedServices::make(
                                FixedRuleIterator::class,
                                [$this->connection, $this->referenceScope($actor, $ids)],
                            ),
                        ))
                            ->candidates($batchOutput, $page->window, $page->continuation, $page->size),
                    );
                } else {
                    array_push($output, ...$batchOutput);
                }
            }
        }
        $timeVersion ??= InjectedServices::make(InstallationGuard::class, [$this->connection])->checkTemporal();
        $this->recordSource($context, $timeVersion, $captureContext);

        return new CalendarReadSnapshot($output, $context, $this->connection, $selection?->finish());
    }

    /**
     * @param list<array<string, mixed>> $reasons
     * @param array<string, true> $seen
     *
     * @return array<string, array<string, mixed>>
     */
    private function owners(array $reasons, array &$seen): array
    {
        $owners = [];
        foreach ($reasons as $row) {
            $key = 'p' . $row['id'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $owners[$key] = $row;
            }
        }

        return $owners;
    }

    private function requireProvider(): void
    {
        (new FixedRuleCatalogue($this->connection, $this->providers))->requireProvider();
    }

    /**
     * @param array<string, array<string, mixed>> $owners
     * @param list<array<string, mixed>> $rules
     *
     * @return array{list<TemporalOccurrence>, list<string>}
     */
    private function evaluateBatch(
        array $owners,
        array $rules,
        ReadWindow $window,
        ?CalendarReadContext $context,
    ): array {
        $originals = $this->ordered
            ? []
            : (new FixedRuleCatalogue($this->connection, $this->providers))->originals(
                $rules,
                $window,
            );
        $patches = InjectedServices::make(RuleOverrides::class, [$this->connection])->load($rules);
        $normalizer = InjectedServices::make(
            SeriesDefinitions::class,
            [$this->connection, new SeriesEvaluator($this->providers)],
        );
        $policy = new OccurrenceExceptions();
        $ids = [];
        $output = [];
        foreach ($rules as $rule) {
            $id = (string) $rule['id'];
            [$exceptions, $guard] = $normalizer->normalizeExceptions($patches['r' . $id] ?? []);
            if (null !== $context) {
                $context->appendDigest('fixed-rule', (string) $rule['source_guard']);
                $context->appendDigest('fixed-overrides', $guard);
            }
            $slots = $this->slots($originals['r' . $id] ?? null, $exceptions, $window);
            if ($this->ordered && $policy->keepsOriginal('unit', $exceptions)) {
                $ids[] = $id;
            }
            foreach ($slots as $slot) {
                $target = SelectionTarget::occurrence(
                    Identity::fromBytes((string) $owners['p' . $rule['content_id']]['public_uuid']),
                    Identity::fromBytes((string) $rule['public_uuid']),
                    $slot->originalKey,
                );
                $output[] = new TemporalOccurrence($target, $slot->time);
            }
        }

        return [$output, $ids];
    }

    /**
     * @param array<string, mixed>|null $original
     * @param list<OccurrenceException> $exceptions
     *
     * @return array<string, OccurrenceSlot>
     */
    private function slots(?array $original, array $exceptions, ReadWindow $window): array
    {
        $common = new OccurrenceExceptions();
        $slots = [];
        if (null !== $original) {
            $time = OccurrenceTime::fromColumns(
                array_map(static fn(mixed $value): ?string => null === $value ? null : (string) $value, $original),
            );
            $slot = new OccurrenceSlot('unit', $time);
            $slots['unit'] = $slot;
        }

        return $common->apply($exceptions, $slots, $window, static function (string $key): bool {
            return 'unit' === $key;
        });
    }

    /** @param list<string> $rules */
    private function referenceScope(?AuthenticatedAccount $actor, array $rules): PreparedFixedScope
    {
        $account = InjectedServices::make(PublicationAccess::class, [$this->connection])->actor($actor);

        return PreparedFixedScope::forSelection(
            connection: $this->connection,
            wholeContents: [],
            rules: $rules,
            account: $account,
            policy: InjectedServices::make(PublicationReadScope::class, [$this->connection, $account]),
            publicationAccess: InjectedServices::service(
                $this->connection,
                PublicationAccess::class,
                'calendify.core.module.publishing.publicationaccess',
            ),
            fixedReadQueries: InjectedServices::service(
                $this->connection,
                FixedReadQueries::class,
                'calendify.core.module.calendar.persistence.fixed.fixedreadqueries',
            ),
            publicationReadRowsForCompact: InjectedServices::service(
                $this->connection,
                PublicationReadRows::class,
                'calendify.core.module.publishing.persistence.publicationreadrows.compact.true',
            ),
        );
    }

    private function recordSource(CalendarReadContext $context, string $timeVersion, bool $capture): void
    {
        if ($capture) {
            $context->append('time-data', [$timeVersion]);
            $context->append('source', [$this->ordered ? 'fixed-ordered/1' : 'fixed-authoritative/1']);
        }
    }
}
