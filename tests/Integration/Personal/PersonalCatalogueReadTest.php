<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Accounts\ClientLifecycleScenario;
use Calendify\Core\Tests\Fixtures\Catalogue\DiscoveryRankingProvider;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Current personal predicates over actual authoring/marks/starts, without copied query state. */
final class PersonalCatalogueReadTest extends TestCase
{
    private PublicationScenario $s;
    private CoreFactory $factory;
    private AuthenticatedAccount $reader;

    public function testOwnedListsUseResolvedCurrentOwnershipInsteadOfAllAdministrativeManageRights(): void
    {
        $public = $this->s->calendar('own-public');
        $private = $this->s->calendar('own-private', 'private');
        $this->s->event();
        $reader = $this->factory->catalogueReader(str_repeat('invented-personal-key-', 2));
        $query = new CatalogueQuery(kind: 'collection', personal: 'owned');
        self::assertSame(2, $reader->read($this->s->owner, $query)->total);
        self::assertSame(
            0,
            $reader->read($this->s->admin, $query)->total,
            'Administrative read/manage rights are not ownership.',
        );
        self::assertSame(0, $reader->read($this->reader, $query)->total);
        // Synthetic imported/co-owned scope disposition; the query must use current ownership metadata.
        $scope = (string) $this->s->connection->fetchOne(
            'SELECT id FROM ownership_scope WHERE publication_id=?',
            [$this->s->internal($public->id)],
        );
        $account = (string) $this->s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->reader->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->s->connection->insert('ownership_member', ['scope_id' => $scope, 'account_id' => $account]);
        self::assertSame((string) $public->id, (string) $reader->read($this->reader, $query)->items[0]->id);
        $this->s->connection->update('ownership_scope', ['resolved' => 0], ['id' => $scope]);
        self::assertSame(0, $reader->read($this->reader, $query)->total);
        self::assertSame((string) $private->id, (string) $reader->read($this->s->owner, $query)->items[0]->id);
    }

    public function testSubscriptionsIncludeCurrentFollowsAndIndependentProgrammeStartsOnlyOnce(): void
    {
        $calendar = $this->s->calendar('followed');
        $this->s->calendar('private', 'private');
        $programme = $this->factory->resources()->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Personal programme', 'personal-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $marks = $this->factory->personalMarks();
        $marks->set($this->reader, $calendar->id, 'follow', true);
        $runs = $this->factory->programmeRuns();
        $one = $runs->start($this->reader, Identity::create(), $programme->id, '2026-11-01', 'UTC');
        $two = $runs->start($this->reader, Identity::create(), $programme->id, '2026-11-02', 'UTC');
        $reader = $this->factory->catalogueReader(str_repeat('invented-personal-key-', 2));
        $query = new CatalogueQuery(kind: 'collection', personal: 'subscriptions');
        $page = $reader->read($this->reader, $query);
        self::assertSame(2, $page->total);
        self::assertCount(2, array_unique(array_map(static fn($item): string => (string) $item->id, $page->items)));
        $runs->end($this->reader, $one->id);
        self::assertSame(2, $reader->read($this->reader, $query)->total);
        $runs->end($this->reader, $two->id);
        self::assertSame(1, $reader->read($this->reader, $query)->total);
        $marks->set($this->reader, $calendar->id, 'follow', false);
        self::assertSame(0, $reader->read($this->reader, $query)->total);
    }

