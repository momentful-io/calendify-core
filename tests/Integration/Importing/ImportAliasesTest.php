<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Importing;

use Calendify\Core\Api\Operations\Dto\ImportSourceRevision;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Importing\ImportAliases;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ImportAliasesTest extends TestCase
{
    private PublicationScenario $base;
    private RecordingOperationLogger $logs;
    private ImportSourceRevision $source;
    private ImportAliases $aliases;
    private ImportItems $items;

    public function testAliasCanResolveTheSameManagedTargetAndRepeatsWithoutSideEffects(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $key = new ExternalKey('event.foreign', 'shared', ['event_list', '100']);
        $bound = $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '1', $key);
        self::assertSame(['1', '3', true], [$bound->version, $bound->sourceVersion, $bound->changed]);
        $replay = $this->aliases->bind($this->base->owner, $this->source->id, '3', $first->id, '1', $key);
        self::assertFalse($replay->changed);
        self::assertSame('3', $replay->sourceVersion);
        $resolved = $this->items->apply($this->base->owner, $this->source->id, '3', $this->item(key: $key));
        self::assertSame((string) $first->id, (string) $resolved->id);
        self::assertFalse($resolved->changed);
        self::assertSame(1, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(2, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
        self::assertCount(1, $this->logs->matching('import.alias_bind'));
    }

    private function item(
        string $title = 'Imported event',
        ?ExternalKey $key = null,
        ?ContentDetails $details = null,
    ): ImportPublication {
        $key ??= new ExternalKey('event', '500');

        return new ImportPublication(
            $key->entity, $key->externalId, new PublicationDraft(
                $this->base->publisher,
                'calendify.event',
                'en',
                $title,
                'imported-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                details: $details,
            ), 'invented-feed-500', $key->scope,
        );
    }

    public function testDeclaredUnicodeLimitsRoundTripWithoutByteTruncation(): void
    {
        $base = $this->item();
        $feed = str_repeat('😀', 512);
        $firstItem = new ImportPublication($base->entity, $base->technicalId, $base->draft, $feed);
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $firstItem);
        $key = new ExternalKey('event.foreign', str_repeat('😀', 512), array_fill(0, 16, str_repeat('é', 255)));
        $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '1', $key);
        $again = $this->items->apply(
            $this->base->owner,
            $this->source->id,
            '3',
            new ImportPublication($key->entity, $key->externalId, $base->draft, $feed, $key->scope),
        );
        self::assertSame((string) $first->id, (string) $again->id);
        self::assertFalse($again->changed);
        $stored = json_decode(
            (string) $this->base->connection->fetchOne(
                'SELECT source_tuple FROM external_identity ORDER BY id DESC LIMIT 1',
            ),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertSame($key->externalId, $stored['data']['externalId']);
        self::assertSame($key->scope, $stored['data']['scope']);
        self::assertSame(
            $feed,
            $this->base->connection->fetchOne('SELECT feed_uid FROM external_identity ORDER BY id DESC LIMIT 1'),
        );
    }

    public function testChangedImportThroughAnAliasAdvancesEveryBaselineAndPreservesDetails(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $key = new ExternalKey('event.foreign', 'shared', ['event_list', '100']);
        $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '1', $key);
        $changed = $this->items->apply(
            $this->base->owner,
            $this->source->id,
            '3',
            $this->item('Corrected source', $key, new ContentDetails('cancelled', 'de')),
        );
        self::assertSame(['2', '4'], [$changed->version, $changed->sourceVersion]);
        self::assertSame([2],
            array_map(
                'intval',
                $this->base->connection->fetchFirstColumn('SELECT DISTINCT last_target_version FROM external_identity'),
            ));
        self::assertSame(
            1,
            (int) $this->base->connection->fetchOne('SELECT COUNT(DISTINCT last_source_hash) FROM external_identity'),
        );
        $again = $this->items->apply(
            $this->base->owner,
            $this->source->id,
            '4',
            $this->item('Corrected source', details: new ContentDetails('cancelled', 'de')),
        );
        self::assertFalse($again->changed);
        $view = $this->base->publications->get(null, $first->id);
        self::assertNotNull($view);
        self::assertNotNull($view->details);
        self::assertSame('Corrected source', $view->title);
        self::assertSame('cancelled', $view->details->eventStatus);
        self::assertSame('de', $view->details->spokenLocale);
        self::assertSame('1', (string) $this->base->connection->fetchOne('SELECT version FROM time_rule'));
    }

    public function testEqualLabelsInDifferentScopesStayDistinctAndCannotRepointAnAlias(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $secondItem = new ImportPublication(
            'event', '501', new PublicationDraft(
                $this->base->publisher,
                'calendify.event',
                'en',
                'Another imported event',
                'other-import',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $second = $this->items->apply($this->base->owner, $this->source->id, '2', $secondItem);
        $a = new ExternalKey('event.foreign', 'shared', ['event_list', '100']);
        $b = new ExternalKey('event.foreign', 'shared', ['event_list', '102']);
        $this->aliases->bind($this->base->owner, $this->source->id, '3', $first->id, '1', $a);
        $this->aliases->bind($this->base->owner, $this->source->id, '4', $second->id, '1', $b);
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '5', $second->id, '1', $a),
            'import.alias_conflict');
        self::assertSame(
            2,
            (int) $this->base->connection->fetchOne('SELECT COUNT(DISTINCT publication_id) FROM external_identity'),
        );
        self::assertSame(4, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
    }

    private function denied(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected refusal: ' . $code);
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testAliasCannotAdoptLocalTargetsOrResetALocallyEditedBaseline(): void
    {
        $local = $this->base->event('local-event');
        $key = new ExternalKey('event', 'local-alias');
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '1', $local->id, '1', $key),
            'import.unmanaged_target');
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->update(
            $this->base->owner,
            $first->id,
            '1',
            EntryPatch::in('en')->withContentDetails(new ContentDetails('tentative', 'fr')),
        );
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '2', $key),
            'import.local_edit_conflict');
        self::assertSame(1, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
    }

    public function testAliasRequiresCurrentSourceAndItemAuthorityAndBothVersions(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $key = new ExternalKey('event', 'alias');
        $manager = $this->base->editor('OnlyManage', ['event.manage']);
        $importer = $this->base->editor('OnlyImport', ['content.import_file']);
        $this->denied(fn() => $this->aliases->bind($manager, $this->source->id, '2', $first->id, '1', $key),
            'access.denied');
        $this->denied(fn() => $this->aliases->bind($importer, $this->source->id, '2', $first->id, '1', $key),
            'access.denied');
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '1', $first->id, '1', $key),
            'write.precondition_failed');
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '2', $key),
            'write.precondition_failed');
        $this->base->connection->executeStatement(
            "UPDATE account SET security_version=security_version+1 WHERE username='Owner'",
        );
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '1', $key),
            'authentication.no_longer_valid');
    }

    public function testRetiredAliasAndDivergentBaselineFailWithoutChangingThePublication(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $key = new ExternalKey('event', 'alias');
        $this->aliases->bind($this->base->owner, $this->source->id, '2', $first->id, '1', $key);
        $this->base->connection->executeStatement(
            'UPDATE external_identity SET last_target_version=2 ORDER BY id DESC LIMIT 1',
        );
        $this->denied(
            fn() => $this->items->apply($this->base->owner, $this->source->id, '3', $this->item('Overwrite attempt')),
            'import.alias_baseline_conflict',
        );
        $this->base->connection->executeStatement(
            'UPDATE external_identity SET last_target_version=1,publication_id=NULL,retired_at=? ORDER BY id DESC LIMIT 1',
            ['2026-10-26 00:00:00'],
        );
        $this->denied(fn() => $this->aliases->bind($this->base->owner, $this->source->id, '3', $first->id, '1', $key),
            'import.retired_identity_requires_resolution');
        self::assertSame('Imported event', $this->base->publications->get(null, $first->id)?->title);
        self::assertSame('1', $this->base->version($first->id));
    }

    public function testLateSourceWriteFailureRollsBackAliasAndSourceRevision(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_alias_source_failure BEFORE UPDATE ON import_source FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic source revision failure'",
        );
        try {
            $this->aliases->bind(
                $this->base->owner,
                $this->source->id,
                '2',
                $first->id,
                '1',
                new ExternalKey('event', 'alias'),
            );
            self::fail('Late failure must restore the source and mapping.');
        } catch (DatabaseException) {
            self::assertSame(1, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
            self::assertSame('2', (string) $this->base->connection->fetchOne('SELECT version FROM import_source'));
            self::assertSame([], $this->logs->matching('import.alias_bind'));
        } finally {
            $this->base->connection->executeStatement('DROP TRIGGER invented_alias_source_failure');
        }
    }

    public function testAliasBoundIsEnforcedAndExistingBindingRemainsIdempotentAtCapacity(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $baseline = $this->base->connection->fetchAssociative(
            'SELECT publication_id,import_source_id,target_uuid,last_source_hash,last_target_version,feed_uid FROM external_identity',
        );
        self::assertIsArray($baseline);
        // Invented capacity fixture only; not a bulk alias throughput claim.
        for ($index = 1; $index < 1000; ++$index) {
            $key = new ExternalKey('event', 'fixture-alias-' . $index);
            $this->base->connection->insert(
                'external_identity',
                [
                    'public_uuid' => Identity::create()->bytes(),
                    'scope_hash' => $key->hash($this->source->id),
                    'source_tuple' => $key->document($this->source->id),
                ] + $baseline,
                [
                    'public_uuid' => ParameterType::BINARY,
                    'scope_hash' => ParameterType::BINARY,
                    'target_uuid' => ParameterType::BINARY,
                    'last_source_hash' => ParameterType::BINARY,
                ],
            );
        }
        $again = $this->aliases->bind(
            $this->base->owner,
            $this->source->id,
            '2',
            $first->id,
            '1',
            new ExternalKey('event', '500'),
        );
        self::assertFalse($again->changed);
        $this->denied(
            fn() => $this->aliases->bind(
                $this->base->owner,
                $this->source->id,
                '2',
                $first->id,
                '1',
                new ExternalKey('event', 'too-many'),
            ),
            'import.alias_limit',
        );
        self::assertSame(1000, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
        self::assertSame('2', (string) $this->base->connection->fetchOne('SELECT version FROM import_source'));
    }

    public function testConcurrentBindOfOneSourceRevisionCommitsOnlyOnce(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->item());
        $other = $this->base->editor('AliasRacer', ['content.import_file', 'event.manage']);
        $source = $this->source->id;
        $target = $first->id;
        $clock = $this->base->accounts->clock;
        $types = $this->base->types;
        $workers = [];
        foreach ([$this->base->owner, $other] as $index => $actor) {
            $id = 'alias-' . $index;
            $workers[] = static function () use ($actor, $source, $target, $clock, $types, $id): string {
                $connection = SyntheticDatabase::connect();
                try {
                    return InjectedServices::make(ImportAliases::class, [$connection, $clock, $types])->bind(
                        $actor,
                        $source,
                        '2',
                        $target,
                        '1',
                        new ExternalKey('event', $id),
                    )->sourceVersion;
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        }
        $this->base->connection->close();
        $results = ParallelWorkers::run($workers);
        sort($results);
        self::assertSame(['3', 'write.precondition_failed'], $results);
        $connection = SyntheticDatabase::connect();
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
        self::assertSame('1', (string) $connection->fetchOne('SELECT version FROM publication'));
        $connection->close();
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->logs);
        $this->source = InjectedServices::make(
            ImportSources::class,
            [$this->base->connection, $this->base->accounts->clock],
        )->register($this->base->owner, $this->base->publisher, 'source-with-aliases', 'synthetic.nodes:1');
        $this->aliases = InjectedServices::make(
            ImportAliases::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $this->items = InjectedServices::make(
            ImportItems::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
