<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Calendar\ReferenceFixedCalendarOccurrences as FixedCalendarOccurrences;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Physical source comparison through the same real Core page and full JSON consumer. */
class FixedCalendarOccurrencesTest extends TestCase
{
    protected ReadPolicy $readPolicy;
    protected PublicationScenario $s;
    protected Identity $root;
    protected bool $ordered = false;
    protected bool $setBased = false;
    private int $sequence = 0;

    /** @return iterable<string, array{string}> */
    public static function unsupported(): iterable
    {
        foreach (
            [
                'provider',
                'schema',
                'data',
                'root property',
                'data list',
                'recurrence',
                'calendar',
                'variant',
            ] as $case
        ) {
            yield $case => [$case];
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function paddedKeys(): iterable
    {
        yield 'provider' => ['provider_key', 'calendify.fixed '];
        yield 'calendar' => ['calendar_key', 'gregorian '];
        yield 'variant' => ['variant_key', 'default '];
    }

    /** @return iterable<string, array{string}> */
    public static function parameterEncodings(): iterable
    {
        yield 'whitespace' => ["{\n\"schema\" : \"urn:calendify:payload:time-fixed:1\", \"data\" : { } }"];
        yield 'escaped names' => ['{"sch\u0065ma":"urn:calendify:payload:time-fixed:1","d\u0061ta":{}}'];
        yield 'repeated names' => ['{"schema":"urn:calendify:payload:time-fixed:1","data":{},"d\u0061ta":{}}'];
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBounds(): iterable
    {
        yield 'missing all-day end' => ['missing all-day end'];
        yield 'invalid Gregorian day' => ['invalid Gregorian day'];
    }

    /** @return iterable<string, array{string}> */
    public static function mutations(): iterable
    {
        foreach (['text', 'raw time', 'raw unused field', 'override'] as $case) {
            yield $case => [$case];
        }
    }

    public function testCompleteMixedLongOverlapPageEqualsCanonicalWithoutAnyCacheMutation(): void
    {
        $this->event(FixedTimeDefinition::date('2026-10-30', '2026-11-04'));
        $this->event();
        $this->event(FixedTimeDefinition::date('2026-11-02', null, true));
        $this->event(FixedTimeDefinition::zoned('2026-11-02T12:00:00.000001', null, 'UTC'));
        $this->event(FixedTimeDefinition::zoned('2026-11-02T12:00:00.000002', null, 'UTC'));
        $this->event(visibility: 'private');
        $this->equivalent();
        $before = $this->cache();
        $page = $this->read();
        self::assertCount(5, $page->items);
        self::assertSame($before, $this->cache());
        $this->s->connection->executeStatement('DELETE FROM cache_occurrence');
        $this->s->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        self::assertSame($this->document($page), $this->document($this->read()));
        self::assertSame(['coverage' => 0, 'rows' => 0], $this->cache());
    }

    protected function event(?FixedTimeDefinition $time = null, string $visibility = 'public'): Identity
    {
        $event = $this->s->event('fixed-' . (++$this->sequence), $visibility)->id;
        if (null !== $time) {
            $series = Identity::fromBytes(
                (string) $this->s->connection->fetchOne(
                    'SELECT public_uuid FROM time_rule WHERE content_id=?',
                    [$this->s->internal($event)],
                ),
            );
            InjectedServices::make(
                PublicationEdits::class,
                [$this->s->connection, $this->s->accounts->clock, $this->s->types],
            )->update($this->s->owner, $event, '1', EntryPatch::in('en')->withFixedTime($time, series: $series));
        }
        $this->place($event);

        return $event;
    }

    private function place(Identity $event): void
    {
        $this->s->connection->insert('collection_item', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $this->s->internal($this->root),
            'child_id' => $this->s->internal($event),
            'position' => $this->sequence,
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    protected function equivalent(?OccurrenceQuery $query = null): void
    {
        $query ??= $this->query();
        $canonical = $this->reader(canonical: true)->read(null, $this->root, $query);
        $actual = $this->read($query);
        $expected = $this->document($canonical);
        $candidate = $this->document($actual);
        self::assertSame(null !== $expected['nextCursor'], null !== $candidate['nextCursor']);
        unset($expected['nextCursor'], $candidate['nextCursor']);
        self::assertSame($expected, $candidate);
    }

    private function query(): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08');
    }

    /** @phpstan-impure Current SQL state changes between calls. */
    protected function read(?OccurrenceQuery $query = null): CollectionOccurrencePage
    {
        return $this->reader()->read(null, $this->root, $query ?? $this->query());
    }

    protected function reader(
        ?Connection $connection = null,
        bool $canonical = false,
        ?RuleRegistry $registry = null,
    ): CollectionOccurrences {
        $connection ??= $this->s->connection;
        $registry ??= new RuleRegistry([new FixedRuleProvider()]);
        $source = $canonical
            ? InjectedServices::make(
                CalendarOccurrences::class,
                [
                    $connection,
                    $this->s->accounts->clock,
                    $registry,
                    'prepareFixed' => false,
                    'policies' => $this->readPolicy,
                ],
            )
            : ($this->ordered ? InjectedServices::make(
                CalendarOccurrences::class,
                [$connection, $this->s->accounts->clock, $registry, 'policies' => $this->readPolicy],
            )
                : new FixedCalendarOccurrences($connection, $registry, policies: $this->readPolicy));

        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                $source,
                $this->s->types,
                new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-fixed-key-', 4)),
            ],
            InjectedServices::forConnection($connection),
        );
    }

    /** @return array<string, mixed> */
    private function document(CollectionOccurrencePage $page): array
    {
        return json_decode((new CalendarPageEncoder())->encode($page), true, 16, \JSON_THROW_ON_ERROR);
    }

    /** @return array{coverage: int, rows: int} */
    private function cache(): array
    {
        return [
            'coverage' => (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM cache_evaluation_coverage'),
            'rows' => (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM cache_occurrence'),
        ];
    }

    public function testMovedExcludedIncludedAndTextOverridesShareCanonicalSemantics(): void
    {
        $moved = $this->event(FixedTimeDefinition::date('2026-01-01'));
        $this->patch($moved, 'unit', 'move', '2026-11-03', '2026-11-04');
        $excluded = $this->event();
        $this->patch($excluded, 'unit', 'exclude');
        $included = $this->event(FixedTimeDefinition::date('2026-01-01'));
        $this->patch($included, 'additional:1', 'include', '2026-11-02', '2026-11-03');
        $text = $this->event();
        $this->patch($text, 'unit', 'replace', texts: '{"en":{"title":"Invented override","summary":"","body":null}}');
        $this->equivalent();
        $page = $this->read();
        self::assertCount(3, $page->items);
        self::assertSame('Invented override', $page->items[0]->publication->title);
        self::assertSame('additional:1', $page->items[1]->target->originalKey);
        self::assertSame('unit', $page->items[2]->target->originalKey);
        self::assertSame((string) $moved, (string) $page->items[2]->target->publication);
    }

    private function patch(
        Identity $event,
        string $key,
        string $action,
        ?string $start = null,
        ?string $until = null,
        ?string $texts = null,
    ): void {
        $this->s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $this->rule($event),
            'original_key' => $key,
            'action' => $action,
            'replacement_shape' => null === $start ? null : 'date',
            'start_date' => $start,
            'end_date' => $until,
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":' . (null === $texts ? '{}'
                    : '{"texts":' . $texts . '}') . '}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    protected function rule(Identity $event): string
    {
        return (string) $this->s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=? ORDER BY id LIMIT 1',
            [$this->s->internal($event)],
        );
    }

    public function testRepeatedReasonsAndFullTieTraversalEqualCanonical(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->event();
        }
        $event = $this->event();
        $this->place($event);
        $all = $this->read();
        $this->equivalent();
        $seen = [];
        $cursor = null;
        do {
            $page = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 2, after: $cursor));
            foreach ($page->items as $item) {
                $seen[] = (string) $item->target->publication;
            }
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        self::assertSame(array_map(static fn($item): string => (string) $item->target->publication, $all->items),
            $seen,
        );
        self::assertCount(8, array_unique($seen));
    }

    public function testSkippedDateOrderingAndEmptyUtcDomainEqualCanonical(): void
    {
        $this->event(FixedTimeDefinition::date('2011-12-30'));
        $this->event(FixedTimeDefinition::date('2011-12-31'));
        $this->event(FixedTimeDefinition::zoned('2011-12-30T10:00:00', null, 'UTC'));
        $this->equivalent(new OccurrenceQuery('2011-12-30', '2012-01-01', 'Pacific/Apia'));
        $this->equivalent(new OccurrenceQuery('2011-12-30', '2011-12-31', 'Pacific/Apia'));
        self::assertCount(1, $this->read(new OccurrenceQuery('2011-12-30', '2011-12-31', 'Pacific/Apia'))->items);
    }

    public function testInvalidNonIncludeOriginalFailsEvenOutsideTheWindow(): void
    {
        $event = $this->event(FixedTimeDefinition::date('2026-01-01'));
        $this->patch($event, 'not-a-fixed-original', 'exclude');
        $this->expectExceptionMessage('evaluation.exception_original_missing');
        $this->read();
    }

    public function testPrivateItemProviderIsPrunedButCanonicalParentDoesNotHidePublicContent(): void
    {
        $hidden = $this->event(visibility: 'private');
        $this->s->connection->executeStatement("UPDATE time_rule SET provider_key='missing.provider'");
        $public = $this->event();
        $ancestor = $this->s->calendar('private-ancestor', 'private')->id;
        $this->s->connection->update(
            'content',
            ['canonical_schedule_id' => $this->s->internal($ancestor)],
            ['id' => $this->s->internal($public)],
        );
        $this->equivalent();
        self::assertCount(1, $this->read()->items);
        self::assertSame((string) $public, (string) $this->read()->items[0]->publication->id);
        self::assertNotSame((string) $hidden, (string) $public);
    }

    #[DataProvider('unsupported')]
    public function testUnknownOrUnsupportedFixedSourcesFailInsteadOfSuccessfulEmpty(string $change): void
    {
        $event = $this->event(FixedTimeDefinition::date('2026-01-01'));
        $rule = $this->rule($event);
        $values = match ($change) {
            'provider' => ['provider_key' => 'missing.provider'],
            'schema' => ['parameters' => '{"schema":"urn:calendify:payload:unknown:1","data":{}}'],
            'data' => ['parameters' => '{"schema":"urn:calendify:payload:time-fixed:1","data":{"unexpected":1}}'],
            'root property' => ['parameters' => '{"schema":"urn:calendify:payload:time-fixed:1","data":{},"unexpected":1}'],
            'data list' => ['parameters' => '{"schema":"urn:calendify:payload:time-fixed:1","data":[]}'],
            'recurrence' => ['rrule' => 'FREQ=DAILY'],
            'calendar' => ['calendar_key' => 'unsupported'],
            'variant' => ['variant_key' => 'unsupported'],
            default => throw new LogicException('test.invalid_change'),
        };
        $this->s->connection->update('time_rule', $values, ['id' => $rule]);
        $this->expectExceptionMessage(
            $this->ordered ? match ($change) {
                'provider' => 'time.provider_unavailable',
                'schema' => 'payload.wrong_selector',
                'data', 'root property', 'data list' => 'payload.invalid',
                default => 'time.unsupported_fixed_definition',
            } : 'time.fixed_reader_unsupported',
        );
        $this->read();
    }

    #[DataProvider('paddedKeys')]
    public function testNativeFixedKeysMatchExactProviderSemanticsOutsideWindow(string $field, string $value): void
    {
        $event = $this->event(FixedTimeDefinition::date('2026-01-01'));
        $this->s->connection->update('time_rule', [$field => $value], ['id' => $this->rule($event)]);
        $refused = false;
        try {
            $this->reader(canonical: true)->read(null, $this->root, $this->query());
        } catch (DomainException|InvalidArgumentException) {
            $refused = true;
        }
        self::assertTrue($refused, 'The canonical provider uses exact semantic keys.');
        $this->expectExceptionMessage(
            $this->ordered ? ('provider_key' === $field ? 'time.provider_unavailable'
                : 'time.unsupported_fixed_definition') : 'time.fixed_reader_unsupported',
        );
        $this->read();
    }

    #[DataProvider('parameterEncodings')]
    public function testStoredFixedObjectValidationAgreesWithCanonicalAcrossEncodings(string $parameters): void
    {
        $event = $this->event();
        $this->s->connection->update('time_rule', ['parameters' => $parameters], ['id' => $this->rule($event)]);
        $baseline = null;
        try {
            $baseline = $this->document($this->reader(canonical: true)->read(null, $this->root, $this->query()));
        } catch (DomainException|InvalidArgumentException) {
        }
        $candidate = null;
        try {
            $candidate = $this->document($this->read());
        } catch (DomainException|InvalidArgumentException) {
        }
        self::assertSame(null === $baseline, null === $candidate);
        if (null !== $baseline && null !== $candidate) {
            self::assertSame($baseline, $candidate);
        }
    }

    #[DataProvider('invalidBounds')]
    public function testInvalidStoredBoundsOutsideTheWindowCannotBecomeEmpty(string $case): void
    {
        $event = $this->event(FixedTimeDefinition::date('2026-01-01'));
        $oldMode = (string) $this->s->connection->fetchOne('SELECT @@sql_mode');
        try {
            $this->s->connection->executeStatement("SET SESSION sql_mode='ALLOW_INVALID_DATES'");
            $values = 'missing all-day end' === $case ? ['end_date' => null]
                : ['start_date' => '2026-02-30', 'end_date' => '2026-03-02'];
            $this->s->connection->update('time_rule', $values, ['id' => $this->rule($event)]);
        } finally {
            $this->s->connection->executeStatement('SET SESSION sql_mode=?', [$oldMode]);
        }
        $refused = false;
        try {
            $this->reader(canonical: true)->read(null, $this->root, $this->query());
        } catch (DomainException|InvalidArgumentException) {
            $refused = true;
        }
        self::assertTrue($refused, 'The canonical provider refuses the invalid source.');
        $this->expectExceptionMessage(
            $this->ordered ? ('missing all-day end' === $case ? 'time.all_day_end_required' : 'time.invalid_date')
                : 'time.fixed_reader_unsupported',
        );
        $this->read();
    }

    public function testCustomProviderCannotBeBypassedJustBecauseItUsesTheFixedKey(): void
    {
        $this->event();
        $provider = new ControlledTimeProvider('incomplete');
        $this->expectExceptionMessage(
            $this->ordered ? 'evaluation.incomplete_provider' : 'time.fixed_reader_unavailable',
        );
        try {
            $this->reader(registry: new RuleRegistry([$provider]))->read(null, $this->root, $this->query());
        } finally {
            if ($this->ordered) {
                self::assertGreaterThan(
                    0,
                    $provider->evaluations,
                    'The configured provider must actually run through the common evaluator.',
                );
            }
        }
    }

    public function testEmptyCalendarStillChecksTimeDataAndDoesNotNeedAFixedProvider(): void
    {
        self::assertSame([],
            $this
                ->reader(registry: new RuleRegistry([]))->read(null, $this->root, $this->query())->items);
        $this->s->connection->update('core_installation', ['time_data_version' => 'synthetic-mismatch'], ['id' => 1]);
        $this->expectExceptionMessage('time.data_upgrade_required');
        $this->read();
    }

    public function testCacheLossDoesNotInvalidateAnAuthoritativeContinuationOrCreateDerivedRows(): void
    {
        $this->event();
        $later = $this->event(FixedTimeDefinition::date('2026-11-02'));
        $this->reader(canonical: true)->read(null, $this->root, $this->query());
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        $this->s->connection->executeStatement('DELETE FROM cache_occurrence');
        $this->s->connection->executeStatement('DELETE FROM cache_evaluation_coverage');
        $next = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor));
        self::assertSame((string) $later, (string) $next->items[0]->target->publication);
        self::assertSame(['coverage' => 0, 'rows' => 0], $this->cache());
    }

    #[DataProvider('mutations')]
    public function testCurrentSourceAndTextMutationsRequireRestart(string $change): void
    {
        $this->readPolicy = new ReadPolicy($this->readPolicy->freshness, PaginationPolicy::StrictRestart);
        $this->event();
        $later = $this->event(FixedTimeDefinition::date('2026-11-02'));
        $first = $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1));
        match ($change) {
            'text' => InjectedServices::make(
                PublicationEdits::class,
                [$this->s->connection, $this->s->accounts->clock, $this->s->types],
            )->update(
                $this->s->owner,
                $later,
                $this->s->version($later),
                EntryPatch::in('en')->withTitle('Invented changed title'),
            ),
            'raw time' => $this->s->connection->update(
                'time_rule',
                ['start_date' => '2026-11-06', 'end_date' => '2026-11-07'],
                ['id' => $this->rule($later)],
            ),
            'raw unused field' => $this->s->connection->update(
                'time_rule',
                ['end_fold_policy' => 'earlier'],
                ['id' => $this->rule($later)],
            ),
            'override' => $this->patch(
                $later,
                'unit',
                'replace',
                texts: '{"en":{"title":"Invented occurrence title"}}',
            ),
            default => throw new LogicException('test.invalid_change'),
        };
        $this->expectExceptionMessage('cursor.restart_required');
        $this->read(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor));
    }

    public function testLargePatchBatchIsAdmittedBeforeBufferedPayloadFetch(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $event = $this->event();
            $this->patch(
                $event,
                'unit',
                'replace',
                texts: json_encode(['en' => ['body' => str_repeat('a', 60000)]],
                    \JSON_THROW_ON_ERROR),
            );
        }
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        try {
            $page = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertCount(3, $page->items);
            foreach ($page->items as $item) {
                self::assertSame(str_repeat('a', 60000), $item->publication->body);
            }
        } finally {
            $connection->close();
        }
    }

    public function testCurrentMachineAuthorityAndIndependentPublisherPermissionAreRechecked(): void
    {
        $this->event(visibility: 'private');
        $this->event(FixedTimeDefinition::date('2026-11-02'), 'private');
        $client = new ClientAuthorityScenario($this->s, ['publication.read_private', 'publisher.read_private']);
        $read = $client->credential(['publication.read_private']);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1);
        $first = $this->reader()->read($read, $this->root, $query);
        self::assertCount(1, $first->items);
        self::assertNull($first->items[0]->publication->publisher);
        $both = $client->credential(['publication.read_private', 'publisher.read_private']);
        self::assertNotNull($this->reader()->read($both, $this->root, $query)->items[0]->publication->publisher);
        $this->s->connection->executeStatement(
            'UPDATE api_client_credential SET revoked_at=UTC_TIMESTAMP(6) WHERE public_uuid=?',
            [$read->clientCredential?->bytes()],
            [ParameterType::BINARY],
        );
        $this->expectExceptionMessage('authentication.no_longer_valid');
        $this
            ->reader()->read(
                $read,
                $this->root,
                new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 1, after: $first->nextCursor),
            );
    }

    public function testCurrentRevocationCommittedBeforeTheReadSuppressesThePage(): void
    {
        $this->event();
        $gate = new InstallationQueryGate(function (): void {
            InjectedServices::make(
                PublicationEdits::class,
                [$this->s->connection, $this->s->accounts->clock, $this->s->types],
            )->update(
                $this->s->owner,
                $this->root,
                '1',
                EntryPatch::in('en')->withVisibility('private')->withState('published'),
            );
        });
        $connection = SyntheticDatabase::connect(true, $gate);
        try {
            $this->expectExceptionMessage('resource.not_found');
            $this->reader($connection)->read(null, $this->root, $this->query());
        } finally {
            $connection->close();
        }
    }

    public function testCommittedOrdinaryEditsCanAppearWhileAlreadySelectedTimesFinish(): void
    {
        $event = $this->event();
        $before = $this->read();
        $rule = $this->rule($event);
        $series = Identity::fromBytes(
            (string) $this->s->connection->fetchOne('SELECT public_uuid FROM time_rule WHERE id=?', [$rule]),
        );
        $entered = false;
        $gate = new InstallationQueryGate(function () use ($event, $series, &$entered): void {
            $entered = true;
            InjectedServices::make(
                PublicationEdits::class,
                [$this->s->connection, $this->s->accounts->clock, $this->s->types],
            )->update(
                $this->s->owner,
                $event,
                $this->s->version($event),
                EntryPatch::in('en')->withTitle('Changed during hydration')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-03'),
                    series: $series,
                ),
            );
        }, 'SELECT publication_id,locale,title,summary,body FROM publication_text');
        $connection = SyntheticDatabase::connect(true, $gate);
        try {
            $page = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertTrue($entered);
            self::assertCount(1, $page->items);
            self::assertSame('Changed during hydration', $page->items[0]->publication->title);
            self::assertSame($before->items[0]->time->columns(), $page->items[0]->time->columns());
            $next = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertSame('Changed during hydration', $next->items[0]->publication->title);
            self::assertSame('2026-11-03', $next->items[0]->time->startDate);
        } finally {
            $connection->close();
        }
    }

    public function testUncommittedRequiredRuleEditKeepsTheCommittedViewAndRollback(): void
    {
        $rule = $this->rule($this->event());
        $before = $this->read();
        $connection = SyntheticDatabase::connect();
        $this->s->connection->beginTransaction();
        try {
            $this->s->connection->fetchOne('SELECT id FROM time_rule WHERE id=? FOR UPDATE', [$rule]);
            $this->s->connection->executeStatement(
                "UPDATE time_rule SET start_date='2026-11-03',end_date='2026-11-04' WHERE id=?",
                [$rule],
            );
            $page = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertCount(1, $page->items);
            self::assertSame($before->items[0]->time->columns(), $page->items[0]->time->columns());
            $this->s->connection->rollBack();
            self::assertSame(
                $before->items[0]->time->columns(),
                $this
                    ->reader($connection)->read(null, $this->root, $this->query())->items[0]->time->columns(),
            );
        } finally {
            if ($this->s->connection->isTransactionActive()) {
                $this->s->connection->rollBack();
            }
            $connection->close();
        }
    }

    public function testBatchBoundaryAndCompleteEmptyEqualCanonical(): void
    {
        $event = $this->event();
        $rule = $this->s->connection->fetchAssociative('SELECT * FROM time_rule WHERE id=?', [$this->rule($event)]);
        self::assertIsArray($rule);
        unset($rule['id'], $rule['read_guard'], $rule['read_supported'], $rule['read_bytes'], $rule['identity_digest'], $rule['relative_result_shape'], $rule['relative_start_time'], $rule['relative_duration_days'], $rule['parameter_bytes'], $rule['relative_context_free']);
        for ($i = 0; $i < 505; ++$i) {
            $rule['public_uuid'] = Identity::create()->bytes();
            $this->s->connection->insert(
                'time_rule',
                $rule,
                ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
            );
        }
        $this->equivalent(new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100));
        $empty = new OccurrenceQuery('2027-11-01', '2027-11-08');
        $this->equivalent($empty);
        self::assertSame([], $this->read($empty)->items);
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->s = new PublicationScenario();
        $this->root = $this->s->calendar()->id;
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
