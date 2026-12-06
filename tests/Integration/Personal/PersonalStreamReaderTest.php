<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Preparation\CandidateRecovery;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Preparation\PreparedPersonalSelection;
use Calendify\Core\Module\Personal\Read\PersonalOccurrences;
use Calendify\Core\Module\Personal\Read\PersonalStreamReader;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Personal\RelativeRunScenario;
use Calendify\Core\Tests\Fixtures\Personal\StreamProfiles;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\PreparedFixedProvider;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/** Personal temporal, page and JSON correctness; HTTP capacity is checked separately. */
final class PersonalStreamReaderTest extends TestCase
{
    private ReadPolicy $readPolicy;
    private RelativeRunScenario $s;
    private PreparedFixedProvider $fixed;
    private int $sequence = 0;

    /** @return iterable<string,array{string,string,int}> */
    public static function relativeWindowPolicies(): iterable
    {
        yield 'controlled live' => ['controlled_writes', 'live_keyset', 0];
        yield 'controlled strict' => ['controlled_writes', 'strict_restart', 1];
        yield 'verified live' => ['verify_on_read', 'live_keyset', 1];
        yield 'verified strict' => ['verify_on_read', 'strict_restart', 1];
    }

    /** @return iterable<string,array{?int,string,int}> */
    public static function relativeWindowDurations(): iterable
    {
        yield 'long overlap' => [300, '2026-03-28', 1];
        yield 'end equals from' => [1, '2026-10-31', 0];
        yield 'start equals until' => [1, '2026-11-08', 0];
        yield 'unknown before window' => [null, '2026-10-31', 0];
        yield 'unknown at from' => [null, '2026-11-01', 1];
    }

    /** @return iterable<string,array{string,string}> */
    public static function relativeWindowFailures(): iterable
    {
        yield 'SQL DATE overflow' => ['overflow', 'time.invalid_date'];
        yield 'DATE seconds' => ['seconds', 'time.date_seconds_unsupported'];
        yield 'padded provider' => ['padded-provider', 'time.provider_unavailable'];
        yield 'zoned gap' => ['gap', 'time.gap'];
        yield 'provider incomplete' => ['incomplete', 'evaluation.incomplete_provider'];
        yield 'unsupported relative variant' => ['unsupported', 'example.unsupported_relative'];
        yield 'padded relative variant' => ['padded', 'example.unsupported_relative'];
        yield 'payload discriminator case' => ['payload-case', 'payload.invalid'];
        yield 'missing exception original' => ['override', 'evaluation.exception_original_missing'];
        yield 'size admission' => ['oversize', 'time.parameters_too_large'];
        yield 'wall end overflow' => ['wall-overflow', 'time.invalid_local'];
        yield 'wall inverted fold interval' => ['wall-inverted-fold', 'time.invalid_bounds'];
        yield 'wall rejecting end fold' => ['wall-rejecting-end', 'time.ambiguous'];
    }

    /** @return iterable<string,array{bool}> */
    public static function sharedNativeScopes(): iterable
    {
        yield 'followed roots' => [false];
        yield 'whole and exact explicit selections' => [true];
    }

    /** @return iterable<string,array{string,string,string,?int,string,string,int}> */
    public static function zonedRelativeWindows(): iterable
    {
        yield 'far before window' => ['2026-03-29', 'Europe/Berlin', '12:00:00', 3600, '2026-11-01', '2026-11-08', 0];
        yield 'spring gap skips' => ['2026-03-29', 'Europe/Berlin', '02:30:00', 3600, '2026-03-29', '2026-03-30', 0];
        yield 'autumn fold' => ['2026-10-25', 'Europe/Berlin', '02:30:00.123456', 3600, '2026-10-25', '2026-10-26', 1];
        yield 'half-hour transition' => [
            '2026-04-05',
            'Australia/Lord_Howe',
            '01:45:00.123456',
            3600,
            '2026-04-05',
            '2026-04-06',
            1,
        ];
        yield 'date-line skip' => ['2011-12-30', 'Pacific/Apia', '12:00:00', 3600, '2011-12-29', '2011-12-31', 0];
        yield 'long overlap' => ['2026-10-30', 'Pacific/Apia', '12:00:00', 604800, '2026-11-01', '2026-11-08', 1];
        yield 'unknown zoned end' => [
            '2026-11-01',
            'Pacific/Apia',
            '00:00:00.000001',
            null,
            '2026-11-01',
            '2026-11-02',
            1,
        ];
        yield 'UTC offset alias' => ['2026-11-01', 'Etc/GMT+12', '00:00:00', 3600, '2026-11-01', '2026-11-02', 1];
    }

    /** @return iterable<string,array{string,string,string,int,string,string,int}> */
    public static function wallRelativeWindows(): iterable
    {
        yield 'far before requested window' => [
            '2026-03-28',
            'Europe/Berlin',
            '12:00:00',
            3600,
            '2026-11-01',
            '2026-11-08',
            0,
        ];
        yield 'end gap skips complete unit' => [
            '2026-03-29',
            'Europe/Berlin',
            '01:30:00',
            3600,
            '2026-03-29',
            '2026-03-30',
            0,
        ];
        yield 'earliest start latest end across fold' => [
            '2026-10-25',
            'Europe/Berlin',
            '01:30:00.123456',
            7200,
            '2026-10-25',
            '2026-10-26',
            1,
        ];
        yield 'historical large offset' => [
            '1800-01-01',
            'Asia/Manila',
            '12:00:00',
            3600,
            '1799-12-31',
            '1800-01-02',
            1,
        ];
        yield 'date line gap' => ['2011-12-30', 'Pacific/Apia', '12:00:00', 3600, '2011-12-29', '2011-12-31', 0];
        yield 'long wall overlap' => ['2026-10-30', 'Pacific/Apia', '12:00:00', 604800, '2026-11-01', '2026-11-08', 1];
    }

    /** @return iterable<string,array{string}> */
    public static function profilePaginationPolicies(): iterable
    {
        yield 'live' => ['live_keyset'];
        yield 'strict' => ['strict_restart'];
    }

