<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\ParticipantContentType;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicationPeopleTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    private CoreFactory $factory;

    /** @return iterable<string,array{bool}> */
    public static function replacementKinds(): iterable
    {
        yield 'same selection' => [false];
        yield 'clear selection' => [true];
    }

    public function testOrderedSharedPeopleArePublicEditorialDataWithAtomicCasAuditAndUnchangedTimeIdentity(): void
    {
        $s = $this->scenario;
        $people = $this->factory->people();
        $one = $people->create($s->owner, $s->publisher, new PersonDetails('Invented first', '', labels: ['de' => '']));
        $two = $people->create($s->owner, $s->publisher, new PersonDetails('Invented second', 'Synthetic biography'));
        $event = $s->event();
        $api = $this->factory->resources()->entries;
        $before = $api->get(null, $event->id);
        self::assertNotNull($before);
        $write = $api->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withPeople(
                new PeopleSelection([new PersonAssignment($two->id), new PersonAssignment($one->id)]),
            ),
        );
        self::assertSame('2', $write->version);
        $after = $api->get(null, $event->id);
        self::assertNotNull($after);
        self::assertSame([0, 1], array_column($after->people, 'position'));
        self::assertEquals([$two, $one], array_column($after->people, 'person'));
        self::assertSame(['speaker', 'speaker'], array_column($after->people, 'role'));
        self::assertSame($before->rules, $after->rules);
        self::assertSame($before->payload, $after->payload);
        $this->refused(
            fn() => $api->update($s->owner, $event->id, '1', EntryPatch::in('en')->withPeople(new PeopleSelection())),
            'write.precondition_failed',
        );
        self::assertCount(1, $this->events('publication.update'));
        $second = $s->event('second-person-event');
        $api->update(
            $s->owner,
            $second->id,
            '1',
            EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($one->id)])),
        );
        $api->update(
            $s->owner,
            $event->id,
            '2',
            EntryPatch::in('en')->withPeople(
                new PeopleSelection([new PersonAssignment($one->id), new PersonAssignment($two->id)]),
            ),
        );
        self::assertEquals([$one, $two], array_column($api->get(null, $event->id)->people ?? [], 'person'));
        self::assertEquals([$one], array_column($api->get(null, $second->id)->people ?? [], 'person'));
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core refusal.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    /** Read actual aggregate/denial events, including concurrent workers.
     * @return list<array<string,string>>
     */
    private function events(string $action, string $result = 'success'): array
    {
        return $this->logs->read(
            $this->scenario->accounts->clock->now(),
            limit: 1000,
            action: $action,
            result: $result,
        )['items'];
    }

    public function testCurrentManageFieldUseAndPrivateReadAreIndependent(): void
    {
        $s = $this->scenario;
        $people = $this->factory->people();
        $person = $people->create($s->owner, $s->publisher, new PersonDetails('Invented catalogue person'));
        $event = $s->event(visibility: 'private');
        $api = $this->factory->resources()->entries;
        $selection = new PeopleSelection([new PersonAssignment($person->id)]);
        foreach (
            [
                ['event.manage', 'person.use'],
                ['event.people.edit', 'person.use'],
                ['event.manage', 'event.people.edit', 'person.manage'],
            ] as $index => $actions
        ) {
            $editor = $s->editor('MissingPeopleGrant' . $index, $actions);
            $this->refused(fn() => $api->update($editor, $event->id, '1', EntryPatch::in('en')->withPeople($selection)),
                1 === $index ? 'resource.not_found' : 'access.denied');
            $this->refused(fn() => $people->forPublication($editor, $event->id),
                1 === $index ? 'resource.not_found' : 'access.denied');
            if (\in_array('event.manage', $actions, true)) {
                self::assertFalse($this->factory->resources()->editorial->item($editor, $event->id)->canEditPeople);
            }
        }
        $blind = $s->editor('BlindPeopleEditor', ['event.manage', 'event.people.edit', 'person.use']);
        self::assertNull($api->get($blind, $event->id));
        self::assertEquals([$person], $people->forPublication($blind, $event->id)->items);
        self::assertSame(['speaker'], $people->forPublication($blind, $event->id)->roles);
        self::assertFalse($this->factory->resources()->editorial->item($blind, $event->id)->canEditPeople);
        self::assertNull($this->factory->resources()->editorial->item($blind, $event->id)->preview);
        self::assertSame(
            '2',
            $api->update($blind, $event->id, '1', EntryPatch::in('en')->withPeople($selection))->version,
        );
        self::assertNull($api->get($blind, $event->id));
        self::assertNull($api->get(null, $event->id));
        self::assertEquals([$person], array_column($api->get($s->owner, $event->id)->people ?? [], 'person'));
        $clearOnly = $s->editor('ClearPeopleEditor', ['event.manage', 'event.people.edit']);
        self::assertSame(
            '3',
            $api->update($clearOnly, $event->id, '2', EntryPatch::in('en')->withPeople(new PeopleSelection()))->version,
        );
        self::assertSame([], $api->get($s->owner, $event->id)?->people);
        $assignment = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM role_assignment WHERE account_id=?',
                [$s->accounts->internal($blind)],
            ),
        );
        $this->factory->roleAssignments()->revoke($s->admin, $assignment);
        $this->refused(fn() => $api->update($blind, $event->id, '3', EntryPatch::in('en')->withPeople($selection)),
            'authentication.no_longer_valid');
        $fresh = $s->accounts->login->password('BlindPeopleEditor', TestAccounts::PASSWORD, $s->accounts->address);
        $this->refused(fn() => $people->forPublication($fresh, $event->id), 'resource.not_found');
    }

    public function testCrossPublisherMissingUnsupportedAndUnknownDocumentSelectionsRollBack(): void
    {
        $s = $this->scenario;
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Other synthetic people space');
        $foreign = $this->factory
            ->people()->create($s->owner, $other->id, new PersonDetails('Foreign invented person'));
        $local = $this->factory->people()->create($s->owner, $s->publisher, new PersonDetails('Local invented person'));
        $event = $s->event();
        $api = $this->factory->resources()->entries;
        $this->refused(
            fn() => $api->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($foreign->id)])),
            ),
            'resource.not_found',
        );
        $this->refused(
            fn() => $api->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment(Identity::create())])),
            ),
            'resource.not_found',
        );
        $this->refused(
            fn() => $api->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($local->id, 'example.host')]),
                ),
            ),
            'person.role_not_supported',
        );
        $s->connection->executeStatement(
            'UPDATE person SET details=? WHERE public_uuid=?',
            ['{"schema":"urn:example:future-person:9","data":{}}', $local->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->refused(
            fn() => $api->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($local->id)])),
            ),
            'person.unsupported_schema',
        );
        self::assertSame('1', $s->version($event->id));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM content_person'));
        self::assertCount(0, $this->events('publication.update'));
        $calendar = $s->calendar();
        self::assertNotNull($this->factory->resources()->collections->get($s->owner, $calendar->id));
        $this->refused(
            fn() => $api->update(
                $s->owner,
                $calendar->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection()),
            ),
            'resource.not_found',
        );
        self::assertSame('1', $s->version($calendar->id));
    }

    public function testUsedMasterGuardsAndRealContentDeletionPreserveOtherReferencesAndCatalogueIdentity(): void
    {
        $s = $this->scenario;
        $people = $this->factory->people();
        $person = $people->create($s->owner, $s->publisher, new PersonDetails('Shared invented author'));
        $api = $this->factory->resources()->entries;
        $first = $s->event();
        $second = $s->event('second-shared-person');
        foreach ([$first, $second] as $event) {
            $api->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
            );
        }
        self::assertEquals($person, $people->editing($s->owner, $person->id));
        $changed = $people->update($s->owner, $person->id, '1', new PersonDetails('Corrected shared author'));
        self::assertSame('2', $changed->version);
        self::assertEquals([$changed], array_column($api->get(null, $first->id)->people ?? [], 'person'));
        self::assertEquals([$changed], array_column($api->get(null, $second->id)->people ?? [], 'person'));
        $this->refused(fn() => $people->delete($s->owner, $person->id, '1'), 'write.precondition_failed');
        $this->refused(fn() => $people->delete($s->owner, $person->id, '2'), 'person.in_use');
        $api->deleteOne($s->owner, $first->id, '2');
        self::assertEquals([$changed], array_column($api->get(null, $second->id)->people ?? [], 'person'));
        self::assertEquals($changed, $people->get($s->owner, $person->id));
        $this->refused(fn() => $people->delete($s->owner, $person->id, '2'), 'person.in_use');
        $api->update($s->owner, $second->id, '2', EntryPatch::in('en')->withPeople(new PeopleSelection()));
        self::assertSame('3', $people->update($s->owner, $person->id, '2', new PersonDetails('Now unused'))->version);
        $people->delete($s->owner, $person->id, '3');
        self::assertCount(0, $people->catalogue($s->owner, $s->publisher)->items);
    }

    public function testDeclaredExtensionRolesAndEffectiveValidationRemainAtomicAcrossCreateAndLaterEdits(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory(
            $s->connection,
            $s->accounts->clock,
            [new EventType(), new CalendarType(), new ParticipantContentType()],
        );
        $person = $factory->people()->create($s->owner, $s->publisher, new PersonDetails('Panel person'));
        $editor = $s->editor(
            'PanelEditor',
            ['event.create', 'event.manage', 'event.publish', 'example.people.edit', 'person.use'],
        );
        $api = $factory->resources()->entries;
        $selection = new PeopleSelection(
            [new PersonAssignment($person->id, 'example.host'), new PersonAssignment($person->id)],
        );
        $draft = new PublicationDraft(
            $s->publisher,
            'example.panel',
            'en',
            'Panel title',
            'panel-title',
            '{"schema":"urn:example:panel:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01'),
            people: $selection,
        );
        $created = $api->create($editor, $draft);
        self::assertSame('1', $created->version);
        self::assertSame(['example.host', 'speaker'],
            array_column($api->get(null, $created->id)->people ?? [], 'role'),
        );
        self::assertSame(
            '2',
            $api->update($editor, $created->id, '1', EntryPatch::in('en')->withTitle('Panel renamed'))->version,
        );
        $this->refused(
            fn() => $api->update($editor, $created->id, '2', EntryPatch::in('en')->withPeople(new PeopleSelection())),
            'publication.type_invalid',
        );
        self::assertSame('2', $s->version($created->id));
        self::assertCount(2, $api->get(null, $created->id)->people ?? []);
        $writes = $this->events('publication.update');
        self::assertCount(1, $writes);
        self::assertSame('2', $writes[0]['resourceVersion']);
        $before = (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication');
        $this->refused(
            fn() => $api->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'No foreign person',
                    'no-foreign-person',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    time: FixedTimeDefinition::date('2026-11-01'),
                    people: new PeopleSelection([new PersonAssignment(Identity::create())]),
                ),
            ),
            'resource.not_found',
        );
        self::assertSame($before, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testConcurrentReplacementHasOneCompleteWinnerAndOneCurrentVersionRefusal(): void
    {
        $s = $this->scenario;
        $one = $this->factory->people()->create($s->owner, $s->publisher, new PersonDetails('Race one'));
        $two = $this->factory->people()->create($s->owner, $s->publisher, new PersonDetails('Race two'));
        $event = $s->event();
        $actor = $s->owner;
        $clock = $s->accounts->clock;
        $logger = $this->logs;
        $s->connection->close();
        $work = static function (PeopleSelection $selection) use ($actor, $event, $clock, $logger): Closure {
            return static function () use ($actor, $event, $clock, $selection, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    (new CoreFactory($connection, $clock))->resources()->entries->update(
                        $actor,
                        $event->id,
                        '1',
                        EntryPatch::in('en')->withPeople($selection),
                    );

                    return 'success';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        };
        $results = ParallelWorkers::run(
            [
                $work(new PeopleSelection([new PersonAssignment($one->id), new PersonAssignment($two->id)])),
                $work(new PeopleSelection([new PersonAssignment($two->id), new PersonAssignment($one->id)])),
            ],
        );
        sort($results);
        self::assertSame(['success', 'write.precondition_failed'], $results);
        $view = $this->factory->resources()->find(null, $event->id);
        self::assertNotNull($view);
        self::assertSame('2', $view->version);
        self::assertCount(2, $view->people);
        self::assertSame([0, 1], array_column($view->people, 'position'));
        self::assertCount(1, $this->events('publication.update'));
    }

    public function testSharedMasterAuthorityIsIndependentOfPublicationManagementUseAndPrivateRead(): void
    {
        $s = $this->scenario;
        $people = $this->factory->people();
        $person = $people->create($s->owner, $s->publisher, new PersonDetails('Shared private/public speaker'));
        $private = $s->event(visibility: 'private');
        $public = $s->event('shared-public-author');
        $api = $this->factory->resources()->entries;
        foreach ([$private, $public] as $event) {
            $api->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
            );
        }
        $before = $api->get($s->owner, $private->id);
        self::assertNotNull($before);
        $manager = $s->editor('OnlyPersonManager', ['person.manage']);
        self::assertEquals($person, $people->editing($manager, $person->id));
        $changed = $people->update(
            $manager,
            $person->id,
            '1',
            new PersonDetails('Corrected independently', 'Current biography', labels: ['de' => '']),
        );
        self::assertSame('2', $changed->version);
        $after = $api->get($s->owner, $private->id);
        self::assertNotNull($after);
        self::assertEquals([$changed], array_column($after->people, 'person'));
        self::assertEquals([$changed], array_column($api->get(null, $public->id)->people ?? [], 'person'));
        self::assertSame($before->version, $after->version);
        self::assertSame($before->rules, $after->rules);
        self::assertNull($api->get($manager, $private->id));
        $this->refused(
            fn() => $api->update($manager, $private->id, '2', EntryPatch::in('en')->withPeople(new PeopleSelection())),
            'resource.not_found',
        );
        $this->refused(fn() => $people->delete($manager, $person->id, '2'), 'person.in_use');
        $editor = $s->editor('OnlyPeopleFieldEditor', ['event.manage', 'event.people.edit', 'person.use']);
        $this->refused(fn() => $people->update($editor, $person->id, '1', new PersonDetails('No master authority')),
            'access.denied');
        self::assertSame('2', $this->events('person.update')[0]['resourceVersion']);
    }

    public function testConcurrentSharedMasterCorrectionUsesItsOwnVersionAndRetainsReferences(): void
    {
        $s = $this->scenario;
        $person = $this->factory
            ->people()->create($s->owner, $s->publisher, new PersonDetails('Concurrent shared author'));
        $event = $s->event();
        $this->factory->resources()->entries->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
        );
        $actor = $s->owner;
        $clock = $s->accounts->clock;
        $logger = $this->logs;
        $s->connection->close();
        $worker = static function (string $name) use ($actor, $person, $clock, $logger): Closure {
            return static function () use ($actor, $person, $clock, $name, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    (new CoreFactory($connection, $clock))
                        ->people()->update($actor, $person->id, '1', new PersonDetails($name));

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
        $current = $this->factory->people()->get($actor, $person->id);
        self::assertSame('2', $current->version);
        $view = $this->factory->resources()->find(null, $event->id);
        self::assertNotNull($view);
        self::assertSame('2', $view->version);
        self::assertEquals([$current], array_column($view->people, 'person'));
        self::assertCount(1, $this->events('person.update'));
    }

    #[DataProvider('replacementKinds')]
    public function testUnsupportedAssignmentDependentSurvivesSameSelectionAndClear(bool $clear): void
    {
        $s = $this->scenario;
        $person = $this->factory
            ->people()->create($s->owner, $s->publisher, new PersonDetails('Dependent selection person'));
        $event = $s->event();
        $api = $this->factory->resources()->entries;
        $selection = new PeopleSelection([new PersonAssignment($person->id)]);
        $api->update($s->owner, $event->id, '1', EntryPatch::in('en')->withPeople($selection));
        $s->connection->executeStatement(
            'CREATE TABLE synthetic_people_assignment_dependency (
            content_id BIGINT UNSIGNED NOT NULL,person_id BIGINT UNSIGNED NOT NULL,role_key VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            note VARCHAR(80) NOT NULL,PRIMARY KEY(content_id,person_id,role_key),
            CONSTRAINT fk_synthetic_people_assignment FOREIGN KEY(content_id,person_id,role_key)
            REFERENCES content_person(content_id,person_id,role_key) ON DELETE CASCADE
        ) ENGINE=InnoDB',
        );
        try {
            $s->connection->executeStatement(
                "INSERT INTO synthetic_people_assignment_dependency SELECT content_id,person_id,role_key,'Invented dependent information' FROM content_person",
            );
            $failure = null;
            try {
                $api->update(
                    $s->owner,
                    $event->id,
                    '2',
                    EntryPatch::in('en')->withPeople($clear ? new PeopleSelection() : $selection),
                );
            } catch (DomainException $error) {
                $failure = $error->getMessage();
            }
            self::assertSame(
                1,
                (int) $s->connection->fetchOne('SELECT COUNT(*) FROM synthetic_people_assignment_dependency'),
                'Replacing a selection must not silently cascade away undeclared dependent information.',
            );
            self::assertSame($clear ? 'person.assignment_references_require_resolution' : null, $failure);
            self::assertSame('2', $s->version($event->id));
            self::assertEquals([$person], array_column($api->get(null, $event->id)->people ?? [], 'person'));
            self::assertCount(1, $this->events('publication.update'));
        } finally {
            $s->connection->executeStatement('DROP TABLE synthetic_people_assignment_dependency');
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logDirectory = sys_get_temp_dir() . '/calendify-assignment-events-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        $this->logs = new JsonFileLogger($this->logDirectory);
        $this->scenario = new PublicationScenario($this->logs);
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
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
