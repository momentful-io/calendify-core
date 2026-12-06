<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;

final class AggregateDeletionTest extends TestCase
{
    private PublicationScenario $s;

    public function testCurrentParentConsistencyIsManagedByCoreWithoutClientParentVersionsOrNewReceipt(): void
    {
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $event = $this->s->event();
        $calendar = $this->s->calendar();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        $preview = $api->entries->planDeletion($this->s->owner, $event->id);
        self::assertCount(1, $preview->plan->parents);
        $parentVersion = $this->s->version($calendar->id);
        $changed = $api->collections->update(
            $this->s->owner,
            $calendar->id,
            $parentVersion,
            CollectionPatch::in('en')->withTitle('Changed parent title'),
        );
        $deleted = $api->entries->deleteOne($this->s->owner, $event->id, $event->version);
        self::assertSame([(string) $event->id], $deleted->deleted);
        self::assertNull($api->entries->get($this->s->owner, $event->id));
        $parent = $api->collections->get($this->s->owner, $calendar->id);
        self::assertSame('Changed parent title', $parent?->title);
        self::assertNotSame($changed->version, $parent->version);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertFalse(
            $this->s->connection->fetchOne(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='write_receipt'",
            ),
        );
    }

    public function testStaleAggregateAndUnknownCascadingReferencesCannotPartiallyDelete(): void
    {
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $event = $this->s->event();
        $changed = $api->entries->update(
            $this->s->owner,
            $event->id,
            $event->version,
            EntryPatch::in('en')->withTitle('Current title'),
        );
        try {
            $api->entries->deleteOne($this->s->owner, $event->id, $event->version);
            self::fail('Stale root');
        } catch (DomainException $e) {
            self::assertSame('write.precondition_failed', $e->getMessage());
        }
        $this->s->connection->executeStatement(
            'CREATE TABLE synthetic_unlisted_child(id BIGINT UNSIGNED PRIMARY KEY,publication_id BIGINT UNSIGNED NOT NULL,FOREIGN KEY(publication_id) REFERENCES publication(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        try {
            $api->entries->deleteOne($this->s->owner, $event->id, $changed->version);
            self::fail('Unknown lifecycle');
        } catch (DomainException $e) {
            self::assertSame('deletion.references_require_resolution', $e->getMessage());
        }
        self::assertSame('Current title', $api->entries->get($this->s->owner, $event->id)?->title);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM synthetic_unlisted_child'));
    }

    public function testBlindDeletionPermissionDoesNotHydratePrivateTextOrImplyReadAndFamilyRemainsBound(): void
    {
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $event = $this->s->event(visibility: 'private');
        $blind = $this->s->accounts->active('BlindDelete', 'blind-delete@example.invalid');
        $role = $this->s->accounts->role(['publication.delete']);
        $this->s->accounts->grant($blind, $role, $this->s->publisher);
        self::assertNull($api->entries->get($blind, $event->id));
        try {
            $api->collections->deleteOne($blind, $event->id, $event->version);
            self::fail('Wrong resource family');
        } catch (DomainException $e) {
            self::assertSame('resource.not_found', $e->getMessage());
        }
        self::assertSame([(string) $event->id], $api->entries->deleteOne($blind, $event->id, $event->version)->deleted);
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne(
                'SELECT COUNT(*) FROM publication WHERE public_uuid=?',
                [$event->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
