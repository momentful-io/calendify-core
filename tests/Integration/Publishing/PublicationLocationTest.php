<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PublicationLocationTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;

    public function testInlineCreateReuseAndReplacementDoNotMutateAnotherEventAddress(): void
    {
        $api = $this->factory->resources()->entries;
        $first = $api->create(
            $this->scenario->owner,
            new PublicationDraft(
                $this->scenario->publisher,
                'calendify.event',
                'en',
                'Address event',
                'address-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                body: 'Keep description',
                location: $this->details(),
            ),
        );
        $place = $api->get(null, $first->id)?->location;
        self::assertNotNull($place);
        self::assertSame('01234', $place->details->postalCode);
        self::assertSame('DE', $place->details->country?->value);
        $second = $this->scenario->event();
        $api->update($this->scenario->owner, $second->id, '1', EntryPatch::in('en')->withExistingLocation($place->id));
        self::assertEquals($place, $api->get(null, $second->id)?->location);
        $api->update(
            $this->scenario->owner,
            $first->id,
            '1',
            EntryPatch::in('en')->withLocation(new LocationDetails('Replacement')),
        );
        self::assertSame('Replacement', $api->get(null, $first->id)?->location?->details->label);
        self::assertEquals($place, $api->get(null, $second->id)?->location);
        self::assertSame('Keep description', $api->get(null, $first->id)?->body);
        $api->update($this->scenario->owner, $first->id, '2', EntryPatch::in('en')->withoutLocation());
        self::assertNull($api->get(null, $first->id)?->location);
        self::assertSame(
            'Invented city',
            $this->scenario->connection->fetchOne('SELECT city FROM location WHERE public_uuid=?', [$place->id->bytes()],
            ),
        );
    }

    private function details(): LocationDetails
    {
        return new LocationDetails(
            'Synthetic hall',
            'Example road 2',
            '01234',
            'Invented city',
            country: new CountryCode('DE'),
        );
    }

    public function testIndependentFieldAndReuseAuthorityAndPrivateReadRemainDistinct(): void
    {
        $api = $this->factory->resources()->entries;
        $catalog = $this->factory->locations();
        $place = $catalog->create($this->scenario->owner, $this->scenario->publisher, $this->details());
        $private = $this->scenario->event(visibility: 'private');
        $manager = $this->scenario->editor('Manager', ['event.manage']);
        $this->reject(
            fn() => $api->update($manager, $private->id, '1', EntryPatch::in('en')->withLocation($this->details())),
            'access.denied',
        );
        $blind = $this->scenario->editor('Blind', ['event.manage', 'event.location.edit']);
        $this->reject(
            fn() => $api->update($blind, $private->id, '1', EntryPatch::in('en')->withExistingLocation($place->id)),
            'access.denied',
        );
        $this->reject(fn() => $catalog->get($blind, $place->id), 'access.denied');
        self::assertSame(
            '2',
            $api->update(
                $blind,
                $private->id,
                '1',
                EntryPatch::in('en')->withLocation(new LocationDetails('Blind authored place')),
            )->version,
        );
        self::assertNull($api->get($blind, $private->id));
        self::assertSame(
            'Blind authored place',
            $api->get($this->scenario->owner, $private->id)?->location?->details->label,
        );
        $this->reject(fn() => $api->update($blind, $private->id, '1', EntryPatch::in('en')->withoutLocation()),
            'write.precondition_failed');
        self::assertSame(2, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM location'));
    }

    private function reject(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected ' . $code);
        } catch (InvalidArgumentException|DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testCatalogueCasAndReferenceGuardsPreserveUsedLocation(): void
    {
        $catalog = $this->factory->locations();
        $place = $catalog->create($this->scenario->owner, $this->scenario->publisher, $this->details());
        $updated = $catalog->update(
            $this->scenario->owner,
            $place->id,
            '1',
            new LocationDetails('Revised unused place'),
        );
        self::assertSame('2', $updated->version);
        $this->reject(fn() => $catalog->delete($this->scenario->owner, $place->id, '1'), 'write.precondition_failed');
        $event = $this->scenario->event();
        $this->factory->resources()->entries->update(
            $this->scenario->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withExistingLocation($place->id),
        );
        $shared = $catalog->update(
            $this->scenario->owner,
            $place->id,
            '2',
            new LocationDetails('Corrected shared place'),
        );
        self::assertSame('3', $shared->version);
        self::assertEquals($shared, $this->factory->resources()->find(null, $event->id)?->location);
        $this->reject(fn() => $catalog->delete($this->scenario->owner, $place->id, '2'), 'write.precondition_failed');
        $this->reject(fn() => $catalog->delete($this->scenario->owner, $place->id, '3'), 'location.in_use');
        $this->factory->resources()->entries->update(
            $this->scenario->owner,
            $event->id,
            '2',
            EntryPatch::in('en')->withoutLocation(),
        );
        $catalog->delete($this->scenario->owner, $place->id, '3');
        $this->reject(fn() => $catalog->get($this->scenario->owner, $place->id), 'resource.not_found');
    }

    public function testReferenceCannotCrossPublisherEvenWhenTheActorManagesBoth(): void
    {
        $otherPublisher = $this->factory->resources()->accounts->createManaged(
            $this->scenario->owner,
            'Another synthetic publisher',
        )->id;
        $place = $this->factory
            ->locations()->create(
                $this->scenario->owner,
                $otherPublisher,
                new LocationDetails('Other publisher private place'),
            );
        $event = $this->scenario->event();
        $api = $this->factory->resources()->entries;
        $this->reject(
            fn() => $api->update(
                $this->scenario->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withExistingLocation($place->id),
            ),
            'resource.not_found',
        );
        self::assertSame('1', $this->scenario->version($event->id));
        self::assertNull($api->get(null, $event->id)?->location);
    }

    public function testCatalogueUsesBoundedUuidKeysetsAndNeverCrossesPublisher(): void
    {
        $catalog = $this->factory->locations();
        $expected = [];
        foreach (['First', 'Second', 'Third'] as $name) {
            $expected[] = (string) $catalog->create(
                $this->scenario->owner,
                $this->scenario->publisher,
                new LocationDetails($name),
            )->id;
        }
        $other = $this->factory->resources()->accounts->createManaged(
            $this->scenario->owner,
            'Separate location publisher',
        )->id;
        $catalog->create($this->scenario->owner, $other, new LocationDetails('Must not be included'));
        $seen = [];
        $after = null;
        do {
            $page = $catalog->catalogue($this->scenario->owner, $this->scenario->publisher, $after, 1);
            self::assertTrue($page->canManage);
            self::assertCount(1, $page->items);
            self::assertEquals($this->scenario->publisher, $page->items[0]->publisher);
            $seen[] = (string) $page->items[0]->id;
            $after = $page->nextAfter;
            self::assertLessThanOrEqual(3, \count($seen));
        } while (null !== $after);
        sort($expected);
        self::assertSame($expected, $seen);
        self::assertSame([],
            $catalog->catalogue(
                $this->scenario->owner,
                $this->scenario->publisher,
                Identity::fromString($seen[2]),
                100,
            )->items);
        foreach ([0, 101] as $limit) {
            $this->reject(
                fn() => $catalog->catalogue($this->scenario->owner, $this->scenario->publisher, limit: $limit),
                'location.invalid_page_size',
            );
        }
    }

    public function testCatalogueUseAndManageCapabilitiesAreCurrentAndDistinct(): void
    {
        $catalog = $this->factory->locations();
        $place = $catalog->create($this->scenario->owner, $this->scenario->publisher, $this->details());
        $user = $this->scenario->editor('LocationUser', ['location.use']);
        $manager = $this->scenario->editor('LocationManager', ['location.manage']);
        $blind = $this->scenario->editor('NoLocationAccess', ['event.manage']);
        $page = $catalog->catalogue($user, $this->scenario->publisher);
        self::assertFalse($page->canManage);
        self::assertEquals([$place], $page->items);
        $this->reject(fn() => $catalog->catalogue($blind, $this->scenario->publisher), 'access.denied');
        $this->reject(fn() => $catalog->editing($user, $place->id), 'access.denied');
        self::assertTrue($catalog->catalogue($manager, $this->scenario->publisher)->canManage);
        self::assertEquals($place, $catalog->editing($manager, $place->id));
        $other = $this->factory->resources()->accounts->createManaged(
            $this->scenario->owner,
            'Outside location scope',
        )->id;
        $this->reject(fn() => $catalog->catalogue($manager, $other), 'access.denied');
        // Remove only this fixture role, then repeat the real operation with the same actor.
        $internal = $this->scenario->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$manager->id->bytes()],
        );
        $this->scenario->connection->executeStatement('DELETE FROM role_assignment WHERE account_id=?', [$internal]);
        $this->reject(fn() => $catalog->catalogue($manager, $this->scenario->publisher), 'access.denied');
        $this->reject(fn() => $catalog->editing($manager, $place->id), 'access.denied');
    }

    public function testNativeEditPreflightAcceptsSupportedUsedReferencesAndPreservesCurrentDetails(): void
    {
        $catalog = $this->factory->locations();
        $place = $catalog->create($this->scenario->owner, $this->scenario->publisher, $this->details());
        $event = $this->scenario->event();
        $api = $this->factory->resources()->entries;
        $api->update($this->scenario->owner, $event->id, '1', EntryPatch::in('en')->withExistingLocation($place->id));
        self::assertEquals($place, $catalog->editing($this->scenario->owner, $place->id));
        self::assertEquals($place, $catalog->catalogue($this->scenario->owner, $this->scenario->publisher)->items[0]);
        $api->update($this->scenario->owner, $event->id, '2', EntryPatch::in('en')->withoutLocation());
        self::assertEquals($place, $catalog->editing($this->scenario->owner, $place->id));
    }

    public function testPublicationChoicesDerivePublisherAndRequireManageFieldAndReuseAuthority(): void
    {
        $catalog = $this->factory->locations();
        $place = $catalog->create($this->scenario->owner, $this->scenario->publisher, $this->details());
        $event = $this->scenario->event(visibility: 'private');
        $allowed = $this->scenario->editor('AllowedReuse', ['event.manage', 'event.location.edit', 'location.use']);
        $useOnly = $this->scenario->editor('UseOnly', ['location.use']);
        $fieldOnly = $this->scenario->editor('FieldOnly', ['event.manage', 'event.location.edit']);
        $noField = $this->scenario->editor('MissingField', ['event.manage', 'location.use']);
        foreach ([$useOnly, $fieldOnly, $noField] as $index => $actor) {
            $this->reject(fn() => $catalog->forPublication($actor, $event->id),
                1 === $index ? 'access.denied' : 'resource.not_found');
        }
        $page = $catalog->forPublication($allowed, $event->id, limit: 1);
        self::assertEquals($this->scenario->publisher, $page->publisher);
        self::assertEquals([$place], $page->items);
        self::assertFalse($page->canManage);
        self::assertNull($page->nextAfter);
        $this->reject(fn() => $catalog->forPublication($allowed, $event->id, limit: 101), 'location.invalid_page_size');
        $calendar = $this->scenario->calendar();
        $this->reject(fn() => $catalog->forPublication($this->scenario->owner, $calendar->id),
            'publication.location_not_supported');
        $other = $this->factory->resources()->accounts->createManaged(
            $this->scenario->owner,
            'Other chooser publisher',
        )->id;
        $catalog->create($this->scenario->owner, $other, new LocationDetails('Unrelated catalogue place'));
        self::assertEquals([$place], $catalog->forPublication($allowed, $event->id)->items);
        $roleKey = (string) $this->scenario->connection->fetchOne(
            'SELECT r.role_key FROM role r JOIN role_assignment a ON a.role_id=r.id WHERE a.account_id=?',
            [$this->scenario->accounts->internal($allowed)],
        );
        $rules = FixturePolicies::roles($this->scenario->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define($roleKey, ['event.manage', 'location.use']);
        $this->reject(fn() => $catalog->forPublication($allowed, $event->id), 'resource.not_found');
        self::assertEquals([$place], $catalog->catalogue($allowed, $this->scenario->publisher)->items);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
