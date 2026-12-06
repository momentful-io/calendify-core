<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use PHPUnit\Framework\TestCase;

/** Named Library arguments must reach actual Core operations through their public contracts. */
final class ExpectedVersionContractsTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreServices $services;

    public function testNamedVersionsKeepMembershipIdentitiesAndReachAuthoredAndMasterDeletion(): void
    {
        $s = $this->scenario;
        $api = $this->services->resources();
        $event = $s->event();
        $calendar = $s->calendar();
        $placement = $api->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            expectedVersion: $calendar->version,
        );
        $moved = $api->collections->reposition(
            $s->owner,
            $calendar->id,
            $placement->id,
            expectedVersion: $placement->collectionVersion,
            position: 12,
        );
        $revised = $api->collections->revise(
            $s->owner,
            $placement->id,
            new MembershipDraft($calendar->id, $event->id, 14),
            expectedVersion: $moved->collectionVersion,
        );
        self::assertEquals($placement->id, $revised->id);
        self::assertSame('4', $revised->collectionVersion);
        $removed = $api->collections->remove(
            $s->owner,
            $calendar->id,
            $placement->id,
            expectedVersion: $revised->collectionVersion,
        );
        self::assertSame('5', $removed->collectionVersion);
        self::assertSame([(string) $event->id],
            $api->entries->deleteOne($s->owner, $event->id, expectedVersion: $event->version)->deleted);
        self::assertSame([(string) $calendar->id],
            $api->collections->deleteOne(
                $s->owner,
                $calendar->id,
                expectedVersion: $removed->collectionVersion,
            )->deleted);
        $other = $s->event('separate-delete-contract');
        self::assertSame([(string) $other->id],
            $api->deletions->deleteOne($s->owner, $other->id, expectedVersion: $other->version)->deleted);

        $categories = $this->services->categories();
        $category = $categories->create($s->owner, $s->publisher, new CategoryDetails('topic', 'Invented topic'));
        $categories->delete($s->owner, $category->id, expectedVersion: $category->version);
        $locations = $this->services->locations();
        $location = $locations->create($s->owner, $s->publisher, new LocationDetails('Invented place'));
        $locations->delete($s->owner, $location->id, expectedVersion: $location->version);
        $people = $this->services->people();
        $person = $people->create($s->owner, $s->publisher, new PersonDetails('Invented speaker'));
        $people->delete($s->owner, $person->id, expectedVersion: $person->version);
        foreach (['publication', 'collection_item', 'facet', 'location', 'person'] as $table) {
            self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM ' . $table), $table);
        }
    }

    public function testNamedVersionsReachRoomAndPrivilegedModerationOperations(): void
    {
        $s = $this->scenario;
        $api = $this->services->resources();
        $event = $s->event();
        $schedule = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Invented schedule',
                'named-version-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'private',
                'published',
                context: $event->id,
                contextVersion: $event->version,
            ),
        );
        $location = $this->services
            ->locations()->create($s->owner, $s->publisher, new LocationDetails('Invented room'));
        $room = $api->collections->setRoom(
            $s->owner,
            $schedule->id,
            expectedVersion: $schedule->version,
            location: $location->id,
        );
        $cleared = $api->collections->setRoom(
            $s->owner,
            $schedule->id,
            expectedVersion: $room->version,
            location: $location->id,
            remove: true,
        );
        self::assertSame('3', $cleared->version);
        self::assertSame('Invented room', $this->services->locations()->get($s->owner, $location->id)->details->label);
        $moderator = $s->editor('VersionModerator', ['moderation.hold', 'moderation.release']);
        $moderation = $this->services->moderation();
        $currentEventVersion = $s->version($event->id);
        $held = $moderation->hold(
            $moderator,
            $event->id,
            expectedVersion: $currentEventVersion,
            reason: 'Invented hold',
        );
        $released = $moderation->release(
            $moderator,
            $event->id,
            expectedVersion: $held->version,
            reason: 'Invented release',
        );
        self::assertSame((string) ((int) $currentEventVersion + 2), $released->version);
        $calendar = $s->calendar('named-discovery');
        $featured = $moderation->setDiscoveryEligibility(
            $s->admin,
            $calendar->id,
            expectedVersion: $calendar->version,
            eligible: true,
            reason: 'Invented discovery choice',
        );
        self::assertSame('2', $featured->version);
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->services = new CoreServices($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
