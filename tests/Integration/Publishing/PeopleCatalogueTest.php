<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\PeopleApiInterface;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\Persistence\ErasurePublisherQueries;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PeopleCatalogueTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    private CoreFactory $factory;
    private PeopleApiInterface $people;

    /** @return iterable<string,array{string}> */
    public static function catalogueKinds(): iterable
    {
        yield 'people' => ['people'];
        yield 'locations' => ['locations'];
    }

    public function testAtomicBulkCreationUsesSetBasedQueriesAndKeepsCreateOnlyConflicts(): void
    {
        $s = $this->scenario;
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording, operationLogger: $this->logs);
        try {
            $catalogue = (new CoreFactory($connection, $s->accounts->clock))->people();
            $entries = [];
            for ($index = 0; $index < 20; ++$index) {
                $entries[(string) Identity::create()] = new PersonDetails('Invented bulk person ' . $index);
            }
            $created = $catalogue->createMany($s->owner, $s->publisher, $entries);
            self::assertSame(array_keys($entries), array_map(static fn($item): string => (string) $item->id, $created));
            self::assertSame(array_fill(0, 20, '1'), array_column($created, 'version'));
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO person ('),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT publisher_id FROM person WHERE public_uuid IN (',
                    ),
                ),
            );
            self::assertCount(20, $this->events('person.create'));
            $extra = (string) Identity::create();
            $this->denied(
                fn() => $catalogue->createMany(
                    $s->owner,
                    $s->publisher,
                    [$extra => new PersonDetails('Must roll back'), array_key_first($entries) => reset($entries)],
                ),
                'write.request_conflict',
            );
            self::assertSame(20, (int) $connection->fetchOne('SELECT COUNT(*) FROM person'));
            self::assertEquals(reset($entries), $catalogue->get($s->owner, $created[0]->id)->details);
            $reader = $s->editor('BulkpersonReader', ['person.use']);
            $this->denied(
                fn() => $catalogue->createMany($reader, $s->publisher, [$extra => new PersonDetails('No create grant')],
                ),
                'access.denied',
            );
            self::assertSame(20, (int) $connection->fetchOne('SELECT COUNT(*) FROM person'));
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

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testBoundedCatalogueSeparatesUseManagePublicationAndPublisherScopes(): void
    {
        $s = $this->scenario;
        $created = [];
        foreach (['One', 'Two', 'Three'] as $label) {
            $created[] = $this->people->create($s->owner, $s->publisher, new PersonDetails('Invented ' . $label));
        }
        $reader = $s->editor('PeopleReader', ['person.use']);
        $page = $this->people->catalogue($reader, $s->publisher, limit: 2);
        self::assertCount(2, $page->items);
        self::assertFalse($page->canManage);
        self::assertNotNull($page->nextAfter);
        $rest = $this->people->catalogue($reader, $s->publisher, $page->nextAfter, 2);
        self::assertCount(1, $rest->items);
        self::assertNull($rest->nextAfter);
        self::assertEquals(array_map(static fn($person): Identity => $person->id, $created),
            array_map(static fn($person): Identity => $person->id, [...$page->items, ...$rest->items]));
        self::assertEquals($created[0], $this->people->get($reader, $created[0]->id));
        $this->denied(fn() => $this->people->editing($reader, $created[0]->id), 'access.denied');
        $this->denied(fn() => $this->people->create($reader, $s->publisher, new PersonDetails('No write')),
            'access.denied');
        $blind = $s->editor('PublicationOnly', ['publication.read_private', 'event.manage']);
        $this->denied(fn() => $this->people->get($blind, $created[0]->id), 'access.denied');
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Other invented publisher');
        $this->people->create($s->owner, $other->id, new PersonDetails('Other private person'));
        self::assertCount(3, $this->people->catalogue($s->owner, $s->publisher)->items);
        $this->denied(fn() => $this->people->catalogue($reader, $other->id), 'access.denied');
    }

    public function testClientCreationIdentityRecoversWithoutDuplicatesOrOverwritingCurrentPerson(): void
    {
        $s = $this->scenario;
        $id = Identity::create();
        $details = new PersonDetails('Source speaker', 'Private invented biography');
        $created = $this->people->create($s->owner, $s->publisher, $details, $id);
        self::assertSame((string) $id, (string) $created->id);
        $this->denied(fn() => $this->people->create($s->owner, $s->publisher, $details, $id), 'write.request_conflict');
        self::assertEquals($created, $this->people->get($s->owner, $id));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM person'));
        self::assertCount(1, $this->events('person.create'));
        $changed = $this->people->update($s->owner, $id, $created->version, new PersonDetails('Local correction'));
        $this->denied(fn() => $this->people->create($s->owner, $s->publisher, $details, $id), 'write.request_conflict');
        self::assertEquals($changed, $this->people->get($s->owner, $id));
        $reader = $s->editor('CreateIdentityReader', ['person.use']);
        $this->denied(fn() => $this->people->create($reader, $s->publisher, $details, $id), 'access.denied');
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Other catalogue publisher');
        $foreign = $this->people->create($s->owner, $other->id, new PersonDetails('Foreign private speaker'));
        $this->denied(fn() => $this->people->create($s->owner, $s->publisher, $details, $foreign->id),
            'resource.not_found');
        self::assertEquals($foreign, $this->people->get($s->owner, $foreign->id));
    }

    #[DataProvider('catalogueKinds')]
    public function testConcurrentCatalogueCreationWithOneIdentityCommitsOnce(string $kind): void
    {
        $s = $this->scenario;
        $other = $s->editor('ConcurrentCatalogueCreator', ['person.manage', 'location.manage']);
        $id = Identity::create();
        $publisher = $s->publisher;
        $clock = $s->accounts->clock;
        $logger = $this->logs;
        $workers = [];
        foreach ([$s->owner, $other] as $actor) {
            $workers[] = static function () use ($actor, $publisher, $id, $clock, $kind, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    $factory = new CoreFactory($connection, $clock);
                    $result = 'people' === $kind
                        ? $factory
                            ->people()->create($actor, $publisher, new PersonDetails('Concurrent source person'), $id)
                        : $factory
                            ->locations()->create(
                                $actor,
                                $publisher,
                                new LocationDetails('Concurrent source room'),
                                $id,
                            );

                    return (string) $result->id;
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        }
        $s->connection->close();
        $results = ParallelWorkers::run($workers);
        sort($results);
        $expected = [(string) $id, 'write.request_conflict'];
        sort($expected);
        self::assertSame($expected, $results);
        $table = 'people' === $kind ? 'person' : 'location';
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
        self::assertCount(1, $this->events($table . '.create'));
    }

    public function testConditionalNoopUpdateDeleteAndCurrentRevocationHaveAtomicAudit(): void
    {
        $s = $this->scenario;
        $manager = $s->editor('PeopleManager', ['person.manage']);
        $person = $this->people->create(
            $manager,
            $s->publisher,
            new PersonDetails('Private invented author', 'Invented private biography'),
        );
        self::assertEquals($person, $this->people->editing($manager, $person->id));
        self::assertTrue($this->people->catalogue($manager, $s->publisher)->canManage);
        $same = $this->people->update($manager, $person->id, $person->version, $person->details);
        self::assertSame($person->version, $same->version);
        self::assertSame([], $this->events('person.update'));
        $changed = $this->people->update(
            $manager,
            $person->id,
            $person->version,
            new PersonDetails('Corrected author'),
        );
        self::assertNotSame($person->version, $changed->version);
        self::assertSame($changed->version, $this->events('person.update')[0]['resourceVersion']);
        $this->denied(fn() => $this->people->delete($manager, $person->id, $person->version),
            'write.precondition_failed');
        $events = $this->events('person.update');
        self::assertCount(1, $events);
        self::assertArrayNotHasKey('reasonCode', $events[0]);
        self::assertArrayNotHasKey('moderationReason', $events[0]);
        $assignment = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM role_assignment WHERE account_id=?',
                [$s->accounts->internal($manager)],
            ),
        );
        $this->factory->roleAssignments()->revoke($s->admin, $assignment);
        $this->denied(fn() => $this->people->get($manager, $person->id), 'authentication.no_longer_valid');
        $fresh = $s->accounts->login->password('PeopleManager', TestAccounts::PASSWORD, $s->accounts->address);
        $this->denied(fn() => $this->people->get($fresh, $person->id), 'access.denied');
        $this->people->delete($s->owner, $person->id, $changed->version);
        $this->denied(fn() => $this->people->get($s->owner, $person->id), 'resource.not_found');
    }

    public function testKnownFieldPatchPreservesOpaqueExactNumbersAndOptionalEmptyWhileFutureSelectorRefuses(): void
    {
        $s = $this->scenario;
        $person = $this->people->create(
            $s->owner,
            $s->publisher,
            new PersonDetails(
                'Invented original',
                'Old biography',
                'https://example.invalid/old',
                ['de' => 'Alter Name'],
            ),
        );
        $s->connection->executeStatement('UPDATE person SET details=? WHERE public_uuid=?', [
            '{"schema":"urn:calendify:payload:person-details:1","data":{"biography":"Old biography","website":"https://example.invalid/old","labels":{"de":"Alter Name"},"extensions":{"example.future":{"schema":"urn:example:future:9","data":{"large":18446744073709551615,"empty":[]}}}}}',
            $person->id->bytes(),
        ], [ParameterType::STRING, ParameterType::BINARY]);
        $changed = $this->people->update(
            $s->owner,
            $person->id,
            $person->version,
            new PersonDetails('Invented correction', '', null, ['fr' => '']),
        );
        self::assertSame('', $changed->details->biography);
        self::assertNull($changed->details->website);
        self::assertSame(['fr' => ''], $changed->details->labels);
        $row = $s->connection->fetchAssociative(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(details,'$.data.extensions.\"example.future\".data.large')) exact_large,JSON_CONTAINS_PATH(details,'one','$.data.website') has_website,JSON_TYPE(JSON_EXTRACT(details,'$.data.extensions.\"example.future\".data.empty')) empty_type FROM person WHERE public_uuid=?",
            [$person->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('18446744073709551615', $row['exact_large']);
        self::assertSame(0, (int) $row['has_website']);
        self::assertSame('ARRAY', $row['empty_type']);
        $future = '{"schema":"urn:example:future-person:2","data":{"private":"invented"}}';
        $s->connection->executeStatement(
            'UPDATE person SET details=? WHERE public_uuid=?',
            [$future, $person->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $storedFuture = $s->connection->fetchOne(
            'SELECT details FROM person WHERE public_uuid=?',
            [$person->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->denied(
            fn() => $this->people->update($s->owner, $person->id, $changed->version, new PersonDetails('No downgrade')),
            'person.unsupported_schema',
        );
        $this->denied(fn() => $this->people->delete($s->owner, $person->id, $changed->version),
            'person.unsupported_schema');
        self::assertSame(
            $storedFuture,
            $s->connection->fetchOne(
                'SELECT details FROM person WHERE public_uuid=?',
                [$person->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testUndeclaredCascadingDependentCannotBeSilentlyEditedOrDeleted(): void
    {
        $s = $this->scenario;
        $person = $this->people->create($s->owner, $s->publisher, new PersonDetails('Dependent invented person'));
        $s->connection->executeStatement(
            'CREATE TABLE synthetic_person_dependency (id BIGINT UNSIGNED PRIMARY KEY, person_id BIGINT UNSIGNED NOT NULL, FOREIGN KEY(person_id) REFERENCES person(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $this->denied(fn() => $this->people->editing($s->owner, $person->id), 'person.references_require_resolution');
        $this->denied(
            fn() => $this->people->update(
                $s->owner,
                $person->id,
                $person->version,
                new PersonDetails('No hidden dependent update'),
            ),
            'person.references_require_resolution',
        );
        $this->denied(fn() => $this->people->delete($s->owner, $person->id, $person->version),
            'person.references_require_resolution');
        self::assertEquals($person, $this->people->get($s->owner, $person->id));
    }

    public function testUnusedPeopleSupportWholePublisherErasure(): void
    {
        $s = $this->scenario;
        $queries = InjectedServices::make(ErasurePublisherQueries::class, [$s->connection]);
        $publisher = (string) $s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->beginTransaction();
        try {
            $queries->resource($s->publisher);
            self::assertTrue($queries->supported($publisher));
        } finally {
            $s->connection->commit();
        }
        $person = $this->people->create($s->owner, $s->publisher, new PersonDetails('Must not disappear as empty'));
        $s->connection->beginTransaction();
        try {
            $queries->resource($s->publisher);
            // Accepted whole-publisher erasure includes its unused masters.
            self::assertTrue($queries->supported($publisher));
        } finally {
            $s->connection->commit();
        }
        $this->people->delete($s->owner, $person->id, $person->version);
        self::assertCount(0, $this->people->catalogue($s->owner, $s->publisher)->items);
    }

    public function testPublicProfileRequiresCurrentReadableUseAndPagesOnlyAdmittedEntries(): void
    {
        $s = $this->scenario;
        $details = new PersonDetails(
            'Invented public speaker', 'Invented biography', 'https://example.invalid/speaker',
        );
        $person = $this->people->create($s->owner, $s->publisher, $details);
        $unused = $this->people->create($s->owner, $s->publisher, new PersonDetails('Unused private master'));
        $this->denied(fn() => $this->people->profile(null, $person->id), 'resource.not_found');
        $this->denied(fn() => $this->people->profile($s->owner, $unused->id), 'resource.not_found');
        $this->denied(fn() => $this->people->profile(null, Identity::create()), 'resource.not_found');
        $entries = $this->factory->resources()->entries;
        $public = [];
        foreach (['person-first', 'person-second', 'person-third'] as $slug) {
            $event = $s->event($slug);
            $entries->update(
                $s->owner,
                $event->id,
                $event->version,
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
            );
            $public[] = (string) $event->id;
        }
        $private = $s->event('person-private', 'private');
        $entries->update(
            $s->owner,
            $private->id,
            $private->version,
            EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
        );
        self::assertNull($this->factory->resources()->accounts->profile(null, $s->publisher));
        sort($public, SORT_STRING);
        $seen = [];
        $after = null;
        do {
            $page = $this->people->profile(null, $person->id, $after, 1, 'de-DE');
            self::assertEquals($details, $page->details);
            self::assertCount(1, $page->entries);
            self::assertSame('Invented event', $page->entries[0]->title);
            self::assertSame('en', $page->entries[0]->titleLocale);
            $seen[] = (string) $page->entries[0]->id;
            $after = $page->nextAfter;
        } while (null !== $after);
        self::assertSame($public, $seen);
        self::assertCount(4, $this->people->profile($s->owner, $person->id)->entries);
        self::assertSame([], $this->people->profile(null, $person->id, Identity::fromString(end($public)))->entries);
        $viewer = $s->editor('PersonProfileViewer', ['publication.read_private']);
        self::assertCount(4, $this->people->profile($viewer, $person->id)->entries);
        $this->denied(fn() => $this->people->get($viewer, $person->id), 'access.denied');
        self::assertArrayNotHasKey('publisher', get_object_vars($page));
        self::assertArrayNotHasKey('version', get_object_vars($page));
    }

    public function testPublicProfileRechecksRemovalAndCurrentPrivateAuthority(): void
    {
        $s = $this->scenario;
        $person = $this->people->create($s->owner, $s->publisher, new PersonDetails('Private-only speaker'));
        $event = $s->event('private-person-use', 'private');
        $entries = $this->factory->resources()->entries;
        $entries->update(
            $s->owner,
            $event->id,
            $event->version,
            EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
        );
        $this->denied(fn() => $this->people->profile(null, $person->id), 'resource.not_found');
        $viewer = $s->editor('PrivatePersonReader', ['publication.read_private']);
        self::assertCount(1, $this->people->profile($viewer, $person->id)->entries);
        $assignment = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM role_assignment WHERE account_id=?',
                [$s->accounts->internal($viewer)],
            ),
        );
        $this->factory->roleAssignments()->revoke($s->admin, $assignment);
        $this->denied(fn() => $this->people->profile($viewer, $person->id), 'authentication.no_longer_valid');
        $current = $s->accounts->login->password('PrivatePersonReader', TestAccounts::PASSWORD, $s->accounts->address);
        $this->denied(fn() => $this->people->profile($current, $person->id), 'resource.not_found');
        $entries->update($s->owner, $event->id, '2', EntryPatch::in('en')->withPeople(new PeopleSelection()));
        $this->denied(fn() => $this->people->profile($s->owner, $person->id, $event->id), 'resource.not_found');
        $entries->update(
            $s->owner,
            $event->id,
            '3',
            EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
        );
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
        $this->people = $this->factory->people();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->executeStatement('DROP TABLE IF EXISTS synthetic_person_dependency');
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
