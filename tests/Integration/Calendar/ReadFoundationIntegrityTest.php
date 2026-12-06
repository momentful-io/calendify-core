<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\ViewerOrder;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DateTimeZone;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

/** Scope, integrity and fence regressions. Generous test allowances do not establish production latency. */
final class ReadFoundationIntegrityTest extends TestCase
{
    protected ReadPolicy $readPolicy;
    private PublicationScenario $scenario;
    private Identity $root;
    private int $sequence = 0;

    /** @return iterable<string,array{bool}> */
    public static function tieDomains(): iterable
    {
        yield 'same DATE' => [false];
        yield 'same UTC microsecond' => [true];
    }

    public function testNonmemberMetadataCannotSubstituteAnAuthorizedMemberAndEnterThePage(): void
    {
        $event = $this->event();
        $outside = $this->scenario->event('nonmember')->id;
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $expected = $this->document($this->reader(reference: true)->read(null, $this->root, $this->query()));
        $this->reader()->read(null, $this->root, $this->query());
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $corrupt = json_encode(
            ['ids' => [$this->scenario->internal($outside)], 'direct' => true, 'fixed' => true, 'rules' => true],
            \JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            1,
            $this->scenario->connection->executeStatement(
                'UPDATE cache_collection_read_metadata SET metadata=?',
                [$corrupt],
            ),
        );
        $actual = $this->reader()->read(null, $this->root, $this->query());
        self::assertSame($expected, $this->document($actual));
        self::assertSame(
            $corrupt,
            $this->scenario->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
        );
        self::assertCount(1, $actual->items);
        self::assertSame((string) $event, (string) $actual->items[0]->target->publication);
        self::assertNotSame((string) $this->series($outside), (string) $actual->items[0]->target->series);
    }

