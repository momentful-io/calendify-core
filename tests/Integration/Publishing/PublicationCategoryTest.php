<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Publishing\CategorizedCalendarType;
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

final class PublicationCategoryTest extends TestCase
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

    public function testAtomicInitialAssignmentsWorkForStandaloneEventAndEmptyCalendar(): void
    {
        $s = $this->scenario;
        $categories = $this->factory->categories();
        $global = $categories->create($s->admin, null, new CategoryDetails('global', 'Global category'));
        $local = $categories->create($s->owner, $s->publisher, new CategoryDetails('local', 'Publisher category'));
        $selection = new CategorySelection([$local->id, $global->id]);
        $api = $this->factory->resources();
        foreach (
            [
                ['calendify.event', 'content-event', FixedTimeDefinition::date('2026-11-01')],
                ['calendify.calendar', 'collection-calendar', null],
            ] as [$type, $schema, $time]
        ) {
            $created = $api
                ->forKind(PublicationKind::from('calendify.event' === $type ? 'content' : 'collection'))->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        $type,
                        'en',
                        'Categorized ' . $schema,
                        'categorized-' . $schema,
                        '{"schema":"urn:calendify:payload:' . $schema . ':1","data":{}}',
                        'public',
                        'published',
                        $time,
                        categories: $selection,
                    ),
                );
            self::assertSame('1', $created->version);
            $view = $api->find(null, $created->id);
            self::assertNotNull($view);
            self::assertEquals($selection->entries, array_column($view->categories, 'id'));
            self::assertSame('1', $view->version);
        }
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        $before = (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication');
        $bad = new PublicationDraft(
            $s->publisher, 'calendify.calendar', 'en', 'No missing category', 'missing-category-retry',
            '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', categories: new CategorySelection(
                [Identity::create()],
            ),
        );
        $this->refused(fn() => $api->collections->create($s->owner, $bad), 'resource.not_found');
        self::assertSame($before, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(
            '1',
            $api->collections->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher, 'calendify.calendar', 'en', 'Allowed retry', 'missing-category-retry',
                    '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                ),
            )->version,
        );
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

    public function testInitialCreateChecksFieldAndUseIndependentlyWithoutRequiringLaterManageRights(): void
    {
        $s = $this->scenario;
        $category = $this->factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('initial', 'Initial category'));
        $api = $this->factory->resources();
        foreach (
            [
                ['collection.create', 'collection.publish', 'category.use'],
                ['collection.create', 'collection.publish', 'calendar.categories.edit'],
            ] as $index => $actions
        ) {
            $actor = $s->editor('CategoryCreatorMissing' . $index, $actions);
            $slug = 'initial-category-missing-' . $index;
            $before = (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication');
            $draft = new PublicationDraft(
                $s->publisher, 'calendify.calendar', 'en', 'Initial category check', $slug,
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', categories: new CategorySelection(
                    [$category->id],
                ),
            );
            $this->refused(fn() => $api->collections->create($actor, $draft), 'access.denied');
            self::assertSame($before, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
            self::assertSame(
                '1',
                $api->collections->create(
                    $actor,
                    new PublicationDraft(
                        $s->publisher, 'calendify.calendar', 'en', 'Ordinary creation retry', $slug,
                        '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                    ),
                )->version,
            );
        }
        $creator = $s->editor(
            'CategoryCreatorAllowed',
            ['collection.create', 'collection.publish', 'calendar.categories.edit', 'category.use'],
        );
        $created = $api->collections->create(
            $creator,
            new PublicationDraft(
                $s->publisher, 'calendify.calendar', 'en', 'Allowed initial categories', 'initial-categories-allowed',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', categories: new CategorySelection(
                    [$category->id],
                ),
            ),
        );
        self::assertSame('1', $created->version);
        self::assertEquals([$category], $api->find($s->owner, $created->id)?->categories);
        self::assertNull($api->find($creator, $created->id));
        $this->refused(
            fn() => $api->collections->update(
                $creator,
                $created->id,
                '1',
                CollectionPatch::in('en')->withCategories(new CategorySelection()),
            ),
            'resource.not_found',
        );
    }

    public function testBlindAssignmentRequiresCurrentManageFieldAndUseWithoutGrantingPrivateRead(): void
    {
        $s = $this->scenario;
        $category = $this->factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('private', 'Invented category'));
        $event = $s->event(visibility: 'private');
        $api = $this->factory->resources();
        $selection = new CategorySelection([$category->id]);
        foreach (
            [
                ['event.manage', 'category.use'],
                ['event.categories.edit', 'category.use'],
                ['event.manage', 'event.categories.edit', 'category.manage'],
            ] as $index => $actions
        ) {
            $editor = $s->editor('MissingCategoryGrant' . $index, $actions);
            $this->refused(
                fn() => $api->entries->update(
                    $editor,
                    $event->id,
                    '1',
                    EntryPatch::in('en')->withCategories($selection),
                ),
                1 === $index ? 'resource.not_found' : 'access.denied',
            );
            $this->refused(fn() => $this->factory
                ->categories()->forPublication($editor, $event->id),
                1 === $index ? 'resource.not_found' : 'access.denied');
        }
        $blind = $s->editor('BlindCategoryEditor', ['event.manage', 'event.categories.edit', 'category.use']);
        $blindContext = $this->factory->resources()->editorial->categoryItem($blind, $event->id);
        self::assertFalse($blindContext->canEditCategories);
        self::assertTrue($blindContext->canUseCategories);
        self::assertNull($blindContext->preview);
        self::assertEquals([$category], $this->factory->categories()->forPublication($blind, $event->id)->items);
        self::assertSame([], $this->factory->categories()->forPublication($blind, $event->id, true)->items);
        self::assertNull($api->find($blind, $event->id));
        $before = $api->find($s->owner, $event->id);
        self::assertSame(
            '2',
            $api->entries->update($blind, $event->id, '1', EntryPatch::in('en')->withCategories($selection))->version,
        );
        self::assertNull($api->find($blind, $event->id));
        $after = $api->find($s->owner, $event->id);
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertEquals([$category], $after->categories);
        self::assertSame($before->rules, $after->rules);
        $this->refused(
            fn() => $api->entries->update(
                $blind,
                $event->id,
                '1',
                EntryPatch::in('en')->withCategories(new CategorySelection()),
            ),
            'write.precondition_failed',
        );
        $clear = $s->editor('ClearCategoryEditor', ['event.manage', 'event.categories.edit']);
        $clearContext = $this->factory->resources()->editorial->categoryItem($clear, $event->id);
        self::assertFalse($clearContext->canEditCategories);
        self::assertFalse($clearContext->canUseCategories);
        self::assertNull($clearContext->preview);
        $this->refused(fn() => $this->factory->categories()->forPublication($clear, $event->id), 'access.denied');
        self::assertSame(
            '3',
            $api->entries->update(
                $clear,
                $event->id,
                '2',
                EntryPatch::in('en')->withCategories(new CategorySelection()),
            )->version,
        );
        self::assertSame([], $api->find($s->owner, $event->id)?->categories);
    }

    public function testForeignMissingAndUnsupportedCategoryReferencesRollBackAndCorruptStoredReferenceRefuses(): void
    {
        $s = $this->scenario;
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Other category publisher');
        $foreign = $this->factory
            ->categories()->create($s->owner, $other->id, new CategoryDetails('foreign', 'Foreign category'));
        $local = $this->factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('local', 'Local category'));
        $event = $s->event();
        $api = $this->factory->resources();
        $this->refused(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withCategories(new CategorySelection([$foreign->id])),
            ),
            'resource.not_found',
        );
        $this->refused(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withCategories(new CategorySelection([Identity::create()])),
            ),
            'resource.not_found',
        );
        $s->connection->executeStatement(
            'UPDATE facet SET details=? WHERE public_uuid=?',
            ['{"schema":"urn:example:future-category:2","data":{}}', $local->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->refused(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withCategories(new CategorySelection([$local->id])),
            ),
            'category.unsupported_schema',
        );
        self::assertSame('1', $s->version($event->id));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication_facet'));
        $s->connection->executeStatement(
            'INSERT INTO publication_facet(publication_id,facet_id) SELECT p.id,f.id FROM publication p CROSS JOIN facet f WHERE p.public_uuid=? AND f.public_uuid=?',
            [$event->id->bytes(), $foreign->id->bytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $this->refused(fn() => $api->find(null, $event->id), 'category.invalid_structure');
    }

    public function testSharedMasterCorrectionIsIndependentAndActualPublicationDeletionRetainsOtherUses(): void
    {
        $s = $this->scenario;
        $category = $this->factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('shared', 'Shared category'));
        $api = $this->factory->resources();
        $public = $s->event();
        $private = $s->event('private-category-event', visibility: 'private');
        foreach ([$public, $private] as $event) {
            $api->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
            );
        }
        $before = $api->find($s->owner, $private->id);
        $manager = $s->editor('CategoryMasterOnly', ['category.manage']);
        $changed = $this->factory
            ->categories()->update(
                $manager,
                $category->id,
                '1',
                new CategoryDetails('corrected', 'Corrected shared category'),
            );
        self::assertSame('2', $changed->version);
        self::assertEquals([$changed], $api->find(null, $public->id)?->categories);
        $after = $api->find($s->owner, $private->id);
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertEquals([$changed], $after->categories);
        self::assertSame($before->version, $after->version);
        self::assertSame($before->rules, $after->rules);
        self::assertNull($api->find($manager, $private->id));
        $this->refused(
            fn() => $api->entries->update(
                $manager,
                $private->id,
                '2',
                EntryPatch::in('en')->withCategories(new CategorySelection()),
            ),
            'resource.not_found',
        );
        $this->refused(fn() => $this->factory->categories()->delete($manager, $category->id, '2'), 'category.in_use');
        $api->deletions->deleteMany($s->owner, (new DeletionPlan([(string) $public->id => '2']))->targets);
        self::assertEquals([$changed], $api->find($s->owner, $private->id)?->categories);
        $api->entries->update(
            $s->owner,
            $private->id,
            '2',
            EntryPatch::in('en')->withCategories(new CategorySelection()),
        );
        $this->factory->categories()->delete($manager, $category->id, '2');
        self::assertSame([], $this->factory->categories()->catalogue($manager, $s->publisher)->items);
    }

    public function testCategoryReplacementPreservesIndependentUnknownFacetKind(): void
    {
        $s = $this->scenario;
        $category = $this->factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('category', 'Known category'));
        $event = $s->event();
        $future = Identity::create();
        $s->connection->insert(
            'facet',
            [
                'public_uuid' => $future->bytes(),
                'publisher_id' => null,
                'kind_key' => 'example.independent',
                'value_key' => 'future',
                'details' => '{"schema":"urn:example:independent:9","data":{"large":18446744073709551615}}',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $futureInternal = (string) $s->connection->lastInsertId();
        $eventInternal = (string) $s->connection->fetchOne(
            'SELECT id FROM publication WHERE public_uuid=?',
            [$event->id->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->insert('publication_facet', ['publication_id' => $eventInternal, 'facet_id' => $futureInternal],
        );
        $before = $s->connection->fetchAssociative('SELECT * FROM facet WHERE id=?', [$futureInternal]);
        $api = $this->factory->resources();
        $api->entries->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
        );
        $api->entries->update(
            $s->owner,
            $event->id,
            '2',
            EntryPatch::in('en')->withCategories(new CategorySelection()),
        );
        self::assertSame([], $api->find(null, $event->id)?->categories);
        self::assertSame(
            $before,
            $s->connection->fetchAssociative('SELECT * FROM facet WHERE id=?', [$futureInternal]),
        );
        self::assertSame(
            1,
            (int) $s->connection->fetchOne(
                'SELECT COUNT(*) FROM publication_facet WHERE publication_id=? AND facet_id=?',
                [$eventInternal, $futureInternal],
            ),
        );
    }

    public function testEffectiveCollectionProviderValidationKeepsRequiredCategoriesAcrossOtherEdits(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory(
            $s->connection,
            $s->accounts->clock,
            [new EventType(), new CalendarType(), new CategorizedCalendarType()],
        );
        $category = $factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('required', 'Required category'));
        $editor = $s->editor(
            'CategoryExtensionEditor',
            ['collection.create', 'calendar.manage', 'collection.publish', 'example.categories.edit', 'category.use'],
        );
        $api = $factory->resources();
        $created = $api->collections->create(
            $editor,
            new PublicationDraft(
                $s->publisher,
                'example.categorized',
                'en',
                'Categorized collection',
                'categorized-collection',
                '{"schema":"urn:example:categorized:1","data":{}}',
                'public',
                'published',
                categories: new CategorySelection([$category->id]),
            ),
        );
        self::assertSame('1', $created->version);
        self::assertSame(
            '2',
            $api->collections->update(
                $editor,
                $created->id,
                '1',
                CollectionPatch::in('en')->withTitle('Renamed categorized collection'),
            )->version,
        );
        $this->refused(
            fn() => $api->collections->update(
                $editor,
                $created->id,
                '2',
                CollectionPatch::in('en')->withCategories(new CategorySelection()),
            ),
            'publication.type_invalid',
        );
        self::assertSame('2', $s->version($created->id));
        self::assertEquals([$category], $api->find(null, $created->id)?->categories);
        $writes = $this->events('publication.update');
        self::assertCount(1, $writes);
        self::assertSame('2', $writes[0]['resourceVersion']);
        $this->refused(
            fn() => $this->factory->resources()->collections->update(
                $s->owner,
                $created->id,
                '2',
                CollectionPatch::in('en')->withCategories(new CategorySelection()),
            ),
            'type.unavailable',
        );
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

    public function testConcurrentAssignmentHasOneCompleteWinnerAndOneStaleRoot(): void
    {
        $s = $this->scenario;
        $one = $this->factory->categories()->create($s->owner, $s->publisher, new CategoryDetails('one', 'First'));
        $two = $this->factory->categories()->create($s->owner, $s->publisher, new CategoryDetails('two', 'Second'));
        $event = $s->event();
        $actor = $s->owner;
        $clock = $s->accounts->clock;
        $logger = $this->logs;
        $s->connection->close();
        $worker = static function (Identity $category) use ($actor, $clock, $event, $logger): Closure {
            return static function () use ($actor, $clock, $event, $category, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    (new CoreFactory($connection, $clock))->resources()->entries->update(
                        $actor,
                        $event->id,
                        '1',
                        EntryPatch::in('en')->withCategories(new CategorySelection([$category])),
                    );

                    return 'success';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        };
        $results = ParallelWorkers::run([$worker($one->id), $worker($two->id)]);
        sort($results);
        self::assertSame(['success', 'write.precondition_failed'], $results);
        $view = $this->factory->resources()->find(null, $event->id);
        self::assertNotNull($view);
        self::assertSame('2', $view->version);
        self::assertCount(1, $view->categories);
        self::assertContains((string) $view->categories[0]->id, [(string) $one->id, (string) $two->id]);
        self::assertCount(1, $this->events('publication.update'));
    }

    public function testCategoryEditorPreflightAuditsFieldDenialAndAllowsExplicitClearWithoutReuse(): void
    {
        $s = $this->scenario;
        $event = $s->event(visibility: 'private');
        $noField = $s->editor('CategoryNoFieldPreflight', ['event.manage', 'category.use']);
        $editorial = $this->factory->resources()->editorial;
        $this->refused(fn() => $editorial->categoryItem($noField, $event->id), 'resource.not_found');
        $denials = $this->events('authorization.denied', 'denied');
        self::assertCount(1, $denials);
        self::assertSame('event.categories.edit', $denials[0]['reasonCode']);
        $clear = $s->editor('CategoryClearPreflight', ['event.manage', 'event.categories.edit']);
        $context = $editorial->categoryItem($clear, $event->id);
        self::assertFalse($context->canEditCategories);
        self::assertFalse($context->canUseCategories);
        self::assertNull($context->preview);
        self::assertNull($context->title);
    }

    #[DataProvider('replacementKinds')]
    public function testUnsupportedAssignmentDependentSurvivesSameSelectionAndClear(bool $clear): void
    {
        $s = $this->scenario;
        $category = $this->factory
            ->categories()->create(
                $s->owner,
                $s->publisher,
                new CategoryDetails('dependent', 'Dependent selection category'),
            );
        $event = $s->event();
        $api = $this->factory->resources();
        $selection = new CategorySelection([$category->id]);
        $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withCategories($selection));
        $s->connection->executeStatement(
            'CREATE TABLE synthetic_category_assignment_dependency (
            publication_id BIGINT UNSIGNED NOT NULL,facet_id BIGINT UNSIGNED NOT NULL,note VARCHAR(80) NOT NULL,
            PRIMARY KEY(publication_id,facet_id),CONSTRAINT fk_synthetic_category_assignment FOREIGN KEY(publication_id,facet_id)
            REFERENCES publication_facet(publication_id,facet_id) ON DELETE CASCADE
        ) ENGINE=InnoDB',
        );
        try {
            $s->connection->executeStatement(
                "INSERT INTO synthetic_category_assignment_dependency SELECT publication_id,facet_id,'Invented dependent information' FROM publication_facet",
            );
            $failure = null;
            try {
                $api->entries->update(
                    $s->owner,
                    $event->id,
                    '2',
                    EntryPatch::in('en')->withCategories($clear ? new CategorySelection() : $selection),
                );
            } catch (DomainException $error) {
                $failure = $error->getMessage();
            }
            self::assertSame(
                1,
                (int) $s->connection->fetchOne('SELECT COUNT(*) FROM synthetic_category_assignment_dependency'),
                'Replacing a selection must not silently cascade away undeclared dependent information.',
            );
            self::assertSame($clear ? 'category.assignment_references_require_resolution' : null, $failure);
            self::assertSame('2', $s->version($event->id));
            self::assertEquals([$category], $api->find(null, $event->id)?->categories);
            self::assertCount(1, $this->events('publication.update'));
        } finally {
            $s->connection->executeStatement('DROP TABLE synthetic_category_assignment_dependency');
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