    /** @return iterable<string, array{string}> */
    public static function queryChanges(): iterable
    {
        foreach (['owner', 'window', 'zone', 'locale', 'size', 'reasons'] as $change) {
            yield $change => [$change];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function equivalentRuleChanges(): iterable
    {
        foreach (['binary-guard', 'equivalent-payload'] as $change) {
            yield $change => [$change];
        }
    }

    /** @return iterable<string, array{string,string}> */
    public static function providerFailures(): iterable
    {
        yield 'incomplete' => ['incomplete', 'evaluation.incomplete_provider'];
        yield 'duplicate' => ['duplicate', 'evaluation.duplicate_original_key'];
        yield 'partial' => ['throw-after-first', 'invented.partial_failure'];
    }

    /** Full authored payload reads; size/current-guard probes must not satisfy the batching assertion. */
    private static function authoredRuleRead(string $sql): bool
    {
        return str_contains($sql, 'FROM time_rule') && str_contains($sql, 'WHERE id IN')
            && str_contains(
                $sql,
                'parameters',
            )
            && str_contains($sql, 'temporal_digest');
    }

    public function testNativeStatementCancellationRefusesIncompleteStreamAndReleasesTheTransaction(): void
    {
        $gate = new class extends AbstractLogger {
            public ?Connection $connection = null;
            public bool $observed = false;

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (!$this->observed && isset($context['sql'])
                    && str_contains(
                        (string) $context['sql'],
                        'FROM collection_subscription s',
                    )) {
                    $this->observed = true;
                    $this->connection?->fetchOne(
                        "WITH RECURSIVE synthetic_numbers(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM synthetic_numbers WHERE n<1000)
                        SELECT SUM(CRC32(CONCAT(a.n,':',b.n))) FROM synthetic_numbers a CROSS JOIN synthetic_numbers b",
                    );
                }
            }
        };
        $connection = $gate->connection = SyntheticDatabase::connect(
            queryGate: $gate,
            statementTimeoutMilliseconds: 25,
        );
        try {
            try {
                $this->reader(connection: $connection)->read($this->s->source->alice, $this->query());
                self::fail('A cancelled statement cannot produce a successful stream page.');
            } catch (DomainException $failure) {
                self::assertSame('evaluation.incomplete', $failure->getMessage());
                self::assertInstanceOf(DriverException::class, $failure->getPrevious());
                self::assertContains($failure->getPrevious()->getCode(), [1969, 3024]);
            }
            self::assertTrue($gate->observed);
            self::assertFalse($connection->isTransactionActive());
            self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        } finally {
            $connection->close();
        }
    }

    /** @phpstan-impure Current database/source/provider results can change between reads. */
    private function read(?OccurrenceQuery $query = null): PersonalStreamPage
    {
        return $this->reader()->read($this->s->source->alice, $query ?? $this->query());
    }

    private function reader(
        ?Connection $connection = null,
        int $maxDays = 366,
        ?TypeRegistry $types = null,
        ?StreamProfile $profile = null,
        bool $native = false,
    ): PersonalStreamReader {
        $rules = new RuleRegistry([$native ? new FixedRuleProvider() : $this->fixed, $this->s->provider]);
        $evaluation = InjectedServices::make(
            PersonalEvaluation::class,
            [$rules, $types ?? $this->s->types],
            InjectedServices::forConnection($connection ?? $this->s->source->base->connection),
        );
        $prepared = InjectedServices::make(
            PreparedPersonalSelection::class,
            [$rules, $types ?? $this->s->types, $evaluation],
        );
        $temporal = InjectedServices::make(
            PersonalOccurrences::class,
            [
                $connection ?? $this->s->source->base->connection,
                $evaluation,
                $prepared,
                InjectedServices::make(
                    CandidateRecovery::class,
                    [$connection ?? $this->s->source->base->connection, $this->s->source->base->accounts->clock, $rules],
                ),
                'policies' => $this->readPolicy,
                'profile' => $profile,
            ],
        );

        return InjectedServices::personalStream($temporal, $types ?? $this->s->types, $this->cursor(), $maxDays);
    }

    private function cursor(): SignedReadCursor
    {
        return new SignedReadCursor($this->s->source->base->accounts->clock, str_repeat('synthetic-cursor-', 4));
    }

    private function query(int $size = 30, ?string $after = null): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $size, after: $after);
    }

    public function testSelectedRunContextsAreOwnDeduplicatedPagedAndUseEffectiveProgrammeTitles(): void
    {
        $s = $this->s->source;
        $first = $s->run($s->alice, anchor: '2026-11-01');
        $second = $s->run($s->alice, anchor: '2026-11-02', zone: 'America/New_York');
        $outside = $s->run($s->alice, anchor: '2026-02-01');
        $foreign = $s->run($s->base->owner, anchor: '2026-11-01');
        $this->s->place($s->root, $s->event, 0);
        $s->base->connection->insert(
            'publication_text',
            [
                'publication_id' => $s->base->internal($s->root),
                'locale' => 'de',
                'title' => 'Eigenes Programm',
                'body' => 'UNSELECTED_ROOT_BODY',
            ],
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', locale: 'de-AT', pageSize: 1);
        $page = $this->reader()->read($s->alice, $query);
        self::assertSame([(string) $first], array_keys($page->programmeRuns));
        self::assertSame('Eigenes Programm', $page->programmeRuns[(string) $first]->title);
        self::assertSame('de', $page->programmeRuns[(string) $first]->titleLocale);
        self::assertSame('2026-11-01', $page->programmeRuns[(string) $first]->anchorDate);
        self::assertNotNull($page->nextCursor);
        $all = $this->reader()->read($s->alice, new OccurrenceQuery('2026-11-01', '2026-11-08', locale: 'de-AT'));
        self::assertCount(4, $all->items);
        self::assertEqualsCanonicalizing([(string) $first, (string) $second], array_keys($all->programmeRuns));
        self::assertSame('America/New_York', $all->programmeRuns[(string) $second]->timezone);
        self::assertArrayNotHasKey((string) $outside, $all->programmeRuns);
        self::assertArrayNotHasKey((string) $foreign, $all->programmeRuns);
        $wire = (new CalendarPageEncoder())->encode($all);
        self::assertStringNotContainsString('UNSELECTED_ROOT_BODY', $wire);
        self::assertStringNotContainsString((string) $foreign, $wire);
    }

    public function testRunContextRechecksEndedIgnoredAndUnreadableProgrammeSources(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice, anchor: '2026-11-01');
        self::assertArrayHasKey((string) $run, $this->read()->programmeRuns);
        $where = ['run_id' => $s->runKey($run), 'account_id' => $s->base->accounts->internal($s->alice)];
        $s->base->connection->update('collection_subscription', ['state' => 'ended'], $where);
        self::assertSame([], $this->read()->programmeRuns);
        $s->base->connection->update('collection_subscription', ['state' => 'active'], $where);
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->root));
        self::assertSame([], $this->read()->programmeRuns);
        $s->base->connection->delete(
            'personal_selection',
            ['account_id' => $s->base->accounts->internal($s->alice), 'kind' => 'ignore'],
        );
        $s->base->connection->update('publication', ['visibility' => 'private'], ['id' => $s->base->internal($s->root)],
        );
        self::assertSame([], $this->read()->programmeRuns);
        self::assertSame([], $this->read()->items);
    }

    #[DataProvider('relativeWindowPolicies')]
    public function testRelativeWindowPrunesOnlyControlledLiveSourceCapture(
        string $freshness,
        string $pagination,
        int $preparations,
    ): void {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::from($freshness), PaginationPolicy::from($pagination));
        $s->run($s->alice, anchor: '2026-03-28');
        self::assertSame([], $this->reader(native: true)->read($s->alice, $this->query())->items);
        self::assertSame($preparations, $this->s->provider->preparations);
        self::assertSame($preparations, $this->s->provider->evaluations);
    }

    public function testRelativeWindowUnionsEveryStartAndNestedRepeatedPlacementBeforePruning(): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $s->run($s->alice, anchor: '2026-03-28');
        $run = $s->run($s->alice, anchor: '2026-10-30');
        $branch = $s->base->calendar('relative-window-branch')->id;
        $outer = $this->s->place($s->root, $branch, 1);
        $inner = $this->s->place($branch, $s->event, 2);
        $repeat = $this->s->place($s->root, $s->event, 3);
        $page = $this->reader(native: true)->read($s->alice, $this->query());
        self::assertCount(2, $page->items);
        foreach ($page->items as $item) {
            self::assertSame((string) $run, (string) $item->target->run);
            self::assertSame('2026-11-02', $item->time->startDate);
        }
        self::assertEqualsCanonicalizing([(string) $outer . '/' . $inner, (string) $repeat],
            array_map(static fn($item): string => (string) $item->target->path, $page->items));
        self::assertSame(
            1,
            $this->s->provider->preparations,
            'Shared content is captured once, regardless of run/path count.',
        );
    }

    #[DataProvider('relativeWindowDurations')]
    public function testRelativeWindowUsesHalfOpenBoundsAndUnknownDuration(
        ?int $duration,
        string $anchor,
        int $expected,
    ): void {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $this->s->relative($s->event, null === $duration ? 'unknown' : 'date', duration: $duration);
        $s->run($s->alice, anchor: $anchor);
        self::assertCount($expected, $this->reader(native: true)->read($s->alice, $this->query())->items);
        self::assertSame($expected, $this->s->provider->preparations);
    }

    public function testRelativeWindowKeepsMovedAndIncludedExceptionsWhoseBaseIsOutside(): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $s->run($s->alice);
        $this->override($s->event, 'unit', 'move', '2026-11-02');
        $this->override($s->event, 'added', 'include', '2026-11-03');
        $page = $this->reader(native: true)->read($s->alice, $this->query());
        self::assertCount(2, $page->items);
        self::assertSame(['unit', 'added'],
            array_map(static fn($item): string => (string) $item->target->originalKey, $page->items));
        self::assertSame(1, $this->s->provider->preparations);
    }

    private function override(
        Identity $event,
        string $key,
        string $action,
        ?string $date = null,
        string $patch = '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
    ): void {
        $s = $this->s->source->base;
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $s->connection->fetchOne(
                'SELECT id FROM time_rule WHERE content_id=? ORDER BY id LIMIT 1',
                [$s->internal($event)],
            ),
            'original_key' => $key,
            'action' => $action,
            'replacement_shape' => null === $date ? null : 'date',
            'start_date' => $date,
            'end_date' => null === $date
                ? null
                : (new DateTimeImmutable($date))
                    ->modify('+1 day')->format('Y-m-d'),
            'patch' => $patch,
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    #[DataProvider('relativeWindowFailures')]
    public function testRelativeWindowPreservesOffWindowRequiredFailures(string $failure, string $code): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $anchor = match ($failure) {
            'overflow' => '9999-12-31',
            'wall-overflow' => '9999-12-30',
            'wall-inverted-fold', 'wall-rejecting-end' => '2026-10-25',
            default => '2026-03-29',
        };
        $s->run($s->alice, anchor: $anchor);
        match ($failure) {
            'seconds' => $s->base->connection->update(
                'collection_item',
                ['offset_seconds' => 1],
                ['child_id' => $s->base->internal($s->event)],
            ),
            'padded-provider' => $this->s->rule(['provider_key' => 'example.relative ']),
            'gap' => $this->s->relative($s->event, 'zoned', clock: '02:30:00'),
            'wall-overflow' => $this->s->relative(
                $s->event,
                'zoned',
                clock: '12:00:00',
                duration: 172800,
                columns: [
                    'duration_mode' => 'wall',
                    'fold_policy' => 'earlier',
                    'end_fold_policy' => 'later',
                    'gap_policy' => 'skip',
                ],
            ),
            'wall-inverted-fold' => $this->s->relative(
                $s->event,
                'zoned',
                clock: '02:15:00',
                duration: 900,
                columns: [
                    'duration_mode' => 'wall',
                    'fold_policy' => 'later',
                    'end_fold_policy' => 'earlier',
                    'gap_policy' => 'skip',
                ],
            ),
            'wall-rejecting-end' => $this->s->relative(
                $s->event,
                'zoned',
                clock: '01:30:00',
                duration: 3600,
                columns: [
                    'duration_mode' => 'wall',
                    'fold_policy' => 'earlier',
                    'end_fold_policy' => 'reject',
                    'gap_policy' => 'skip',
                ],
            ),
            'incomplete' => $this->s->provider->mode = 'incomplete',
            'unsupported' => $this->s->rule(['variant_key' => 'unsupported']),
            'padded' => $this->s->rule(['variant_key' => 'default ']),
            'payload-case' => $this->s->rule(
                ['parameters' => '{"schema":"urn:example:payload:relative:1","data":{"shape":"DATE","durationDays":1}}'],
            ),
            'override' => $this->override($s->event, 'missing', 'exclude'),
            'oversize' => $this->s->rule(
                [
                    'parameters' => '{"schema":"urn:example:payload:relative:1","data":{"shape":"date","durationDays":1},"padding":"'
                        . str_repeat('x', 66000) . '"}',
                ],
            ),
            default => null,
        };
        $this->refused(fn() => $this->reader(native: true)->read($s->alice, $this->query()), $code);
        if (str_starts_with($failure, 'wall-')) {
            $this->s->provider->nativeReading = false;
            $this->refused(fn() => $this->reader(native: true)->read($s->alice, $this->query()), $code);
        }
    }

    private function refused(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Operation unexpectedly completed.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testDeferredFollowEligibilityCannotReintroduceExcludedOrMovedOriginalsBeforeTruncation(): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $calendar = $s->base->calendar('bounded-follow-eligibility')->id;
        $excluded = $this->event(FixedTimeDefinition::date('2026-11-01'));
        $moved = $this->event(FixedTimeDefinition::date('2026-11-01'));
        $kept = $this->event(FixedTimeDefinition::date('2026-11-02'));
        foreach ([$excluded, $moved, $kept] as $event) {
            $this->s->place($calendar, $event);
        }
        $this->override($excluded, 'unit', 'exclude');
        $this->override($moved, 'unit', 'move', '2026-11-04');
        $s->mark($s->alice, 'follow', SelectionTarget::publication($calendar));
        // A like of the exceptional content must not authorize its excluded native base either.
        $s->mark($s->alice, 'like', SelectionTarget::publication($excluded));
        $reader = $this->reader(native: true);
        $first = $reader->read($s->alice, $this->query(1));
        self::assertSame([(string) $kept], $this->ids($first));
        self::assertNotNull($first->nextCursor);
        $next = $reader->read($s->alice, $this->query(1, $first->nextCursor));
        self::assertSame([(string) $moved], $this->ids($next));
        self::assertSame('2026-11-04', $next->items[0]->time->startDate);
        self::assertNull($next->nextCursor);
    }

    private function event(?FixedTimeDefinition $time = null, string $visibility = 'public'): Identity
    {
        $s = $this->s->source->base;
        $event = $s->event('absolute-' . (++$this->sequence), $visibility)->id;
        if (null !== $time) {
            InjectedServices::make(PublicationEdits::class, [$s->connection, $s->accounts->clock, $s->types])->update(
                $s->owner,
                $event,
                '1',
                EntryPatch::in('en')->withFixedTime($time, series: $this->series($event)),
            );
        }

        return $event;
    }

    private function series(Identity $event): Identity
    {
        $s = $this->s->source->base;

        return Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=? ORDER BY id LIMIT 1',
                [$s->internal($event)],
            ),
        );
    }

    /** @return list<string> */
    private function ids(PersonalStreamPage $page): array
    {
        return array_map(static fn($item): string => (string) $item->target->publication, $page->items);
    }

    #[DataProvider('sharedNativeScopes')]
    public function testSharedFrontiersRetainCanonicalPagingAcrossTiesAndFilteredBatches(bool $explicit): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $roots = [$s->base->calendar('paired-left')->id, $s->base->calendar('paired-right')->id];
        $contents = [];
        foreach (['date', 'zoned'] as $shape) {
            for ($index = 0; $index < 45; ++$index) {
                $event = $this->event(
                    'date' === $shape ? FixedTimeDefinition::date('2026-11-01')
                        : FixedTimeDefinition::zoned('2026-11-01T00:00:00', '2026-11-01T01:00:00', 'UTC'),
                );
                $contents[] = $s->base->internal($event);
                if ($explicit) {
                    $s->mark(
                        $s->alice,
                        0 === $index % 2 ? 'like' : 'agenda',
                        0 === $index % 2
                            ? SelectionTarget::publication($event)
                            : SelectionTarget::occurrence(
                                $event,
                                $this->series($event),
                                'unit',
                            ),
                    );
                }
                foreach ($roots as $root) {
                    $this->s->place($root, $event);
                }
            }
            $ordered = $s->base->connection->fetchFirstColumn(
                'SELECT p.public_uuid FROM time_rule r JOIN publication p ON p.id=r.content_id
                WHERE r.shape=? AND r.content_id IN (?) ORDER BY r.identity_digest,r.id',
                [$shape, $contents],
                [ParameterType::STRING, ArrayParameterType::STRING],
            );
            foreach (\array_slice($ordered, 0, 35) as $uuid) {
                $s->mark($s->alice, 'ignore', SelectionTarget::publication(Identity::fromBytes((string) $uuid)));
            }
            foreach (\array_slice($ordered, 35, 2) as $uuid) {
                $event = Identity::fromBytes((string) $uuid);
                $s->base->connection->update(
                    'publication',
                    ['visibility' => 'private'],
                    ['id' => $s->base->internal($event)],
                );
            }
        }
        if (!$explicit) {
            foreach ($roots as $root) {
                $s->mark($s->alice, 'follow', SelectionTarget::publication($root));
            }
        }
        $canonical = $this->reader()->read($s->alice, $this->query(100));
        $expected = json_decode(
            (new CalendarPageEncoder())->encode($canonical),
            true,
            flags: \JSON_THROW_ON_ERROR,
        )['items'];
        self::assertCount(16, $expected);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $actual = [];
            $after = null;
            do {
                $page = $this->reader($connection, native: true)->read($s->alice, $this->query(7, $after));
                $wire = json_decode((new CalendarPageEncoder())->encode($page), true, flags: \JSON_THROW_ON_ERROR);
                array_push($actual, ...$wire['items']);
                $after = $page->nextCursor;
                self::assertLessThanOrEqual(
                    16,
                    \count($actual),
                    'Actual cursors must advance through rejected batches and duplicate follow reasons.',
                );
            } while (null !== $after);
            self::assertSame($expected, $actual);
            self::assertNotEmpty(
                array_filter($log->statements, static fn(string $sql): bool => str_contains($sql, 'ROW_NUMBER() OVER')),
            );
        } finally {
            $connection->close();
        }
    }

    public function testRelativeUnitReuseSharesEquivalentDefinitionsWithoutMergingTargetsOrExceptions(): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $events = [$s->event];
        $roots = [$s->root];
        for ($index = 1; $index < 3; ++$index) {
            $root = $s->base->calendar('equivalent-programme-' . $index)->id;
            $s->base->connection->update(
                'publication',
                ['type_key' => 'example.programme'],
                ['id' => $s->base->internal($root)],
            );
            $s->base->connection->update(
                'collection',
                ['settings' => '{"schema":"urn:example:payload:programme:1","data":{}}'],
                ['id' => $s->base->internal($root)],
            );
            $event = $this->event();
            $this->s->relative($event);
            $this->s->place($root, $event);
            $roots[] = $root;
            $events[] = $event;
        }
        foreach ($roots as $root) {
            $run = $s->run($s->alice, anchor: '2026-11-01');
            $s->base->connection->update(
                'collection_run',
                ['collection_id' => $s->base->internal($root)],
                ['id' => $s->runKey($run)],
            );
        }
        $page = $this->reader(native: true)->read($s->alice, $this->query());
        self::assertCount(3, $page->items);
        self::assertEqualsCanonicalizing(array_map(strval(...), $events), $this->ids($page));
        self::assertCount(
            3,
            array_unique(array_map(static fn($item): string => bin2hex($item->target->digest()), $page->items)),
        );
        self::assertSame(
            3,
            $this->s->provider->preparations,
            'Each authored definition still receives current source/schema/provider validation.',
        );
        self::assertSame(
            1,
            $this->s->provider->evaluations,
            'Only pure time work is shared across equivalent source definitions.',
        );

        $this->override($events[1], 'unit', 'move', '2026-11-02');
        $this->s->provider->evaluations = 0;
        $changed = $this->reader(native: true)->read($s->alice, $this->query());
        self::assertCount(3, $changed->items);
        self::assertSame(
            2,
            $this->s->provider->evaluations,
            'Different exception semantics require separate time work.',
        );
        self::assertSame(['2026-11-01', '2026-11-01', '2026-11-02'],
            array_map(static fn($item): ?string => $item->time->startDate, $changed->items));
        $this->s->provider->nativeReading = false;
        $this->s->provider->evaluations = 0;
        $canonical = $this->reader(native: true)->read($s->alice, $this->query());
        self::assertSame(
            3,
            $this->s->provider->evaluations,
            'Providers without the exact purity capability keep every evaluation callback.',
        );
        self::assertEquals($canonical->items, $changed->items);
    }

    #[DataProvider('zonedRelativeWindows')]
    public function testRelativeWindowElapsedZonedEnvelopeMatchesCanonicalTransitions(
        string $anchor,
        string $zone,
        string $clock,
        ?int $duration,
        string $from,
        string $until,
        int $expected,
    ): void {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $this->s->relative(
            $s->event,
            'zoned',
            duration: $duration,
            clock: $clock,
            columns: ['duration_mode' => 'elapsed', 'fold_policy' => 'later', 'gap_policy' => 'skip'],
        );
        $s->run($s->alice, anchor: $anchor, zone: $zone);
        $query = new OccurrenceQuery($from, $until, $zone);
        $native = $this->reader(native: true)->read($s->alice, $query);
        self::assertCount($expected, $native->items);
        $this->s->provider->nativeReading = false;
        $canonical = $this->reader(native: true)->read($s->alice, $query);
        self::assertSame($this->digests($canonical), $this->digests($native));
        self::assertSame(array_map(static fn($item): array => $item->time->columns(), $canonical->items),
            array_map(static fn($item): array => $item->time->columns(), $native->items));
    }

    /** @return list<string> */
    private function digests(PersonalStreamPage $page): array
    {
        return array_map(static fn($item): string => bin2hex($item->target->digest()), $page->items);
    }

    #[DataProvider('wallRelativeWindows')]
    public function testRelativeWindowSafeWallEnvelopePreservesExactCanonicalTimes(
        string $anchor,
        string $zone,
        string $clock,
        int $duration,
        string $from,
        string $until,
        int $expected,
    ): void {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $this->s->relative(
            $s->event,
            'zoned',
            duration: $duration,
            clock: $clock,
            columns: [
                'duration_mode' => 'wall',
                'fold_policy' => 'earlier',
                'end_fold_policy' => 'later',
                'gap_policy' => 'skip',
            ],
        );
        $s->run($s->alice, anchor: $anchor, zone: $zone);
        $query = new OccurrenceQuery($from, $until, $zone);
        $native = $this->reader(native: true)->read($s->alice, $query);
        self::assertCount($expected, $native->items);
        $this->s->provider->nativeReading = false;
        $canonical = $this->reader(native: true)->read($s->alice, $query);
        self::assertSame($this->digests($canonical), $this->digests($native));
        self::assertSame(array_map(static fn($item): array => $item->time->columns(), $canonical->items),
            array_map(static fn($item): array => $item->time->columns(), $native->items));
    }

    public function testCalComProfileIncludesNativeFixedEventsLikedSessionsAndEachRelativePersonalStart(): void
    {
        $s = $this->s->source;
        $fixed = $this->event();
        $session = $this->event();
        $schedule = $s->base->calendar('session-schedule')->id;
        // Approved synthetic authored relationship; no session-authoring workflow claim.
        $s->base->connection->update(
            'publication',
            ['type_key' => 'calendify.session'],
            ['id' => $s->base->internal($session)],
        );
        $s->base->connection->update(
            'content',
            ['canonical_schedule_id' => $s->base->internal($schedule)],
            ['id' => $s->base->internal($session)],
        );
        $marks = (new CoreServices($s->base->connection, $s->base->accounts->clock))->personalMarks();
        $marks->set($s->alice, $fixed, 'like', true);
        $marks->set($s->alice, $session, 'like', true);
        self::assertTrue($marks->has($s->alice, $session, 'like'));
        $firstRun = $s->run($s->alice, anchor: '2026-11-01');
        $secondRun = $s->run($s->alice, anchor: '2026-11-02');
        $profile = StreamProfiles::fixedAndRelative(collectionTypes: ['example.programme'],
            relativeProviders: ['example.relative']);
        $reader = $this->reader(profile: $profile, native: true);
        $items = [];
        $after = null;
        do {
            $page = $reader->read($s->alice, $this->query(1, $after));
            self::assertSame($profile->describe(), $page->profile?->describe());
            array_push($items, ...$page->items);
            $after = $page->nextCursor;
        } while (null !== $after);
        self::assertCount(4, $items);
        self::assertCount(
            1,
            array_filter($items, static fn($item): bool => 'calendify.session' === $item->publication->type),
        );
        $runs = array_values(
            array_map(static fn($item): string => (string) $item->target->run,
                array_filter($items, static fn($item): bool => null !== $item->target->run)),
        );
        self::assertEqualsCanonicalizing([(string) $firstRun, (string) $secondRun], $runs);
        InjectedServices::make(
            PublicationEdits::class,
            [$s->base->connection, $s->base->accounts->clock, $s->base->types],
        )->update(
            $s->base->owner,
            $schedule,
            $s->base->version($schedule),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertCount(
            4,
            $reader->read($s->alice, $this->query())->items,
            'An independently public session remains readable under a private schedule.',
        );
        self::assertNull($s->base->publications->get($s->alice, $schedule));
        $s->base->connection->update('publication', ['visibility' => 'private'], ['id' => $s->base->internal($session)],
        );
        self::assertCount(
            3,
            $reader->read($s->alice, $this->query())->items,
            'The session still requires its own current access.',
        );
    }

    public function testTypeRestrictionAlsoFiltersDeferredNativeFollowCandidatesBeforePageTruncation(): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('live_keyset'));
        $calendar = $s->base->calendar('profile-follow')->id;
        $this->s->place($calendar, $this->event());
        $session = $this->event();
        $s->base->connection->update(
            'publication',
            ['type_key' => 'calendify.session'],
            ['id' => $s->base->internal($session)],
        );
        $this->s->place($calendar, $session);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($calendar));
        $profile = new StreamProfile(
            'sessions-only',
            ['calendify.session'],
            ['calendify.calendar'],
            ['calendify.fixed' => 'fixed'],
            ['fixed'],
        );
        $page = $this->reader(profile: $profile, native: true)->read($s->alice, $this->query(1));
        self::assertSame([(string) $session], $this->ids($page));
        self::assertNull($page->nextCursor);
    }

    public function testExplicitRecurrenceExclusionDoesNotHideAnUnclassifiedProvider(): void
    {
        $s = $this->s->source;
        $fixed = $this->event();
        $excluded = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($fixed));
        $s->mark($s->alice, 'like', SelectionTarget::publication($excluded));
        $s->base->connection->update(
            'time_rule',
            ['provider_key' => 'example.recurring', 'rrule' => 'FREQ=DAILY'],
            ['content_id' => $s->base->internal($excluded)],
        );
        $profile = StreamProfiles::fixedAndRelative(relativeProviders: ['example.relative'],
            recurrenceProviders: ['example.recurring']);
        $reader = $this->reader(profile: $profile, native: true);
        self::assertSame([(string) $fixed], $this->ids($reader->read($s->alice, $this->query())));
        $s->base->connection->update(
            'time_rule',
            ['provider_key' => 'example.unclassified'],
            ['content_id' => $s->base->internal($excluded)],
        );
        $this->expectExceptionMessage('stream.unclassified_provider');
        $reader->read($s->alice, $this->query());
    }

    #[DataProvider('profilePaginationPolicies')]
    public function testProfileConfigurationChangeRequiresRestartForBothPaginationPolicies(string $pagination): void
    {
        $s = $this->s->source;
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from($pagination));
        foreach (range(1, 2) as $unused) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        }
        $profile = StreamProfiles::fixedAndRelative();
        $first = $this->reader(profile: $profile, native: true)->read($s->alice, $this->query(1));
        self::assertNotNull($first->nextCursor);
        $other = new StreamProfile(
            'other-view',
            $profile->contentTypes,
            $profile->collectionTypes,
            $profile->providers,
            $profile->capabilities,
        );
        $this->expectExceptionMessage('cursor.restart_required');
        $this->reader(profile: $other, native: true)->read($s->alice, $this->query(1, $first->nextCursor));
    }

    public function testOverlappingPublicReasonsAndRepeatedRunsPrepareOnceAndKeepDistinctPerformances(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $calendar = $s->base->calendar('public-calendar')->id;
        $this->s->place($s->root, $event);
        $this->s->place($calendar, $event);
        $this->s->place($s->root, $s->event, 1);
        foreach ([$s->root, $calendar] as $root) {
            $s->mark($s->alice, 'follow', SelectionTarget::publication($root));
        }
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $s->mark($s->alice, 'agenda', SelectionTarget::occurrence($event, $this->series($event), 'unit'));
        $s->run($s->alice, anchor: '2026-11-01');
        $s->run($s->alice, anchor: '2026-11-01', zone: 'Europe/Berlin');
        $page = $this->read();
        self::assertCount(7, $page->items);
        self::assertCount(7, array_unique($this->digests($page)));
        self::assertCount(1, array_filter($page->items, static fn($item): bool => null === $item->target->run));
        self::assertSame(1, $this->fixed->preparations);
        self::assertSame(3, $this->fixed->evaluations);
        self::assertSame(1, $this->s->provider->preparations);
        self::assertSame(
            2,
            $this->s->provider->evaluations,
            'Identical temporal anchors reuse times, never personal identities.',
        );
        self::assertNull($page->nextCursor);
    }

    public function testPublicExactMarkDoesNotRequireUnselectedRulesOrRelativePayloads(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $series = $this->series($event);
        $row = $this->ruleRow($event);
        $s->base->connection->insert('time_rule', array_replace($row, [
            'public_uuid' => Identity::create()->bytes(),
            'provider_key' => 'example.absent',
            'parameters' => json_encode(
                ['schema' => 'urn:example:absent:1', 'data' => ['large' => str_repeat('x', 66000)]],
                \JSON_THROW_ON_ERROR,
            ),
        ]), ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY]);
        $s->mark($s->alice, 'agenda', SelectionTarget::occurrence($event, $series, 'unit'));
        self::assertSame([(string) $event], $this->ids($this->read()));
        self::assertSame(1, $this->fixed->preparations);
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $this->refused(fn() => $this->read(), 'time.parameters_too_large');
    }

    /** @return array<string, mixed> */
    private function ruleRow(Identity $event): array
    {
        $s = $this->s->source->base;
        $row = $s->connection->fetchAssociative(
            'SELECT * FROM time_rule WHERE content_id=? ORDER BY id LIMIT 1',
            [$s->internal($event)],
        );
        self::assertIsArray($row);
        unset($row['id'], $row['read_guard'], $row['read_supported'], $row['read_bytes'], $row['identity_digest'], $row['relative_result_shape'], $row['relative_start_time'], $row['relative_duration_days'], $row['parameter_bytes'], $row['relative_context_free']);

        return $row;
    }

    public function testFiveHundredUnrequiredRelativeRulesCannotHideALaterRequiredPublicRule(): void
    {
        $s = $this->s->source;
        $this->s->rule(
            ['provider_key' => 'example.absent', 'parameters' => '{"schema":"urn:example:uninstalled:1","data":{}}'],
        );
        $relative = $this->ruleRow($s->event);
        foreach (range(1, 500) as $index) {
            $s->base->connection->insert(
                'time_rule',
                array_replace($relative, ['public_uuid' => Identity::create()->bytes()]),
                ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
            );
        }
        $fixed = $this->event();
        $row = $this->ruleRow($fixed);
        $last = Identity::create();
        $s->base->connection->insert(
            'time_rule',
            array_replace($row, ['public_uuid' => $last->bytes(), 'content_id' => $s->base->internal($s->event)]),
            ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
        );
        $s->mark($s->alice, 'like', SelectionTarget::publication($s->event));
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $page = $this->reader($connection)->read($s->alice, $this->query());
            self::assertCount(1, $page->items);
            self::assertSame((string) $last, (string) $page->items[0]->target->series);
            self::assertSame(0, $this->s->provider->preparations);
            self::assertCount(
                2,
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'parameter_bytes')
                        && str_contains(
                            $sql,
                            'FROM time_rule',
                        )
                        && str_contains($sql, 'WHERE content_id IN'),
                ),
            );
            self::assertCount(1, array_filter($log->statements, self::authoredRuleRead(...)));
        } finally {
            $connection->close();
        }
    }

    public function testPublicFollowsAndRelativeExactMarksNeverInventAnAnchor(): void
    {
        $s = $this->s->source;
        $this->s->rule(['provider_key' => 'example.absent']);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'agenda', SelectionTarget::occurrence($s->event, $s->series, 'unit'));
        self::assertSame([], $this->read()->items);
        self::assertSame(0, $this->s->provider->preparations);
        $s->run($s->alice, anchor: '2026-11-01');
        $this->refused(fn() => $this->read(), 'time.provider_unavailable');
    }

    public function testExactOriginalsIgnoreAndMoveInUseCompleteRulesBeforePaging(): void
    {
        $s = $this->s->source;
        $event = $this->event(FixedTimeDefinition::date('2026-10-01'));
        $series = $this->series($event);
        $this->override($event, 'unit', 'move', '2026-11-03');
        $this->override($event, 'extra', 'include', '2026-11-02');
        $s->mark($s->alice, 'agenda', SelectionTarget::occurrence($event, $series, 'extra'));
        $s->mark($s->alice, 'like', SelectionTarget::occurrence($event, $series, 'missing-original'));
        self::assertSame('extra', $this->read()->items[0]->target->originalKey);
        self::assertCount(1, $this->read()->items);
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        self::assertSame(['extra', 'unit'],
            array_map(static fn($item): ?string => $item->target->originalKey, $this->read()->items));
        $s->mark($s->alice, 'ignore', SelectionTarget::occurrence($event, $series, 'extra'));
        self::assertSame('unit', $this->read()->items[0]->target->originalKey);
    }

    public function testWholeAndExactIgnoresPreserveIndependentReasonsAndOtherRunPaths(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $path = $this->s->place($s->root, $event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $run = $s->run($s->alice, anchor: '2026-11-01');
        $s->mark($s->alice, 'ignore', SelectionTarget::occurrence($event, $this->series($event), 'unit'));
        self::assertCount(2, $this->read()->items);
        $personal = SelectionTarget::personal(
            $event,
            $this->series($event),
            'unit',
            $run,
            PlacementPath::fromString((string) $path),
        );
        $s->mark($s->alice, 'ignore', $personal);
        self::assertSame([(string) $s->event], $this->ids($this->read()));
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($s->root));
        self::assertSame([], $this->read()->items);
    }

    public function testStableTieContinuationTraversesCompleteMixedIdentitySetOnce(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $this->s->place($s->root, $event);
        $this->s->place($s->root, $s->event);
        $s->mark($s->alice, 'follow', SelectionTarget::publication($s->root));
        $s->run($s->alice, anchor: '2026-11-01');
        $s->run($s->alice, anchor: '2026-11-01');
        $expected = $this->digests($this->read());
        $sorted = $expected;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $expected);
        $seen = [];
        $cursor = null;
        do {
            $page = $this->read($this->query(1, $cursor));
            array_push($seen, ...$this->digests($page));
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame($expected, $seen);
        self::assertCount(7, array_unique($seen));
    }

    public function testLongOverlapUnknownAndMicrosecondsShareOrdinaryCalendarOrdering(): void
    {
        $s = $this->s->source;
        $expected = [];
        foreach (
            [
                FixedTimeDefinition::date('2026-10-01', '2026-11-03'),
                FixedTimeDefinition::date('2026-11-01'),
                FixedTimeDefinition::zoned('2026-11-01T12:00:00.000001', null, 'UTC'),
                FixedTimeDefinition::zoned('2026-11-01T12:00:00.000002', null, 'UTC'),
                FixedTimeDefinition::date('2026-11-02', null, true),
            ] as $time
        ) {
            $event = $this->event($time);
            $expected[] = (string) $event;
            $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        }
        $page = $this->read();
        self::assertSame($expected, $this->ids($page));
        self::assertSame('unknown', $page->items[4]->time->shape);
        self::assertNull($page->items[4]->time->endDate);
        self::assertSame('2026-11-01 12:00:00.000001', $page->items[2]->time->startUtc);
    }

    public function testSkippedCivilDateUsesTheSameStableTieAsGeneralCalendar(): void
    {
        $s = $this->s->source;
        $one = $this->event(FixedTimeDefinition::date('2011-12-30'));
        $two = $this->event(FixedTimeDefinition::date('2011-12-31'));
        foreach ([$one, $two] as $event) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        }
        $first = $this->read(new OccurrenceQuery('2011-12-30', '2012-01-01', 'Pacific/Apia', pageSize: 1));
        self::assertSame([(string) $one], $this->ids($first));
        self::assertSame([(string) $two],
            $this->ids(
                $this->read(
                    new OccurrenceQuery(
                        '2011-12-30',
                        '2012-01-01',
                        'Pacific/Apia',
                        pageSize: 1,
                        after: $first->nextCursor,
                    ),
                ),
            ));
    }

    public function testFullPersonalJsonUsesCurrentFieldFallbackOverridesAndExplicitCapabilityAbsence(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $series = $this->series($event);
        $id = $s->base->internal($event);
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $s->base->connection->update('publication', ['version' => '7'], ['id' => $id]);
        $s->base->connection->update(
            'content',
            ['event_status' => 'rescheduled', 'spoken_locale' => 'de'],
            ['id' => $id],
        );
        $s->base->connection->update(
            'publication_text',
            ['summary' => 'English summary', 'body' => 'English body'],
            ['publication_id' => $id],
        );
        $s->base->connection->insert(
            'publication_text',
            [
                'publication_id' => $id,
                'locale' => 'de',
                'title' => 'Deutscher Titel',
                'summary' => 'Deutsche Zusammenfassung',
            ],
        );
        $s->base->connection->insert('publication_text', ['publication_id' => $id, 'locale' => 'de-CH', 'title' => '']);
        $this->override(
            $event,
            'unit',
            'replace',
            patch: '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{"texts":{"de-CH":{"title":null,"body":""}}}}',
        );
        $page = $this->reader()->read($s->alice, new OccurrenceQuery('2026-11-01', '2026-11-08', locale: 'de-CH'));
        $wire = (new CalendarPageEncoder())->encode($page);
        self::assertSame([
            'window' => [
                'dateFrom' => '2026-11-01',
                'dateUntil' => '2026-11-08',
                'timezone' => 'UTC',
                'locale' => 'de-ch',
            ],
            'items' => [
                [
                    'target' => [
                        'publicationId' => (string) $event,
                        'seriesId' => (string) $series,
                        'originalKey' => 'unit',
                        'runId' => null,
                        'placementPath' => null,
                    ],
                    'time' => [
                        'shape' => 'date',
                        'start_date' => '2026-11-01',
                        'end_date' => '2026-11-02',
                        'start_utc' => null,
                        'end_utc' => null,
                    ],
                    'publication' => [
                        'id' => (string) $event,
                        'type' => 'calendify.event',
                        'version' => '7',
                        'typeAvailable' => true,
                        'title' => 'Deutscher Titel',
                        'summary' => 'Deutsche Zusammenfassung',
                        'body' => '',
                        'textLocales' => ['title' => 'de', 'summary' => 'de', 'body' => 'de-ch'],
                        'eventStatus' => 'rescheduled',
                        'spokenLocale' => 'de',
                        'publisher' => null,
                        'capabilities' => ['media' => true, 'facets' => true],
                        'cover' => null,
                        'categories' => [],
                        'visibility' => 'public',
                        'subscriberCount' => null,
                        'locationType' => 'physical',
                        'virtualLocationName' => null,
                        'virtualLocationUrl' => null,
                    ],
                ],
            ],
            'nextCursor' => null,
        ],
            json_decode($wire, true, 16, \JSON_THROW_ON_ERROR));
    }

    public function testEmptyOwnerPageReadsNoTextAndDoesNotCreateASyntheticCalendar(): void
    {
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $page = $this->reader($connection)->read($this->s->source->alice, $this->query());
            self::assertSame([], $page->items);
            self::assertNull($page->nextCursor);
            self::assertSame([],
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
                ));
            self::assertSame(['window', 'items', 'nextCursor'],
                array_keys(json_decode((new CalendarPageEncoder())->encode($page), true, flags: \JSON_THROW_ON_ERROR)));
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('queryChanges')]
    public function testCursorBindsOwnerWindowZoneLocalePageSizeAndOwnedReasons(string $change): void
    {
        $s = $this->s->source;
        foreach ([null, FixedTimeDefinition::date('2026-11-02')] as $time) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($this->event($time)));
        }
        $first = $this->read($this->query(1));
        $query = new OccurrenceQuery(
            '2026-11-01',
            'window' === $change ? '2026-11-07' : '2026-11-08',
            'zone' === $change ? 'Europe/Berlin' : 'UTC',
            'locale' === $change ? 'de' : 'en',
            'size' === $change ? 2 : 1,
            $first->nextCursor,
        );
        if ('reasons' === $change) {
            $s->mark(
                $s->alice,
                'like',
                SelectionTarget::publication($this->event(FixedTimeDefinition::date('2026-11-04'))),
            );
        }
        $this->refused(fn() => $this
            ->reader()->read('owner' === $change ? $s->base->owner : $s->alice, $query), 'cursor.restart_required');
    }

    public function testCalendarAndPersonalCursorsHaveDistinctRecomputedContexts(): void
    {
        $s = $this->s->source;
        $calendar = $s->base->calendar('ordinary-calendar')->id;
        foreach ([null, FixedTimeDefinition::date('2026-11-02')] as $time) {
            $event = $this->event($time);
            $this->s->place($calendar, $event);
            $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        }
        $calendarReader = InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $s->base->connection,
                        $s->base->accounts->clock,
                        new RuleRegistry([new FixedRuleProvider()]),
                        'prepareFixed' => false,
                        'policies' => $this->readPolicy,
                    ],
                ),
                $this->s->types,
                $this->cursor(),
            ],
        );
        $first = $calendarReader->read($s->alice, $calendar, $this->query(1));
        $this->refused(fn() => $this->read($this->query(1, $first->nextCursor)), 'cursor.restart_required');
        $personal = $this->read($this->query(1));
        $this->refused(fn() => $calendarReader->read($s->alice, $calendar, $this->query(1, $personal->nextCursor)),
            'cursor.restart_required');
    }

    public function testDisplayAndTemporalChangesRestartBeforeAnyTextHydration(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $s->run($s->alice, anchor: '2026-11-02');
        $first = $this->read($this->query(1));
        InjectedServices::make(
            PublicationEdits::class,
            [$s->base->connection, $s->base->accounts->clock, $s->base->types],
        )->update($s->base->owner, $event, '1', EntryPatch::in('en')->withTitle('Current corrected title'));
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $this->refused(fn() => $this
                ->reader($connection)->read($s->alice, $this->query(1, $first->nextCursor)), 'cursor.restart_required');
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
                    ),
                ));
        } finally {
            $connection->close();
        }
        $next = $this->read($this->query(1));
        $this->s->rule(['offset_days' => 2]);
        $this->refused(fn() => $this->read($this->query(1, $next->nextCursor)), 'cursor.restart_required');
    }

    #[DataProvider('equivalentRuleChanges')]
    public function testRawRuleChangesRetainItemsButRestartBeforeHydration(string $change): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $this->s->place($s->root, $event);
        $s->run($s->alice, anchor: '2026-11-02');
        $before = (new CalendarPageEncoder())->encode($this->read());
        $first = $this->read($this->query(1));
        self::assertNotNull($first->nextCursor);
        $original = $this->ruleRow($event);
        $values = 'binary-guard' === $change
            ? ['temporal_digest' => str_repeat("\x00\xff", 16)]
            : [
                'parameters' => json_encode(
                    json_decode((string) $original['parameters'], flags: \JSON_THROW_ON_ERROR),
                    \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT,
                ),
            ];
        $s->base->connection->update(
            'time_rule',
            $values,
            ['content_id' => $s->base->internal($event)],
            'binary-guard' === $change ? ['temporal_digest' => ParameterType::BINARY] : [],
        );
        if ('equivalent-payload' === $change && $original['parameters'] === $this->ruleRow($event)['parameters']) {
            // Native JSON normalization can leave every current stored byte unchanged.
            self::assertCount(1, $this->read($this->query(1, $first->nextCursor))->items);
        } else {
            $log = new QueryRecording();
            $connection = SyntheticDatabase::connect(queryGate: $log);
            try {
                $this->refused(fn() => $this
                    ->reader($connection)->read($s->alice, $this->query(1, $first->nextCursor)),
                    'cursor.restart_required');
                self::assertSame([],
                    array_values(
                        array_filter(
                            $log->statements,
                            static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
                        ),
                    ));
                self::assertFalse($connection->isTransactionActive());
            } finally {
                $connection->close();
            }
        }
        self::assertSame($before, (new CalendarPageEncoder())->encode($this->read()));
    }

    public function testHiddenPrivateTargetAndPublisherEditsDoNotRestartAuthorizedContinuation(): void
    {
        $s = $this->s->source;
        $one = $this->event();
        $two = $this->event(FixedTimeDefinition::date('2026-11-02'));
        $hidden = $this->event(visibility: 'private');
        foreach ([$one, $two, $hidden] as $event) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        }
        $first = $this->read($this->query(1));
        $s->base->connection->executeStatement(
            'UPDATE publication SET version=version+1 WHERE id=?',
            [$s->base->internal($hidden)],
        );
        $s->base->connection->executeStatement(
            "UPDATE account SET version=version+1,display_name=? WHERE kind='managed'",
            ['Current private publisher title'],
        );
        self::assertSame([(string) $two], $this->ids($this->read($this->query(1, $first->nextCursor))));
        $s->base->connection->executeStatement(
            "UPDATE account SET profile_visibility='public',version=version+1 WHERE kind='managed'",
        );
        $this->refused(fn() => $this->read($this->query(1, $first->nextCursor)), 'cursor.restart_required');
        self::assertSame('Current private publisher title', $this->read()->items[0]->publication->publisher?->name);
    }

    public function testItemLocalMarksDoNotBypassPrivateIntermediateSourceAccess(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $canonical = $s->base->calendar('private-canonical', 'private')->id;
        $s->base->connection->update(
            'content',
            ['canonical_schedule_id' => $s->base->internal($canonical)],
            ['id' => $s->base->internal($event)],
        );
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $s->base->connection->delete(
            'collection_item',
            ['public_uuid' => $this->s->path->bytes()],
            ['public_uuid' => ParameterType::BINARY],
        );
        $this->s->place($s->root, $canonical);
        $this->s->place($canonical, $s->event);
        $s->run($s->alice, anchor: '2026-11-01');
        self::assertSame([(string) $event], $this->ids($this->read()));
        self::assertSame(1, $this->fixed->preparations);
        self::assertSame(0, $this->s->provider->preparations);
        $s->base->connection->update('publication', ['visibility' => 'public'], ['id' => $s->base->internal($canonical)],
        );
        self::assertCount(2, $this->read()->items);
        $s->base->connection->update(
            'publication',
            ['moderation_state' => 'held'],
            ['id' => $s->base->internal($canonical)],
        );
        self::assertSame([(string) $event], $this->ids($this->read()));
    }

    public function testCommittedParticipationRevocationAtReadBoundaryRestartsWithoutPrivateText(): void
    {
        $s = $this->s->source;
        $run = $s->run($s->alice, anchor: '2026-11-01');
        $this->s->place($s->root, $s->event, 1);
        $first = $this->read($this->query(1));
        $gate = new InstallationQueryGate(function () use ($s, $run): void {
            $s->base->connection->update('collection_subscription', ['state' => 'ended'], ['run_id' => $s->runKey($run)],
            );
        });
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $this->refused(fn() => $this
                ->reader($connection)->read($s->alice, $this->query(1, $first->nextCursor)), 'cursor.restart_required');
            self::assertSame([], $this->read()->items);
        } finally {
            $connection->close();
        }
    }

    public function testOnlyAcceptedPageTextsAreReadAfterPrivateAndIgnoredCandidates(): void
    {
        $s = $this->s->source;
        foreach (range(1, 12) as $index) {
            $s->mark($s->alice, 'like', SelectionTarget::publication($this->event(visibility: 'private')));
        }
        $ignored = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($ignored));
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($ignored));
        $visible = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($visible));
        $s->mark(
            $s->alice,
            'like',
            SelectionTarget::publication($this->event(FixedTimeDefinition::date('2026-11-02'))),
        );
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $page = $this->reader($connection)->read($s->alice, $this->query(1));
            self::assertSame([(string) $visible], $this->ids($page));
            $reads = array_values(
                array_filter(
                    $log->statements,
                    static fn(string $sql): bool => str_starts_with(
                        $sql,
                        'SELECT publication_id,locale,title,summary,body',
                    ),
                ),
            );
            self::assertCount(1, $reads);
            self::assertStringContainsString('publication_id IN (?)', $reads[0]);
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => 1 === preg_match(
                            '/\ASELECT[^;]*\bdisplay_name\b[^;]*\bFROM account\b/i',
                            $sql,
                        ),
                    ),
                ));
            self::assertFalse(str_contains(implode("\n", $log->statements), ' OFFSET '));
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('providerFailures')]
    public function testRequiredPublicProviderFailuresNeverHydrateOrReturnAPartialPage(string $mode, string $code): void
    {
        $s = $this->s->source;
        $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        $s->run($s->alice, anchor: '2026-11-01');
        $this->fixed->mode = $mode;
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $this->refused(fn() => $this->reader($connection)->read($s->alice, $this->query()), $code);
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
                    ),
                ));
            self::assertFalse($connection->isTransactionActive());
            self::assertSame(0, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'));
        } finally {
            $connection->close();
        }
    }

    public function testLaterRunFailureSuppressesEarlierValidPublicPageAndCursor(): void
    {
        $s = $this->s->source;
        $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        $s->run($s->alice, anchor: '2026-11-01');
        $this->s->provider->mode = 'throw-after-first';
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $this->refused(fn() => $this
                ->reader($connection)->read($s->alice, $this->query(1)), 'invented.partial_failure');
            self::assertSame(1, $this->fixed->evaluations);
            self::assertSame([],
                array_values(
                    array_filter(
                        $log->statements,
                        static fn(string $sql): bool => str_contains($sql, 'FROM publication_text'),
                    ),
                ));
        } finally {
            $connection->close();
        }
    }

    public function testOwnerRevocationAndOrdinaryEditsCommitDuringAutocommitHydration(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $before = $this->read($this->query());
        $other = SyntheticDatabase::connect();
        $entered = false;
        $gate = new InstallationQueryGate(function () use ($s, $event, $other, &$entered): void {
            $entered = true;
            InjectedServices::make(PublicationEdits::class, [$other, $s->base->accounts->clock, $s->base->types])
                ->update(
                    $s->base->owner,
                    $event,
                    $s->base->version($event),
                    EntryPatch::in('en')->withTitle('Committed during read')->withFixedTime(
                        FixedTimeDefinition::date('2026-11-04'),
                    ),
                );
            InjectedServices::make(Accounts::class, [$other, $s->base->accounts->clock])->logoutEverywhere($s->alice);
        }, 'SELECT publication_id,locale,title,summary,body');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $page = $this->reader($connection)->read($s->alice, $this->query());
            self::assertCount(1, $page->items);
            self::assertTrue($entered);
            self::assertSame('Committed during read', $page->items[0]->publication->title);
            self::assertSame($before->items[0]->time->columns(), $page->items[0]->time->columns());
            self::assertFalse($connection->isTransactionActive());
            $this->expectException(AuthenticationFailed::class);
            $this->reader($connection)->read($s->alice, $this->query());
        } finally {
            $other->close();
            $connection->close();
        }
    }

    public function testCacheLossKeepsAuthoredSelectionsAndSameAuthoritativeContinuation(): void
    {
        $s = $this->s->source;
        $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        $s->run($s->alice, anchor: '2026-11-02');
        $first = $this->read($this->query(1));
        $s->base->connection->executeStatement('DELETE FROM cache_occurrence');
        $s->base->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        $second = $this->read($this->query(1, $first->nextCursor));
        self::assertSame([(string) $s->event], $this->ids($second));
        self::assertSame(1, (int) $s->base->connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertSame(
            1,
            (int) $s->base->connection->fetchOne(
                'SELECT COUNT(*) FROM personal_selection WHERE account_id=?',
                [$s->base->accounts->internal($s->alice)],
            ),
        );
    }

    public function testOversizedFirstRequestAndMalformedCursorRefuseBeforeSql(): void
    {
        $s = $this->s->source;
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        $log->statements = [];
        try {
            $this->refused(fn() => $this
                ->reader($connection, maxDays: 31)->read($s->alice, new OccurrenceQuery('2026-01-01', '2028-01-01')),
                'time.invalid_window');
            $this->refused(fn() => $this
                ->reader($connection)->read($s->alice, $this->query(1, 'invalid.cursor')), 'cursor.invalid');
            self::assertSame([], $log->statements);
        } finally {
            $connection->close();
        }
    }

    public function testExpiredCursorRefusesBeforeAnyOwnerOrPayloadSql(): void
    {
        $s = $this->s->source;
        $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        $s->run($s->alice, anchor: '2026-11-02');
        $first = $this->read($this->query(1));
        $s->base->accounts->clock->modify('+901 seconds');
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        $log->statements = [];
        try {
            $this->refused(fn() => $this
                ->reader($connection)->read($s->alice, $this->query(1, $first->nextCursor)), 'cursor.invalid');
            self::assertSame([], $log->statements);
        } finally {
            $connection->close();
        }
    }

    public function testBlockedCurrentOwnerCannotUseAnEarlierValidCursor(): void
    {
        $s = $this->s->source;
        $s->mark($s->alice, 'like', SelectionTarget::publication($this->event()));
        $s->run($s->alice, anchor: '2026-11-02');
        $first = $this->read($this->query(1));
        $s->base->connection->update(
            'account',
            ['state' => 'blocked'],
            ['id' => $s->base->accounts->internal($s->alice)],
        );
        $this->refused(fn() => $this->read($this->query(1, $first->nextCursor)), 'authentication.no_longer_valid');
    }

    public function testUnavailableContentTypeStillReturnsAuthorizedGenericFields(): void
    {
        $s = $this->s->source;
        $event = $this->event();
        $s->mark($s->alice, 'like', SelectionTarget::publication($event));
        $page = $this->reader(types: new TypeRegistry([]))->read($s->alice, $this->query());
        self::assertFalse($page->items[0]->publication->typeAvailable);
        self::assertSame('Invented event', $page->items[0]->publication->title);
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->s = new RelativeRunScenario();
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::from('strict_restart'));
        $this->fixed = new PreparedFixedProvider();
    }

    protected function tearDown(): void
    {
        $this->s->source->base->connection->close();
    }
}