    private function event(string $visibility = 'public'): Identity
    {
        $event = $this->scenario->event('integrity-' . (++$this->sequence), $visibility)->id;
        InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        )->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($this->root, $event),
            $this->scenario->version($this->root),
        );

        return $event;
    }

    /** @return array<string,mixed> Full document except opaque cursor bytes, whose presence is retained. */
    private function document(CollectionOccurrencePage $page): array
    {
        $document = json_decode((new CalendarPageEncoder())->encode($page), true, 16, \JSON_THROW_ON_ERROR);
        $document['nextCursor'] = null !== $page->nextCursor;

        return $document;
    }

    /** @phpstan-impure Creates a reader of mutable SQL state. */
    private function reader(?Connection $connection = null, bool $reference = false): CollectionOccurrences
    {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $connection ?? $this->scenario->connection,
                        $this->scenario->accounts->clock,
                        new RuleRegistry([new FixedRuleProvider()]),
                        'prepareFixed' => !$reference,
                        'policies' => $this->readPolicy,
                    ],
                ),
                $this->scenario->types,
                $this->cursors(),
            ],
        );
    }

    private function cursors(): SignedReadCursor
    {
        return new SignedReadCursor($this->scenario->accounts->clock, str_repeat('synthetic-integrity-key-', 4));
    }

    private function query(?string $after = null, int $size = 15): OccurrenceQuery
    {
        return new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: $size, after: $after);
    }

    private function maintenance(): PreparationMaintenance
    {
        return InjectedServices::make(
            PreparationMaintenance::class,
            [
                $this->scenario->connection,
                $this->scenario->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                $this->readPolicy,
            ],
        );
    }

    private function series(Identity $event): Identity
    {
        return Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE id=?',
                [$this->rule($event)],
            ),
        );
    }

    private function rule(Identity $event): string
    {
        return (string) $this->scenario->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=? ORDER BY id LIMIT 1',
            [$this->scenario->internal($event)],
        );
    }

    public function testOutOfWindowReadRemainsPureAndExplicitMaintenanceRecoversCorruptionAndLoss(): void
    {
        $event = $this->event();
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $query = new OccurrenceQuery('2026-11-03', '2026-11-08');
        self::assertSame([], $this->reader()->read(null, $this->root, $query)->items);
        self::assertSame(0, $this->facts());
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $query);
        $corrupt = '{"ids":[],"direct":true,"fixed":true,"rules":false}';
        self::assertSame(
            1,
            $this->scenario->connection->executeStatement(
                'UPDATE cache_collection_read_metadata SET metadata=?',
                [$corrupt],
            ),
        );
        self::assertSame([], $this->reader()->read(null, $this->root, $query)->items);
        self::assertSame(
            $corrupt,
            $this->scenario->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata'),
        );
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $query);
        $raw = $this->scenario->connection->fetchOne('SELECT metadata FROM cache_collection_read_metadata');
        $stored = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([$this->scenario->internal($event)], $stored['ids']);
        self::assertSame(
            1,
            $this->scenario->connection->executeStatement('DELETE FROM cache_collection_read_metadata'),
        );
        self::assertSame([], $this->reader()->read(null, $this->root, $query)->items);
        self::assertSame(0, $this->facts());
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $query);
        self::assertSame(1, $this->facts());
    }

    private function facts(): int
    {
        return (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM cache_collection_read_metadata');
    }

    public function testPrivilegedReconciliationIncludesPrivateSourceWithoutGrantingAnonymousRead(): void
    {
        $event = $this->event('private');
        self::assertCount(1, $this->reader()->read($this->scenario->owner, $this->root, $this->query())->items);
        self::assertSame([], $this->reader()->read(null, $this->root, $this->query())->items);
        $this->scenario->connection->update(
            'time_rule',
            ['start_date' => '2026-11-04', 'end_date' => '2026-11-05'],
            ['id' => $this->rule($event)],
        );
        $result = $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        self::assertSame('rebuilt', $result['status']);
        self::assertSame(1, $result['checked_rules']);
        $actual = $this->reader()->read($this->scenario->owner, $this->root, $this->query());
        self::assertSame('2026-11-04', $actual->items[0]->time->startDate);
        self::assertSame(
            $this->document(
                $this
                    ->reader(reference: true)->read($this->scenario->owner, $this->root, $this->query()),
            ),
            $this->document($actual),
        );
        self::assertFalse($this->maintenance()->status()['maintenance']);
        self::assertSame([], $this->reader()->read(null, $this->root, $this->query())->items);
    }

    public function testOldMaintenanceEpochClassificationCannotResurrectItsFormerSourceOrSeal(): void
    {
        $event = $this->event();
        $this->reader()->read(null, $this->root, $this->query());
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $old = $this->scenario->connection->fetchAssociative('SELECT * FROM cache_collection_read_metadata');
        self::assertIsArray($old);
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $this->scenario->connection->update(
            'time_rule',
            ['start_date' => '2026-11-05', 'end_date' => '2026-11-06'],
            ['id' => $this->rule($event)],
        );
        $this->maintenance()->begin();
        $this->maintenance()->resume();
        $this->scenario->connection->insert('cache_collection_read_metadata', $old, ['seal' => ParameterType::BINARY]);
        $actual = $this->reader()->read(null, $this->root, $this->query());
        self::assertSame('2026-11-05', $actual->items[0]->time->startDate);
        self::assertSame(
            $old['seal'],
            $this->scenario->connection->fetchOne('SELECT seal FROM cache_collection_read_metadata'),
        );
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        self::assertNotSame(
            $old['seal'],
            $this->scenario->connection->fetchOne('SELECT seal FROM cache_collection_read_metadata'),
        );
        self::assertSame(
            $this->document(
                $this
                    ->reader(reference: true)->read(null, $this->root, $this->query()),
            ),
            $this->document($actual),
        );
    }

    public function testRetainedClassificationDoesNotStoreTemporalBoundsAcrossCoreAndExternalEdits(): void
    {
        $event = $this->event();
        $this->reader()->read(null, $this->root, $this->query());
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $old = $this->scenario->connection->fetchAssociative('SELECT * FROM cache_collection_read_metadata');
        self::assertIsArray($old);
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        $edits->update(
            $this->scenario->owner,
            $event,
            $this->scenario->version($event),
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-03'), series: $this->series($event)),
        );
        self::assertSame(
            $old,
            $this->scenario->connection->fetchAssociative('SELECT * FROM cache_collection_read_metadata'),
        );
        self::assertSame(
            '2026-11-03',
            $this
                ->reader()->read(null, $this->root, $this->query())->items[0]->time->startDate,
        );
        $this->scenario->connection->update(
            'time_rule',
            ['start_date' => '2026-11-05', 'end_date' => '2026-11-06'],
            ['id' => $this->rule($event)],
        );
        $this->maintenance()->execute(MaintenanceAction::Rebuild, $this->root, $this->query());
        $actual = $this->reader()->read(null, $this->root, $this->query());
        self::assertSame('2026-11-05', $actual->items[0]->time->startDate);
        self::assertSame(
            $this->document(
                $this
                    ->reader(reference: true)->read(null, $this->root, $this->query()),
            ),
            $this->document($actual),
        );
    }

    public function testVerifiedViewKeepsItsTimeWhenAnUnversionedEditCommitsDuringHydration(): void
    {
        $event = $this->event();
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $before = $this->reader()->read(null, $this->root, $this->query());
        $changed = false;
        $gate = new InstallationQueryGate(function () use ($event, &$changed): void {
            $this->scenario->connection->update(
                'time_rule',
                ['start_date' => '2026-11-04', 'end_date' => '2026-11-05'],
                ['id' => $this->rule($event)],
            );
            $changed = true;
        }, 'SELECT publication_id,locale,title,summary,body FROM publication_text');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $first = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertTrue($changed);
            self::assertSame($this->document($before), $this->document($first));
            self::assertFalse($connection->isTransactionActive());
            $actual = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertSame('2026-11-04', $actual->items[0]->time->startDate);
            self::assertSame(
                $this->document(
                    $this
                        ->reader(reference: true)->read(null, $this->root, $this->query()),
                ),
                $this->document($actual),
            );
        } finally {
            $connection->close();
        }
    }

    public function testRootRevocationBeforeProtectedHydrationRefusesThisAndTheNextRead(): void
    {
        $this->event();
        $this->reader()->read(null, $this->root, $this->query());
        $changed = false;
        $gate = new InstallationQueryGate(function () use (&$changed): void {
            InjectedServices::make(
                PublicationEdits::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $this->root,
                $this->scenario->version($this->root),
                EntryPatch::in('en')->withVisibility('private'),
            );
            $changed = true;
        }, 'SELECT publication_id,locale,title,summary,body FROM publication_text');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            foreach (range(1, 2) as $attempt) {
                try {
                    $this->reader($connection)->read(null, $this->root, $this->query());
                    self::fail('The revoked root must not expose protected hydration.');
                } catch (DomainException $failure) {
                    self::assertSame('resource.not_found', $failure->getMessage());
                }
            }
            self::assertTrue($changed);
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->close();
        }
    }

    public function testCandidateRevocationCanPruneTheCurrentPageAndIsEnforcedNextRequest(): void
    {
        $entries = [$this->event(), $this->event()];
        $before = $this->reader()->read(null, $this->root, $this->query(size: 1));
        $hidden = $before->items[0]->target->publication;
        $visible = (string) $entries[0] === (string) $hidden ? $entries[1] : $entries[0];
        $changed = false;
        $gate = new InstallationQueryGate(function () use ($hidden, &$changed): void {
            InjectedServices::make(
                PublicationEdits::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $hidden,
                $this->scenario->version($hidden),
                EntryPatch::in('en')->withVisibility('private'),
            );
            $changed = true;
        }, 'SELECT r.rule_id id');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $actual = $this->reader($connection)->read(null, $this->root, $this->query(size: 1));
            self::assertTrue($changed);
            self::assertCount(1, $actual->items);
            self::assertSame((string) $visible, (string) $actual->items[0]->target->publication);
            self::assertNull($actual->nextCursor);
            $next = $this->reader($connection)->read(null, $this->root, $this->query(size: 1));
            self::assertSame((string) $visible, (string) $next->items[0]->target->publication);
            self::assertNull($next->nextCursor);
        } finally {
            $connection->close();
        }
    }

    public function testNewlyPublicCandidateCanAppearInTheCurrentVerifiedRead(): void
    {
        $this->readPolicy = new ReadPolicy(FreshnessPolicy::VerifyOnRead, $this->readPolicy->pagination);
        $public = $this->event();
        $private = $this->event('private');
        $changed = false;
        $gate = new InstallationQueryGate(function () use ($private, &$changed): void {
            InjectedServices::make(
                PublicationEdits::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $private,
                $this->scenario->version($private),
                EntryPatch::in('en')->withVisibility('public')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-03'),
                    series: $this->series($private),
                ),
            );
            $changed = true;
        }, 'SELECT r.rule_id id');
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $first = $this->reader($connection)->read(null, $this->root, $this->query());
            self::assertTrue($changed);
            self::assertSame([(string) $public, (string) $private],
                array_map(static fn($item): string => (string) $item->target->publication, $first->items));
            self::assertSame(['2026-11-01', '2026-11-03'],
                array_map(static fn($item): ?string => $item->time->startDate, $first->items));
            $next = $this->reader()->read(null, $this->root, $this->query());
            self::assertCount(2, $next->items);
            self::assertSame([(string) $public, (string) $private],
                array_map(static fn($item): string => (string) $item->target->publication, $next->items));
            self::assertSame(['2026-11-01', '2026-11-03'],
                array_map(static fn($item): ?string => $item->time->startDate, $next->items));
            self::assertSame(
                $this->document(
                    $this
                        ->reader(reference: true)->read(null, $this->root, $this->query()),
                ),
                $this->document($next),
            );
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('tieDomains')]
    public function testLargeIdentityTiesSeekFirstMiddleAndFinalFullPagesWithBoundedNativeFetch(bool $zoned): void
    {
        $event = $this->event();
        if ($zoned) {
            InjectedServices::make(
                PublicationEdits::class,
                [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
            )->update(
                $this->scenario->owner,
                $event,
                $this->scenario->version($event),
                EntryPatch::in('en')->withFixedTime(
                    FixedTimeDefinition::zoned('2026-11-01T12:00:00.123456', null, 'UTC'),
                    series: $this->series($event),
                ),
            );
        }
        $series = $this->seedTies($event, 4096);
        usort($series, static fn(Identity $left, Identity $right): int
            => strcmp(
                SelectionTarget::occurrence($event, $left, 'unit')->digest(),
                SelectionTarget::occurrence($event, $right, 'unit')->digest(),
            ));
        $counter = (object) [
            'queries' => 0,
            'rows' => 0,
            'sql' => [],
            'captured' => [],
            'capturePlans' => '1' === getenv('CALENDIFY_TEST_CAPTURE_PLANS'),
        ];
        $connection = $this->countedConnection($counter);
        try {
            $actualReader = $this->reader($connection);
            $referenceReader = $this->reader(reference: true);
            $first = $actualReader->read(null, $this->root, $this->query());
            self::assertLessThanOrEqual(64, $counter->rows);
            self::assertLessThanOrEqual(2, $counter->queries);
            $reference = $referenceReader->read(null, $this->root, $this->query());
            self::assertSame($this->document($reference), $this->document($first));
            self::assertNotNull($first->nextCursor);
            self::assertNotNull($reference->nextCursor);
            $actualContext = $this->cursors()->decode($first->nextCursor)->context;
            $referenceContext = $this->cursors()->decode($reference->nextCursor)->context;
            $time = $zoned
                ? OccurrenceTime::utc('2026-11-01 12:00:00.123456', null)
                : OccurrenceTime::date(
                    '2026-11-01',
                    '2026-11-02',
                );
            $evidence = [];
            foreach ([0, 2048, 4090] as $offset) {
                $counter->queries = $counter->rows = 0;
                $counter->sql = [];
                $counter->captured = [];
                $actualCursor = $referenceCursor = null;
                if ($offset > 0) {
                    $after = OccurrenceOrderKey::create(
                        $time,
                        SelectionTarget::occurrence($event, $series[$offset - 1], 'unit'),
                        new ViewerOrder(new DateTimeZone('UTC')),
                    );
                    $actualCursor = $this->cursors()->issue($actualContext, $after);
                    $referenceCursor = $this->cursors()->issue($referenceContext, $after);
                }
                $actual = $actualReader->read(null, $this->root, $this->query($actualCursor));
                $expected = $referenceReader->read(null, $this->root, $this->query($referenceCursor));
                self::assertSame($this->document($expected), $this->document($actual));
                self::assertSame(
                    array_map('strval', \array_slice($series, $offset, 15)),
                    array_map(static fn($item): string => (string) $item->target->series, $actual->items),
                );
                self::assertSame($offset + 15 < 4096, null !== $actual->nextCursor);
                self::assertLessThanOrEqual(
                    64,
                    $counter->rows,
                    'Native buffered candidate rows must not exhaust the4096-item tie.',
                );
                self::assertLessThanOrEqual(2, $counter->queries);
                if ($offset > 0) {
                    self::assertNotEmpty(
                        array_filter(
                            $counter->sql,
                            static fn(string $sql): bool => str_contains($sql, 'r.identity_digest>=UNHEX(?)'),
                        ),
                    );
                }
                $pageEvidence = [
                    'offset' => $offset,
                    'returned' => \count($actual->items),
                    'candidate_statements' => $counter->queries,
                    'candidate_rows_fetched' => $counter->rows,
                ];
                if ($counter->capturePlans) {
                    $pageEvidence['physical_candidate_plans'] = $this->candidatePlanScans($counter->captured);
                }
                $counter->captured = []; // Bound values exist only in this synthetic process, never receipts or diagnostics.
                $evidence[] = $pageEvidence;
            }
            $path = '/tmp/calendify-test-tie-integrity.json';
            $records = is_file($path) ? json_decode(
                (string) file_get_contents($path),
                true,
                flags: \JSON_THROW_ON_ERROR,
            ) : [];
            $records[$zoned ? 'utc' : 'date'] = [
                'tie_count' => 4096,
                'pages' => $evidence,
                'scope' => $counter->capturePlans
                    ? 'Exact full DTO/reference and MariaDB actual candidate-plan counters; diagnostic reruns are outside response timing.'
                    : 'Exact full DTO/reference and native fetched-row proof; SQL rows examined and latency are separate.',
            ];
            file_put_contents($path, json_encode($records, \JSON_THROW_ON_ERROR));
        } finally {
            $connection->close();
        }
    }

    /** @return list<Identity> One synthetic authored owner, independently identified fixed series. */
    private function seedTies(Identity $event, int $count): array
    {
        $row = $this->scenario->connection->fetchAssociative('SELECT * FROM time_rule WHERE id=?', [$this->rule($event)],
        );
        self::assertIsArray($row);
        $series = [Identity::fromBytes((string) $row['public_uuid'])];
        unset($row['id'], $row['read_guard'], $row['read_supported'], $row['read_bytes'], $row['identity_digest'], $row['relative_result_shape'], $row['relative_start_time'], $row['relative_duration_days'], $row['parameter_bytes'], $row['relative_context_free']);
        $this->scenario->connection->beginTransaction();
        try {
            for ($index = 1; $index < $count; ++$index) {
                $identity = Identity::forSource($event, ['integrity-tie', (string) $index]);
                $row['public_uuid'] = $identity->bytes();
                $this->scenario->connection->insert(
                    'time_rule',
                    $row,
                    ['public_uuid' => ParameterType::BINARY, 'temporal_digest' => ParameterType::BINARY],
                );
                $series[] = $identity;
            }
            $this->scenario->connection->commit();
        } catch (Throwable $failure) {
            $this->scenario->connection->rollBack();
            throw $failure;
        }

        return $series;
    }

    /** Test-only DBAL driver/result counters; SQL shapes and numeric row counts only, never bound values. */
    private function countedConnection(stdClass $counter): Connection
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([
            new class ($counter) implements Middleware {
                public function __construct(private readonly stdClass $counter) {}

                public function wrap(Driver $driver): Driver
                {
                    return new class ($driver, $this->counter) extends AbstractDriverMiddleware {
                        public function __construct(Driver $driver, private readonly stdClass $counter)
                        {
                            parent::__construct($driver);
                        }

                        public function connect(#[SensitiveParameter] array $params): DriverConnection
                        {
                            return new class (parent::connect($params), $this->counter) extends
                                AbstractConnectionMiddleware {
                                public function __construct(
                                    DriverConnection $connection,
                                    private readonly stdClass $counter,
                                ) {
                                    parent::__construct($connection);
                                }

                                public function prepare(string $sql): Statement
                                {
                                    $statement = parent::prepare($sql);
                                    if (!str_starts_with($sql, 'SELECT r.rule_id id')) {
                                        return $statement;
                                    }

                                    return new class ($statement, $this->counter, $sql) extends
                                        AbstractStatementMiddleware {
                                        /** @var array<int|string,mixed> */
                                        private array $parameters = [];
                                        /** @var array<int|string,ParameterType> */
                                        private array $types = [];

                                        public function bindValue(
                                            int|string $param,
                                            mixed $value,
                                            ParameterType $type,
                                        ): void {
                                            parent::bindValue($param, $value, $type);
                                            if ($this->counter->capturePlans) {
                                                $this->parameters[$param] = $value;
                                                $this->types[$param] = $type;
                                            }
                                        }

                                        public function __construct(
                                            Statement $statement,
                                            private readonly stdClass $counter,
                                            private readonly string $sql,
                                        ) {
                                            parent::__construct($statement);
                                        }

                                        public function execute(): Result
                                        {
                                            ++$this->counter->queries;
                                            $this->counter->sql[] = $this->sql;
                                            if ($this->counter->capturePlans) {
                                                ksort($this->parameters);
                                                ksort($this->types);
                                                $this->counter->captured[] = [
                                                    'sql' => $this->sql,
                                                    'parameters' => array_values($this->parameters),
                                                    'types' => array_values($this->types),
                                                ];
                                            }

                                            return new class (parent::execute(), $this->counter) extends
                                                AbstractResultMiddleware {
                                                public function __construct(
                                                    Result $result,
                                                    private readonly stdClass $counter,
                                                ) {
                                                    parent::__construct($result);
                                                }

                                                public function fetchAllAssociative(): array
                                                {
                                                    $rows = parent::fetchAllAssociative();
                                                    $this->counter->rows += \count($rows);

                                                    return $rows;
                                                }
                                            };
                                        }
                                    };
                                }
                            };
                        }
                    };
                }
            },
        ]);
        $connection = DriverManager::getConnection($this->scenario->connection->getParams(), $configuration);
        $connection->executeStatement("SET time_zone='+00:00'");

        return $connection;
    }

    /**
     * Synthetic diagnostic only. Captured SQL/bindings and raw plans never leave this process.
     *
     * @param list<array{sql:string,parameters:list<mixed>,types:list<ParameterType>}> $captured
     *
     * @return list<array<string,mixed>> numeric engine counters and public schema identifiers only
     */
    private function candidatePlanScans(array $captured): array
    {
        $summaries = [];
        foreach ($captured as $statement) {
            // Follow the existing diagnostic helper: a separate plain DBAL connection, not
            // the product read wrapper, executes the captured statement under a native2s cap.
            $parameters = $this->scenario->connection->getParams();
            unset($parameters['wrapperClass']);
            $connection = DriverManager::getConnection($parameters);
            try {
                $connection->executeStatement("SET time_zone='+00:00'");
                $connection->executeStatement('SET SESSION max_statement_time=2');
                $raw = $connection->fetchOne(
                    'ANALYZE FORMAT=JSON ' . $statement['sql'],
                    $statement['parameters'],
                    $statement['types'],
                );
                $plan = \is_string($raw) ? $this->planDocument($raw) : null;
                if (!\is_array($plan)) {
                    throw new RuntimeException('synthetic.invalid_plan');
                }
            } catch (Throwable $failure) {
                $code = is_numeric($failure->getCode()) ? (int) $failure->getCode() : 0;
                self::fail(
                    'synthetic.candidate_plan_unavailable:' . $failure::class . ':' . $code . ':' . basename(
                        $failure->getFile(),
                    ) . ':' . $failure->getLine(),
                );
            } finally {
                $connection->close();
            }
            $tables = [];
            $sorts = 0;
            $this->planFacts($plan, $tables, $sorts);
            self::assertNotEmpty(
                $tables,
                'The diagnostic must find actual physical tables, not report zero from a retired alias.',
            );
            $summaries[] = [
                'physical_tables_found' => [] !== $tables,
                'table_access' => $tables,
                'table_rows_visited' => array_sum(array_column($tables, 'rows_visited')),
                'filesort_nodes' => $sorts,
            ];
        }

        return $summaries;
    }

    /** Diagnostic-only tolerant string decoding; exported evidence still contains numbers/schema names only.
     * @return array<array-key,mixed>
     */
    private function planDocument(string $raw): array
    {
        $quoted = $escaped = false;
        $clean = '';
        for ($index = 0, $length = \strlen($raw); $index < $length; ++$index) {
            $character = $raw[$index];
            if ($quoted && \ord($character) < 32) {
                $clean .= sprintf('\\u%04x', \ord($character));
                continue;
            }
            $clean .= $character;
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($quoted && '\\' === $character) {
                $escaped = true;
            } elseif ('"' === $character) {
                $quoted = !$quoted;
            }
        }

        return json_decode($clean, true, flags: \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param array<array-key,mixed> $node
     * @param list<array<string,mixed>> $tables
     */
    private function planFacts(array $node, array &$tables, int &$sorts): void
    {
        if (isset($node['filesort'])) {
            ++$sorts;
        }
        if (\is_string($node['table_name'] ?? null)
            && preg_match(
                '/\A(?:[A-Za-z0-9_]+|<derived[0-9]+>)\z/',
                $node['table_name'],
            )) {
            $loops = is_numeric($node['r_loops'] ?? null) ? (float) $node['r_loops'] : 0.0;
            $rows = is_numeric($node['r_rows'] ?? null) ? (float) $node['r_rows'] : 0.0;
            $access = \is_string($node['access_type'] ?? null)
            && preg_match(
                '/\A[A-Za-z0-9_]+\z/',
                $node['access_type'],
            ) ? $node['access_type'] : 'unavailable';
            $key = \is_string($node['key'] ?? null) && preg_match('/\A[A-Za-z0-9_]+\z/', $node['key']) ? $node['key']
                : null;
            $tables[] = [
                'table_alias' => $node['table_name'],
                'access_type' => $access,
                'index' => $key,
                'loops' => $loops,
                'rows_per_loop' => $rows,
                'rows_visited' => $loops * $rows,
            ];
        }
        foreach ($node as $value) {
            if (\is_array($value)) {
                $this->planFacts($value, $tables, $sorts);
            }
        }
    }

    protected function setUp(): void
    {
        $this->readPolicy = new ReadPolicy();
        $this->scenario = new PublicationScenario();
        $this->root = $this->scenario->calendar()->id;
    }

    protected function tearDown(): void
    {
        if ($this->scenario->connection->isTransactionActive()) {
            $this->scenario->connection->rollBack();
        }
        $this->scenario->connection->close();
    }
}
