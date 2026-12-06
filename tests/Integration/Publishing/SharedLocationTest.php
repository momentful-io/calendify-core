<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class SharedLocationTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    private CoreFactory $factory;

    public function testAtomicBulkCreationUsesSetBasedQueriesAndKeepsCreateOnlyConflicts(): void
    {
        $s = $this->scenario;
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording, operationLogger: $this->logs);
        try {
            $catalogue = (new CoreFactory($connection, $s->accounts->clock))->locations();
            $entries = [];
            for ($index = 0; $index < 20; ++$index) {
                $entries[(string) Identity::create()] = new LocationDetails('Invented bulk location ' . $index);
            }
            $created = $catalogue->createMany($s->owner, $s->publisher, $entries);
            self::assertSame(array_keys($entries), array_map(static fn($item): string => (string) $item->id, $created));
            self::assertSame(array_fill(0, 20, '1'), array_column($created, 'version'));
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO location ('),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT publisher_id FROM location WHERE public_uuid IN (',
                    ),
                ),
            );
            self::assertCount(20, $this->events('location.create'));
            $extra = (string) Identity::create();
            $this->refused(
                fn() => $catalogue->createMany(
                    $s->owner,
                    $s->publisher,
                    [$extra => new LocationDetails('Must roll back'), array_key_first($entries) => reset($entries)],
                ),
                'write.request_conflict',
            );
            self::assertSame(20, (int) $connection->fetchOne('SELECT COUNT(*) FROM location'));
            self::assertEquals(reset($entries), $catalogue->get($s->owner, $created[0]->id)->details);
            $reader = $s->editor('BulklocationReader', ['location.use']);
            $this->refused(
                fn() => $catalogue->createMany(
                    $reader,
                    $s->publisher,
                    [$extra => new LocationDetails('No create grant')],
                ),
                'access.denied',
            );
            self::assertSame(20, (int) $connection->fetchOne('SELECT COUNT(*) FROM location'));
        } finally {
            $connection->close();
        }
    }

    /** Read successful actual catalogue events, including concurrent worker commits.
     * @return list<array<string,string>>
     */
    private function events(string $action): array
    {
        return $this->logs->read(
            $this->scenario->accounts->clock->now(),
            limit: 1000,
            action: $action,
            result: 'success',
        )['items'];
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core refusal.');
        } catch (InvalidArgumentException|DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testPostalEqualityCandidateProjectionHasTheSameIdentitiesWithAnIndexedPlan(): void
    {
        $connection = $this->scenario->connection;
        $raw = "JSON_UNQUOTE(JSON_EXTRACT(address,'$.data.postalCode'))";
        $expression = "CASE WHEN country_code IS NULL OR JSON_TYPE(JSON_EXTRACT(address,'$.data.postalCode'))<>'STRING' OR OCTET_LENGTH($raw)=0 THEN NULL
            WHEN country_code='GB' THEN CASE WHEN OCTET_LENGTH($raw)=CHAR_LENGTH($raw) AND $raw NOT REGEXP '[^ -~]'
                THEN NULLIF(UPPER(REPLACE($raw,' ','')),'') ELSE NULL END ELSE $raw END";
        $connection->executeStatement(
            "CREATE TABLE synthetic_postal_candidate(id INT UNSIGNED NOT NULL PRIMARY KEY,
            country_code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,address JSON NOT NULL,
            postal_code_key_v1 VARBINARY(128) GENERATED ALWAYS AS ($expression) STORED,
            KEY ix_country(country_code,id),KEY ix_postal(country_code,postal_code_key_v1,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        );
        $connection->beginTransaction();
        for ($index = 0; $index < 2048; ++$index) {
            $connection->insert('synthetic_postal_candidate', [
                'id' => $index + 1,
                'country_code' => 'GB',
                'address' => json_encode(
                    ['data' => ['postalCode' => 'p ' . str_pad((string) $index, 4, '0', STR_PAD_LEFT)]],
                    JSON_THROW_ON_ERROR,
                ),
            ]);
        }
        $connection->commit();
        $queries = [
            'direct' => "SELECT id FROM synthetic_postal_candidate FORCE INDEX(ix_country) WHERE country_code=? AND CAST(($expression) AS BINARY)=? ORDER BY id",
            'generated' => 'SELECT id FROM synthetic_postal_candidate FORCE INDEX(ix_postal) WHERE country_code=? AND postal_code_key_v1=? ORDER BY id',
        ];
        $results = [];
        foreach ($queries as $kind => $sql) {
            $times = [];
            $beforeReads = $this->postalIndexReads();
            for ($sample = 0; $sample < 12; ++$sample) {
                $started = hrtime(true);
                self::assertSame(['1025'],
                    array_map(strval(...), $connection->fetchFirstColumn($sql, ['GB', 'P1024'])),
                );
                $times[] = (hrtime(true) - $started) / 1000000;
            }
            $indexReads = $this->postalIndexReads() - $beforeReads;
            sort($times);
            $plan = $connection->fetchAllAssociative('EXPLAIN ' . $sql, ['GB', 'P1024']);
            self::assertNotEmpty($plan);
            $results[$kind] = [
                'median_ms' => $times[6],
                'plan_key' => $plan[0]['key'],
                'plan_access' => $plan[0]['type'],
                'estimated_rows' => (int) $plan[0]['rows'],
                'handler_read_next' => $indexReads,
            ];
        }
        self::assertSame('ix_postal', $results['generated']['plan_key']);
        self::assertContains($results['generated']['plan_access'], ['ref', 'range', 'const']);
        self::assertLessThan($results['direct']['handler_read_next'], $results['generated']['handler_read_next']);
        file_put_contents('/tmp/calendify-postal-candidate.json', json_encode([
            'scope' => 'Pre-DDL equality/index experiment;2048 invented GB locations,12 warm key-query samples each. Not full DTO/HTTP/cold/capacity acceptance.',
            'rows' => 2048,
            'samples' => 12,
            'results' => $results,
            'generated_expression' => $connection->fetchOne(
                "SELECT GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='synthetic_postal_candidate' AND COLUMN_NAME='postal_code_key_v1'",
            ),
        ], JSON_THROW_ON_ERROR));
    }

    private function postalIndexReads(): int
    {
        $row = $this->scenario->connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Handler_read_next'");

        return (int) ($row['Value'] ?? throw new LogicException('synthetic.postal_counter_missing'));
    }

    public function testSharedCorrectionUsesOnlyMasterAuthorityAndPreservesPrivateReadRootAndTime(): void
    {
        $s = $this->scenario;
        $locations = $this->factory->locations();
        $place = $locations->create($s->owner, $s->publisher, new LocationDetails('Shared invented hall'));
        $api = $this->factory->resources();
        $public = $s->event();
        $private = $s->event('private-shared-place', visibility: 'private');
        foreach ([$public, $private] as $event) {
            $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withExistingLocation($place->id));
        }
        $before = $api->find($s->owner, $private->id);
        self::assertNotNull($before);
        $manager = $s->editor('SharedPlaceManager', ['location.manage']);
        self::assertNull($api->find($manager, $private->id));
        $changed = $locations->update(
            $manager,
            $place->id,
            '1',
            new LocationDetails('Corrected hall', postalCode: '00123', city: 'Corrected city'),
        );
        self::assertSame('2', $changed->version);
        self::assertEquals($changed, $api->find(null, $public->id)?->location);
        $after = $api->find($s->owner, $private->id);
        self::assertNotNull($after);
        self::assertEquals($changed, $after->location);
        self::assertSame($before->version, $after->version);
        self::assertSame($before->rules, $after->rules);
        self::assertNull($api->find($manager, $private->id));
        $this->refused(
            fn() => $api->entries->update($manager, $private->id, '2', EntryPatch::in('en')->withoutLocation()),
            'resource.not_found',
        );
        $this->refused(fn() => $locations->delete($manager, $place->id, '2'), 'location.in_use');
        $field = $s->editor('PlaceFieldOnly', ['event.manage', 'event.location.edit', 'location.use']);
        $this->refused(fn() => $locations->update($field, $place->id, '2', new LocationDetails('No master grant')),
            'access.denied');
        self::assertEquals($changed, $locations->update($manager, $place->id, '2', $changed->details));
        $this->refused(fn() => $locations->update($manager, $place->id, '1', $changed->details),
            'write.precondition_failed');
        self::assertCount(1, $this->events('location.update'));
        self::assertSame('2', $this->events('location.update')[0]['resourceVersion']);
    }

    public function testClientCreationIdentityRecoversWithoutDuplicatesOrChangingExistingLocation(): void
    {
        $s = $this->scenario;
        $locations = $this->factory->locations();
        $id = Identity::create();
        $details = new LocationDetails('Source room', city: 'Berlin', latitude: '1', longitude: '2');
        $created = $locations->create($s->owner, $s->publisher, $details, $id);
        self::assertSame((string) $id, (string) $created->id);
        $this->refused(fn() => $locations->create($s->owner, $s->publisher, $details, $id), 'write.request_conflict');
        self::assertEquals($created, $locations->get($s->owner, $id));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM location'));
        self::assertCount(1, $this->events('location.create'));
        $changed = $locations->update($s->owner, $id, $created->version, new LocationDetails('Local room correction'));
        $this->refused(fn() => $locations->create($s->owner, $s->publisher, $details, $id), 'write.request_conflict');
        self::assertEquals($changed, $locations->get($s->owner, $id));
        $reader = $s->editor('LocationCreateIdentityReader', ['location.use']);
        $this->refused(fn() => $locations->create($reader, $s->publisher, $details, $id), 'access.denied');
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Other room publisher');
        $foreign = $locations->create($s->owner, $other->id, new LocationDetails('Foreign private room'));
        $this->refused(fn() => $locations->create($s->owner, $s->publisher, $details, $foreign->id),
            'resource.not_found');
        self::assertEquals($foreign, $locations->get($s->owner, $foreign->id));
    }

    public function testKnownAddressPatchPreservesOpaqueExactNumbersAndUpdatesIndexedCity(): void
    {
        $s = $this->scenario;
        $locations = $this->factory->locations();
        $place = $locations->create($s->owner, $s->publisher, new LocationDetails('Opaque invented place'));
        $s->connection->executeStatement('UPDATE location SET address=? WHERE public_uuid=?', [
            '{"schema":"urn:calendify:payload:location-address:1","extension":{"large":18446744073709551615},"data":{"street":"Old street","postalCode":"00001","city":"Old city","region":"Old region","future":{"empty":[],"exact":18446744073709551615}}}',
            $place->id->bytes(),
        ], [ParameterType::STRING, ParameterType::BINARY]);
        $details = new LocationDetails(
            'Corrected place',
            '',
            '00123',
            'New indexed city',
            '',
            latitude: '51.1234567',
            longitude: '-1.7654321',
        );
        $updated = $locations->update($s->owner, $place->id, '1', $details);
        self::assertEquals($details, $updated->details);
        $row = $s->connection->fetchAssociative(
            "SELECT city,JSON_UNQUOTE(JSON_EXTRACT(address,'$.extension.large')) root_exact,
            JSON_UNQUOTE(JSON_EXTRACT(address,'$.data.future.exact')) data_exact,JSON_TYPE(JSON_EXTRACT(address,'$.data.future.empty')) empty_type
            FROM location WHERE public_uuid=?",
            [$place->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('New indexed city', $row['city']);
        self::assertSame('18446744073709551615', $row['root_exact']);
        self::assertSame('18446744073709551615', $row['data_exact']);
        self::assertSame('ARRAY', $row['empty_type']);
    }

    public function testUnknownOrInvalidStoredAddressCannotBeSilentlyRewrittenOrDeleted(): void
    {
        $s = $this->scenario;
        $locations = $this->factory->locations();
        $place = $locations->create($s->owner, $s->publisher, new LocationDetails('Unsupported invented place'));
        foreach (
            [
                '{"schema":"urn:example:future-place:9","data":{}}',
                '{"schema":"urn:calendify:payload:location-address:1","data":{"street":null}}',
                '{"schema":"urn:calendify:payload:location-address:1","data":{"city":4}}',
                json_encode(
                    [
                        'schema' => 'urn:calendify:payload:location-address:1',
                        'data' => ['street' => str_repeat('x', 256)],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ] as $payload
        ) {
            $s->connection->executeStatement(
                'UPDATE location SET address=? WHERE public_uuid=?',
                [$payload, $place->id->bytes()],
                [ParameterType::STRING, ParameterType::BINARY],
            );
            $before = $s->connection->fetchOne(
                'SELECT address FROM location WHERE public_uuid=?',
                [$place->id->bytes()],
                [ParameterType::BINARY],
            );
            $this->refused(fn() => $locations->editing($s->owner, $place->id), 'location.invalid_structure');
            $this->refused(fn() => $locations->update($s->owner, $place->id, '1', new LocationDetails('No downgrade')),
                'location.invalid_structure');
            $this->refused(fn() => $locations->delete($s->owner, $place->id, '1'), 'location.invalid_structure');
            self::assertSame(
                $before,
                $s->connection->fetchOne(
                    'SELECT address FROM location WHERE public_uuid=?',
                    [$place->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertSame(
                '1',
                (string) $s->connection->fetchOne(
                    'SELECT version FROM location WHERE public_uuid=?',
                    [$place->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
        }
    }

    public function testUndeclaredCascadingDependencyCannotBeEditedOrDeleted(): void
    {
        $s = $this->scenario;
        $locations = $this->factory->locations();
        $place = $locations->create($s->owner, $s->publisher, new LocationDetails('Dependent invented place'));
        $s->connection->executeStatement(
            'CREATE TABLE synthetic_location_dependency (id BIGINT UNSIGNED PRIMARY KEY, location_id BIGINT UNSIGNED NOT NULL, FOREIGN KEY(location_id) REFERENCES location(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $s->connection->executeStatement(
            'INSERT INTO synthetic_location_dependency SELECT 1,id FROM location WHERE public_uuid=?',
            [$place->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->refused(fn() => $locations->editing($s->owner, $place->id), 'location.references_require_resolution');
        $this->refused(fn() => $locations->update($s->owner, $place->id, '1', new LocationDetails('No hidden update')),
            'location.references_require_resolution');
        $this->refused(fn() => $locations->delete($s->owner, $place->id, '1'),
            'location.references_require_resolution',
        );
        self::assertEquals($place, $locations->get($s->owner, $place->id));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM synthetic_location_dependency'));
    }

    public function testCorruptStoredCrossPublisherReferenceRefusesPublicationHydration(): void
    {
        $s = $this->scenario;
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Separate synthetic place publisher');
        $place = $this->factory
            ->locations()->create($s->owner, $other->id, new LocationDetails('Foreign invented place'));
        $event = $s->event();
        $s->connection->executeStatement(
            'UPDATE content SET location_id=(SELECT id FROM location WHERE public_uuid=?) WHERE id=(SELECT id FROM publication WHERE public_uuid=?)',
            [$place->id->bytes(), $event->id->bytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $this->refused(fn() => $this->factory->resources()->find(null, $event->id), 'location.invalid_structure');
        self::assertSame('1', $s->version($event->id));
        self::assertEquals($place, $this->factory->locations()->get($s->owner, $place->id));
    }

    public function testConcurrentSharedCorrectionHasOneWinnerAndRetainsRootReference(): void
    {
        $s = $this->scenario;
        $place = $this->factory
            ->locations()->create($s->owner, $s->publisher, new LocationDetails('Concurrent invented place'));
        $event = $s->event();
        $this->factory->resources()->entries->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withExistingLocation($place->id),
        );
        $actor = $s->owner;
        $clock = $s->accounts->clock;
        $logger = $this->logs;
        $s->connection->close();
        $worker = static function (string $name) use ($actor, $place, $clock, $logger): Closure {
            return static function () use ($actor, $place, $clock, $name, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    (new CoreFactory($connection, $clock))
                        ->locations()->update($actor, $place->id, '1', new LocationDetails($name));

                    return 'success';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        };
        $results = ParallelWorkers::run([$worker('First correction'), $worker('Second correction')]);
        sort($results);
        self::assertSame(['success', 'write.precondition_failed'], $results);
        $current = $this->factory->locations()->get($actor, $place->id);
        self::assertSame('2', $current->version);
        $view = $this->factory->resources()->find(null, $event->id);
        self::assertNotNull($view);
        self::assertSame('2', $view->version);
        self::assertEquals($current, $view->location);
        self::assertCount(1, $this->events('location.update'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logDirectory = sys_get_temp_dir() . '/calendify-catalogue-events-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        $this->logs = new JsonFileLogger($this->logDirectory);
        $this->scenario = new PublicationScenario($this->logs);
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->executeStatement('DROP TABLE IF EXISTS synthetic_location_dependency');
            $this->scenario->connection->executeStatement('DROP TABLE IF EXISTS synthetic_postal_candidate');
            $this->scenario->connection->close();
        }
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->logDirectory);
        }
    }
}