    public function testFavoritesAreOwnIdentityPredicatesWithCurrentReadRightsAndPrivateCursorIsolation(): void
    {
        $one = $this->s->calendar('favorite-one');
        $two = $this->s->calendar('favorite-two');
        $event = $this->s->event();
        $marks = $this->factory->personalMarks();
        foreach ([$one->id, $two->id, $event->id] as $id) {
            $marks->set($this->reader, $id, 'like', true);
        }
        $reader = $this->factory->catalogueReader(str_repeat('invented-personal-key-', 2));
        self::assertSame(3, $reader->read($this->reader, new CatalogueQuery(personal: 'favorites'))->total);
        $query = new CatalogueQuery(kind: 'collection', pageSize: 1, personal: 'favorites');
        $first = $reader->read($this->reader, $query);
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $marks->set($this->s->owner, $one->id, 'like', true);
        $next = $reader->read(
            $this->reader,
            new CatalogueQuery(kind: 'collection', pageSize: 1, cursor: $first->nextCursor, personal: 'favorites'),
        );
        self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
        self::assertNull($next->nextCursor);
        $this->factory->resources()->collections->update(
            $this->s->owner,
            $two->id,
            $two->version,
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(
            1,
            $reader->read($this->reader, $query)->total,
            'A saved preference grants no continuing private read right.',
        );
        $this->refuses(
            fn() => $reader->read(
                $this->reader,
                new CatalogueQuery(kind: 'collection', pageSize: 1, cursor: $first->nextCursor, personal: 'favorites'),
            ),
            'cursor.context_changed',
        );
        $marks->set($this->reader, $one->id, 'like', false);
        self::assertSame(0, $reader->read($this->reader, $query)->total);
    }

    private function refuses(callable $read, string $code): void
    {
        try {
            $read();
            self::fail('Expected current personal-scope refusal.');
        } catch (DomainException $error) {
            self::assertSame($code, $error->getMessage());
        }
    }

    public function testPersonalScopeRequiresTheCurrentHumanAndConfiguredProvidersRetainTheOwnScope(): void
    {
        $calendar = $this->s->calendar();
        $this->factory->personalMarks()->set($this->reader, $calendar->id, 'like', true);
        $reader = $this->factory->catalogueReader(str_repeat('invented-personal-key-', 2));
        $query = new CatalogueQuery(personal: 'favorites');
        $this->refuses(fn() => $reader->read(null, $query), 'catalogue.personal_authentication_required');
        $discovery = $this->factory->discoveryReader(str_repeat('invented-personal-key-', 2));
        self::assertTrue($discovery->requiresAccount('favorites'));
        self::assertFalse($discovery->requiresAccount('new'));
        self::assertSame(1, $discovery->read($this->reader, 'favorites')->total);
        self::assertSame(0, $discovery->read($this->s->owner, 'favorites')->total);
        $this->refuses(fn() => $discovery->read(null, 'favorites'), 'catalogue.personal_authentication_required');
        $external = $this->factory->discoveryReader(
            str_repeat('invented-personal-key-', 2),
            [new DiscoverySection('own-ranking', 'fixture.reverse', ['en' => 'Own ranking'])],
            [new DiscoveryRankingProvider(personal: 'favorites')],
        );
        self::assertTrue($external->requiresAccount('own-ranking'));
        self::assertSame(1, $external->read($this->reader, 'own-ranking')->total);
        self::assertSame(0, $external->read($this->s->owner, 'own-ranking')->total);
        $machine = new ClientLifecycleScenario($this->s, ['publication.read']);
        $credential = $machine->issue();
        $token = $machine->access->exchange($credential->secret->reveal(), $this->s->accounts->address);
        $machineActor = $machine->access->authenticate($token->reveal());
        self::assertSame(
            1,
            $reader->read($machineActor, new CatalogueQuery(kind: 'collection'))->total,
            'The machine assertion must be valid for ordinary reads.',
        );
        $this->refuses(fn() => $reader->read($machineActor, $query), 'selection.interactive_owner_required');
    }

    public function testPersonalPredicatesKeepACompleteDtoPageAcrossMoreThanTwoCandidateBatches(): void
    {
        for ($index = 0; $index < 201; ++$index) {
            $this->s->calendar('own-batch-' . $index);
        }
        $reader = $this->factory->catalogueReader(str_repeat('invented-personal-key-', 2));
        $first = $reader->read(
            $this->s->owner,
            new CatalogueQuery(kind: 'collection', personal: 'owned', pageSize: 100),
        );
        self::assertSame(201, $first->total);
        self::assertCount(100, $first->items);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read(
            $this->s->owner,
            new CatalogueQuery(kind: 'collection', personal: 'owned', pageSize: 100, cursor: $first->nextCursor),
        );
        self::assertCount(100, $second->items);
        self::assertSame([],
            array_intersect(array_map(static fn($item): string => (string) $item->id, $first->items),
                array_map(static fn($item): string => (string) $item->id, $second->items)));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $this->reader = $this->s->accounts->active('PersonalReader', 'personal-reader@example.invalid');
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
