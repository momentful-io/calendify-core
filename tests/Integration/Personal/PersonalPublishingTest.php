<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/** Personal publishing uses the human's existing identity and current configured rights, never another profile row. */
final class PersonalPublishingTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;

    public function testProviderPublishesDirectlyUnderTheirOwnAccountAndIndexedMyEventsReadsTheSameIdentity(): void
    {
        $alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $factory = new CoreServices($this->connection, $this->accounts->clock);
        $api = $factory->resources();
        try {
            $api->entries->create($alice, $this->draft($alice->id, 'denied'));
            self::fail('An ordinary account must not acquire publishing rights through its own identity.');
        } catch (AuthorizationDenied) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        }
        $provider = $this->accounts->role(['publisher.create'], 'calendify.provider');
        $this->accounts->grant($alice, $provider);
        $this->accounts->grant($bob, $provider);
        $event = $api->entries->create($alice, $this->draft($alice->id, 'alice-event'));
        $api->entries->create($bob, $this->draft($bob->id, 'bob-event'));
        self::assertNotNull($api->entries->get($alice, $event->id));
        self::assertNull($api->entries->get($bob, $event->id));
        $mine = $factory
            ->catalogueReader(str_repeat('synthetic-personal-publishing-', 2))->read(
                $alice,
                new CatalogueQuery(kind: 'content', sort: 'newest', personal: 'owned'),
            );
        self::assertSame([(string) $event->id],
            array_map(static fn($item): string => (string) $item->id, $mine->items),
        );
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertTrue(
            InjectedServices::make(OwnershipQueries::class, [$this->connection])->publisherOwner(
                $this->accounts->internal($alice),
                $this->accounts->internal($alice),
            ),
        );
        try {
            $api->entries->create($bob, $this->draft($alice->id, 'foreign-event'));
            self::fail('A global provider role must not grant another account publishing rights.');
        } catch (AuthorizationDenied) {
            self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        }
    }

    /** A private authored event exercises current owner-scoped read and write actions. */
    private function draft(Identity $publisher, string $slug): PublicationDraft
    {
        return new PublicationDraft(
            $publisher,
            'calendify.event',
            'en',
            'Invented event',
            $slug,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'private',
            'published',
            FixedTimeDefinition::date('2026-11-16'),
        );
    }

    public function testRevokingTheProviderRoleRemovesDerivedWritesWithoutInventingOrRemovingOwnership(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $role = $this->accounts->role(['publisher.create'], 'calendify.provider');
        $this->accounts->grant($actor, $role);
        $api = (new CoreServices($this->connection, $this->accounts->clock))->resources();
        $event = $api->entries->create($actor, $this->draft($actor->id, 'existing'));
        $this->connection->delete(
            'role_assignment',
            ['account_id' => $this->accounts->internal($actor), 'role_id' => $role],
        );
        try {
            $api->entries->update(
                $actor,
                $event->id,
                $event->version,
                EntryPatch::in('en')->withTitle('Forbidden stale authority'),
            );
            self::fail('Current role removal must be observed even by a still-current account assertion.');
        } catch (AuthorizationDenied) {
            self::assertTrue(
                InjectedServices::make(OwnershipQueries::class, [$this->connection])->publisherOwner(
                    $this->accounts->internal($actor),
                    $this->accounts->internal($actor),
                ),
            );
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM role_assignment'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT version FROM publication'));
        }
        self::assertSame(
            '',
            InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->settings(
                $actor,
            )->displayName,
        );
    }

    protected function setUp(): void
    {
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }
}
