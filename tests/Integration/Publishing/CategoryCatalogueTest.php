<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\Persistence\ErasurePublisherQueries;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CategoryCatalogueTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    private CoreFactory $factory;

    public function testGlobalVocabularyIsPublicWhilePublisherCataloguesAndMasterAuthorityStayScoped(): void
    {
        $s = $this->scenario;
        $categories = $this->factory->categories();
        $global = $categories->create(
            $s->admin,
            null,
            new CategoryDetails('conference', 'Global invented category', ['de' => '']),
        );
        $local = $categories->create(
            $s->owner,
            $s->publisher,
            new CategoryDetails('conference', 'Publisher invented category'),
        );
        self::assertNull($global->publisher);
        self::assertEquals($global, $categories->get(null, $global->id));
        self::assertEquals([$global], $categories->catalogue(null, null)->items);
        self::assertFalse($categories->catalogue(null, null)->canManage);
        self::assertTrue($categories->catalogue($s->admin, null)->canManage);
        $this->refused(fn() => $categories->get(null, $local->id), 'resource.not_found');
        $this->refused(fn() => $categories->catalogue(null, $s->publisher), 'authentication.required');
        $this->refused(fn() => $categories->create($s->owner, null, new CategoryDetails('blocked', 'No global grant')),
            'access.denied');
        $this->refused(
            fn() => $categories->update(
                $s->owner,
                $global->id,
                '1',
                new CategoryDetails('blocked', 'No global update'),
            ),
            'access.denied',
        );
        $reader = $s->editor('CategoryUser', ['category.use']);
        self::assertFalse($categories->catalogue($reader, $s->publisher)->canManage);
        self::assertEquals($local, $categories->get($reader, $local->id));
        $this->refused(fn() => $categories->editing($reader, $local->id), 'access.denied');
        $other = $this->factory->resources()->accounts->createManaged($s->owner, 'Other category space');
        $this->refused(fn() => $categories->catalogue($reader, $other->id), 'access.denied');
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

    public function testPublisherKeysetsAreBoundedAndRevokedAuthorityIsCheckedAgain(): void
    {
        $s = $this->scenario;
        $categories = $this->factory->categories();
        $expected = [];
        foreach (['one', 'two', 'three'] as $key) {
            $expected[] = (string) $categories->create(
                $s->owner,
                $s->publisher,
                new CategoryDetails($key, 'Invented ' . $key),
            )->id;
        }
        $categories->create($s->admin, null, new CategoryDetails('global', 'Separate global'));
        $manager = $s->editor('CategoryManager', ['category.manage']);
        $seen = [];
        $after = null;
        do {
            $page = $categories->catalogue($manager, $s->publisher, $after, 1);
            self::assertTrue($page->canManage);
            self::assertCount(1, $page->items);
            $seen[] = (string) $page->items[0]->id;
            $after = $page->nextAfter;
            self::assertLessThanOrEqual(3, \count($seen));
        } while (null !== $after);
        sort($expected);
        self::assertSame($expected, $seen);
        foreach ([0, 101] as $limit) {
            $this->refused(fn() => $categories->catalogue($manager, $s->publisher, limit: $limit),
                'category.invalid_page_size');
        }
        $assignment = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM role_assignment WHERE account_id=?',
                [$s->accounts->internal($manager)],
            ),
        );
        $this->factory->roleAssignments()->revoke($s->admin, $assignment);
        $this->refused(fn() => $categories->catalogue($manager, $s->publisher), 'authentication.no_longer_valid');
        $fresh = $s->accounts->login->password('CategoryManager', TestAccounts::PASSWORD, $s->accounts->address);
        $this->refused(fn() => $categories->catalogue($fresh, $s->publisher), 'access.denied');
    }

    public function testKnownFieldPatchPreservesOpaqueExactValuesAndFutureSchemaCannotBeDowngraded(): void
    {
        $s = $this->scenario;
        $categories = $this->factory->categories();
        $category = $categories->create(
            $s->owner,
            $s->publisher,
            new CategoryDetails('original', 'Original', ['de' => 'Original']),
        );
        $s->connection->executeStatement(
            'UPDATE facet SET details=? WHERE public_uuid=?',
            [
                '{"schema":"urn:calendify:payload:facet-category:1","data":{"label":"Original","labels":{"de":"Original"},"future":{"large":18446744073709551615,"empty":[]}}}',
                $category->id->bytes(),
            ],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $details = new CategoryDetails('corrected', 'Corrected', ['fr' => '']);
        $updated = $categories->update($s->owner, $category->id, '1', $details);
        self::assertSame('2', $updated->version);
        self::assertEquals($details, $updated->details);
        self::assertEquals($updated, $categories->update($s->owner, $category->id, '2', $details));
        self::assertCount(1, $this->events('category.update'));
        self::assertSame('2', $this->events('category.update')[0]['resourceVersion']);
        $row = $s->connection->fetchAssociative(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(details,'$.data.future.large')) exact_large,JSON_TYPE(JSON_EXTRACT(details,'$.data.future.empty')) empty_type FROM facet WHERE public_uuid=?",
            [$category->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('18446744073709551615', $row['exact_large']);
        self::assertSame('ARRAY', $row['empty_type']);
        $s->connection->executeStatement(
            'UPDATE facet SET details=? WHERE public_uuid=?',
            ['{"schema":"urn:example:future-category:9","data":{}}', $category->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $before = $s->connection->fetchOne(
            'SELECT details FROM facet WHERE public_uuid=?',
            [$category->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->refused(fn() => $categories->editing($s->owner, $category->id), 'category.unsupported_schema');
        $this->refused(
            fn() => $categories->update($s->owner, $category->id, '2', new CategoryDetails('blocked', 'No downgrade')),
            'category.unsupported_schema',
        );
        $this->refused(fn() => $categories->delete($s->owner, $category->id, '2'), 'category.unsupported_schema');
        self::assertSame(
            $before,
            $s->connection->fetchOne(
                'SELECT details FROM facet WHERE public_uuid=?',
                [$category->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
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

    public function testUnknownDependentCannotCauseSilentCascadingDeletionOrMasterEdit(): void
    {
        $s = $this->scenario;
        $categories = $this->factory->categories();
        $category = $categories->create(
            $s->owner,
            $s->publisher,
            new CategoryDetails('dependency', 'Invented dependent category'),
        );
        $s->connection->executeStatement(
            'CREATE TABLE synthetic_facet_dependency(id BIGINT UNSIGNED PRIMARY KEY,facet_id BIGINT UNSIGNED NOT NULL,FOREIGN KEY(facet_id) REFERENCES facet(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $this->refused(fn() => $categories->editing($s->owner, $category->id),
            'category.references_require_resolution',
        );
        $this->refused(
            fn() => $categories->update(
                $s->owner,
                $category->id,
                '1',
                new CategoryDetails('blocked', 'No unknown update'),
            ),
            'category.references_require_resolution',
        );
        $this->refused(fn() => $categories->delete($s->owner, $category->id, '1'),
            'category.references_require_resolution');
        self::assertEquals($category, $categories->get($s->owner, $category->id));
    }

    public function testUnusedPublisherFacetMasterSupportsWholePublisherErasureAlongsideGlobalVocabulary(): void
    {
        $s = $this->scenario;
        $queries = InjectedServices::make(ErasurePublisherQueries::class, [$s->connection]);
        $publisher = (string) $s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        self::assertTrue($queries->supported($publisher));
        $this->factory->categories()->create($s->admin, null, new CategoryDetails('global', 'Global category'));
        self::assertTrue($queries->supported($publisher));
        $category = $this->factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('local', 'Local category'));
        // Accepted whole-publisher erasure includes its unused masters.
        self::assertTrue($queries->supported($publisher));
        $this->factory->categories()->delete($s->owner, $category->id, '1');
        self::assertTrue($queries->supported($publisher));
    }

    public function testDifferentCurrentGlobalManagersRaceOnTheMasterVersionWithoutPrivateRead(): void
    {
        $s = $this->scenario;
        $category = $this->factory
            ->categories()->create($s->admin, null, new CategoryDetails('global', 'Global concurrent category'));
        $private = $s->event(visibility: 'private');
        $this->factory->resources()->entries->update(
            $s->owner,
            $private->id,
            '1',
            EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
        );
        $before = $this->factory->resources()->find($s->owner, $private->id);
        $manager = $s->accounts->active('GlobalCategoryManager', 'global.category.manager@example.invalid');
        $role = $s->accounts->role(['category.manage']);
        $roleUuid = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $this->factory
            ->roleAssignments()->assign(
                $s->admin,
                $manager->id,
                $roleUuid,
                TestAccounts::roleVersionFor($s->connection, $roleUuid),
                RoleScope::global(),
            );
        $manager = $s->accounts->login->password(
            'GlobalCategoryManager',
            TestAccounts::PASSWORD,
            $s->accounts->address,
        );
        $clock = $s->accounts->clock;
        $logger = $this->logs;
        $s->connection->close();
        $worker = static function (AuthenticatedAccount $actor, string $key) use ($category, $clock, $logger): Closure {
            return static function () use ($actor, $category, $clock, $key, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    (new CoreFactory($connection, $clock))
                        ->categories()->update(
                            $actor,
                            $category->id,
                            '1',
                            new CategoryDetails($key, 'Concurrent ' . $key),
                        );

                    return 'success';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        };
        $results = ParallelWorkers::run([$worker($s->admin, 'first'), $worker($manager, 'second')]);
        sort($results);
        self::assertSame(['success', 'write.precondition_failed'], $results);
        $current = $this->factory->categories()->get(null, $category->id);
        self::assertSame('2', $current->version);
        $after = $this->factory->resources()->find($s->owner, $private->id);
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertSame($before->version, $after->version);
        self::assertSame($before->rules, $after->rules);
        self::assertEquals([$current], $after->categories);
        self::assertNull($this->factory->resources()->find($manager, $private->id));
        self::assertCount(1, $this->events('category.update'));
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
            $this->scenario->connection->executeStatement('DROP TABLE IF EXISTS synthetic_facet_dependency');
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
