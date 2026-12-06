<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use DomainException;
use PHPUnit\Framework\TestCase;

final class AggregatePatchTest extends TestCase
{
    private PublicationScenario $s;

    public function testGroupedTextTimeCategoriesPeopleMainAndPolicyAdvanceTheAggregateOnceAndKeepSeriesIdentity(): void
    {
        $services = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $api = $services->resources();
        $event = $this->s->event();
        $calendar = $this->s->calendar();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        $category = $services
            ->categories()->create(
                $this->s->owner,
                $this->s->publisher,
                new CategoryDetails('grouped', 'Grouped category'),
            );
        $person = $services
            ->people()->create(
                $this->s->owner,
                $this->s->publisher,
                new PersonDetails('Grouped person', 'Synthetic public biography'),
            );
        $series = (string) $this->s->connection->fetchOne(
            'SELECT public_uuid FROM time_rule WHERE content_id=?',
            [$this->s->internal($event->id)],
        );
        $payload = $api->entries->get($this->s->owner, $event->id)?->payload;
        $patch = EntryPatch::in('en')->withTitle('Grouped title')->withSummary('Grouped summary')->withCategories(
            new CategorySelection([$category->id]),
        )->withPeople(new PeopleSelection([new PersonAssignment($person->id)]))->withFixedTime(
            FixedTimeDefinition::date('2026-12-01'),
            series: Identity::fromBytes($series),
        )->withMainCollection($calendar->id)->withInheritanceMode('locked')->withVisibility('registered');
        $saved = $api->entries->update($this->s->owner, $event->id, $event->version, $patch);
        self::assertSame('2', $saved->version);
        $view = $api->entries->get($this->s->owner, $event->id);
        self::assertNotNull($view);
        self::assertSame('Grouped title', $view->title);
        self::assertSame('Grouped summary', $view->summary);
        self::assertEquals([$category->id], array_column($view->categories, 'id'));
        self::assertEquals([$person->id],
            array_map(static fn($participant) => $participant->person->id, $view->people),
        );
        self::assertSame($payload, $view->payload);
        self::assertSame(
            $series,
            $this->s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->s->internal($event->id)],
            ),
        );
        self::assertSame(
            'locked',
            $this->s->connection->fetchOne(
                'SELECT visibility_inheritance FROM publication WHERE id=?',
                [$this->s->internal($event->id)],
            ),
        );
        self::assertSame(
            $this->s->internal($calendar->id),
            (string) $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$this->s->internal($event->id)],
            ),
        );
        self::assertSame('2', $api->entries->update($this->s->owner, $event->id, $saved->version, $patch)->version);
    }

    public function testUnauthorizedAssignmentRollsBackEarlierTextAndSameSelectionStillRequiresReusePermission(): void
    {
        $services = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $api = $services->resources();
        $event = $this->s->event();
        $category = $services
            ->categories()->create(
                $this->s->owner,
                $this->s->publisher,
                new CategoryDetails('guarded', 'Guarded category'),
            );
        $editor = $this->s->accounts->active('FieldEditor', 'field-editor@example.invalid');
        $role = $this->s->accounts->role(['event.manage']);
        $this->s->accounts->grant($editor, $role, $this->s->publisher);
        try {
            $api->entries->update(
                $editor,
                $event->id,
                $event->version,
                EntryPatch::in('en')->withTitle('Must roll back')->withCategories(new CategorySelection([$category->id]),
                ),
            );
            self::fail('Missing category field grant');
        } catch (AuthorizationDenied $e) {
            self::assertSame('event.categories.edit', $e->action);
            self::assertSame(['categories'], $e->fields);
        }
        self::assertSame('Invented event', $api->entries->get($this->s->owner, $event->id)?->title);
        self::assertSame('1', $this->s->version($event->id));
        $saved = $api->entries->update(
            $this->s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
        );
        $this->s->accounts->grant($editor, $this->s->accounts->role(['event.categories.edit']), $this->s->publisher);
        try {
            $api->entries->update(
                $editor,
                $event->id,
                $saved->version,
                EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
            );
            self::fail('Equal selection must not bypass category.use');
        } catch (AuthorizationDenied $e) {
            self::assertSame('category.use', $e->action);
            self::assertSame(['categories'], $e->fields);
        }
        self::assertSame($saved->version, $this->s->version($event->id));
    }

    public function testInvalidMainReferenceRollsBackTheWholePatchAndExplicitClearUsesTheSameAggregateVersion(): void
    {
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $event = $this->s->event();
        $calendar = $this->s->calendar();
        try {
            $api->entries->update(
                $this->s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withTitle('Must roll back')->withMainCollection($calendar->id),
            );
            self::fail('Main requires an existing membership');
        } catch (DomainException $e) {
            self::assertSame('membership.main_requires_membership', $e->getMessage());
        }
        self::assertSame('Invented event', $api->entries->get($this->s->owner, $event->id)?->title);
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        $saved = $api->entries->update(
            $this->s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withTitle('Grouped Main')->withMainCollection($calendar->id),
        );
        self::assertSame('2', $saved->version);
        $cleared = $api->entries->update(
            $this->s->owner,
            $event->id,
            $saved->version,
            EntryPatch::in('en')->withoutMainCollection()->withSummary('Cleared explicitly'),
        );
        self::assertSame('3', $cleared->version);
        self::assertNull(
            $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$this->s->internal($event->id)],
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
