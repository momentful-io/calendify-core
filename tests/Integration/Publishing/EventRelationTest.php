<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use DomainException;
use PHPUnit\Framework\TestCase;

final class EventRelationTest extends TestCase
{
    private PublicationScenario $s;

    public function testOwnStandaloneEventsHaveMultipleDirectedTargetsAndChangedOnlyAtomicReplacements(): void
    {
        $s = $this->s;
        $entries = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $source = $s->event('source');
        $targets = [];
        foreach (['one', 'two'] as $slug) {
            $targets[] = $entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Target ' . $slug,
                    $slug,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-02'),
                ),
            )->id;
        }
        $patch = EntryPatch::in('en')->withTitle('Linked source')->withRelations(
            new EventRelations(['follow-up' => $targets, 'substitute' => [$targets[0]]]),
        );
        $write = $entries->update($s->owner, $source->id, '1', $patch);
        self::assertSame('2', $write->version);
        $view = $entries->get(null, $source->id);
        self::assertNotNull($view);
        self::assertSame('Linked source', $view->title);
        self::assertCount(2, $view->relations['follow-up']);
        self::assertCount(1, $view->relations['substitute']);
        self::assertSame('2', $entries->update($s->owner, $source->id, '2', $patch)->version);
        $entries->update(
            $s->owner,
            $source->id,
            '2',
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => []])),
        );
        $view = $entries->get(null, $source->id);
        self::assertNotNull($view);
        self::assertArrayNotHasKey('follow-up', $view->relations);
        self::assertCount(1, $view->relations['substitute']);
        self::assertSame([], $entries->get(null, $targets[0])?->relations);
    }

    public function testInvalidTimeOrHiddenTargetRollsBackOtherFieldsAndDoesNotDiscloseTargets(): void
    {
        $s = $this->s;
        $entries = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $source = $s->event('source');
        $early = $s->event('not-later');
        try {
            $entries->update(
                $s->owner,
                $source->id,
                '1',
                EntryPatch::in('en')->withTitle('Must roll back')->withRelations(
                    new EventRelations(['follow-up' => [$early->id]]),
                ),
            );
            self::fail('Equal starts must refuse the whole object update.');
        } catch (DomainException $failure) {
            self::assertSame('relation.later_start_required', $failure->getMessage());
        }
        self::assertSame('1', $s->version($source->id));
        self::assertSame('Invented event', $entries->get(null, $source->id)?->title);
        $hidden = $entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Private target',
                'hidden',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $entries->update(
            $s->owner,
            $source->id,
            '1',
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => [$hidden->id]])),
        );
        self::assertSame([], $entries->get(null, $source->id)?->relations);
        self::assertSame(
            (string) $hidden->id,
            (string) $entries->get($s->owner, $source->id)?->relations['follow-up'][0]->id,
        );
    }

    public function testRelatedPagesTraverseOnlyVisibleTargetsAndPredecessorsWithCurrentDates(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $entries = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('r', 32)))->entries;
        $source = $s->event('source');
        $privateSource = $s->event('private-source', 'private');
        $targets = [];
        foreach (['one' => '2026-11-04', 'two' => '2026-11-02', 'three' => '2026-11-03'] as $slug => $date) {
            $targets[] = $entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Related ' . $slug,
                    $slug,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date($date),
                ),
            )->id;
        }
        $entries->update(
            $s->owner,
            $source->id,
            '1',
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => $targets])),
        );
        $entries->update(
            $s->owner,
            $privateSource->id,
            '1',
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => [$targets[0]]])),
        );
        $first = $entries->related(null, $source->id, 'follow-up', limit: 2);
        self::assertCount(2, $first->items);
        self::assertNotNull($first->nextCursor);
        self::assertSame('2026-11-02', $first->items[0]->firstAppointment?->startDate);
        $last = $entries->related(null, $source->id, 'follow-up', cursor: $first->nextCursor, limit: 2);
        self::assertCount(1, $last->items);
        self::assertNull($last->nextCursor);
        $actual = array_map(static fn($item): string => (string) $item->id, [...$first->items, ...$last->items]);
        $expected = array_map(strval(...), [$targets[1], $targets[2], $targets[0]]);
        self::assertSame($expected, $actual);
        try {
            $entries->related(null, $source->id, 'substitute', cursor: $first->nextCursor, limit: 2);
            self::fail('A follow-up continuation cannot select another relation scope.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.context_changed', $failure->getMessage());
        }

        $reverse = $entries->related(null, $targets[0], 'follow-up', incoming: true);
        self::assertSame([(string) $source->id],
            array_map(static fn($item): string => (string) $item->id, $reverse->items));
        self::assertNull($reverse->nextCursor);
        self::assertCount(2, $entries->related($s->owner, $targets[0], 'follow-up', incoming: true)->items);
        $entries->update($s->owner, $targets[0], '1', EntryPatch::in('en')->withVisibility('private'));
        self::assertCount(2, $entries->related(null, $source->id, 'follow-up')->items);
        self::assertCount(3, $entries->related($s->owner, $source->id, 'follow-up')->items);
        $connection = SyntheticDatabase::connect();
        try {
            $restrictedFactory = new CoreFactory(
                $connection, $s->accounts->clock, configuration: new CoreConfiguration(
                    capabilities: new CoreCapabilities(directory: false),
                ),
            );
            $restricted = $restrictedFactory->resources(
                catalogue: $restrictedFactory->catalogueReader(
                    str_repeat('r', 32),
                ),
            )->entries;
            self::assertCount(2, $restricted->related(null, $source->id, 'follow-up')->items);
        } finally {
            $connection->close();
        }
    }

    public function testRelatedReadDoesNotExposeAHiddenRootThroughItsPublicTargets(): void
    {
        $s = $this->s;
        $source = $s->event('private-source', 'private');
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $entries = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('r', 32)))->entries;
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('resource.not_found');
        $entries->related(null, $source->id, 'follow-up');
    }

    public function testChoicesUseOwnerFrontiersAndKeepProspectiveTimeEditsPossible(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('c', 32)));
        $source = $s->event('source');
        $equal = $s->event('equal');
        $later = $api->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Later choice',
                'later',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $s->calendar();
        $page = $api->entries->relationChoices($s->owner, $source->id, new CatalogueQuery(sort: 'date', pageSize: 1));
        self::assertTrue($page->previewAvailable);
        self::assertSame([], $page->current);
        self::assertSame('1', $page->version);
        self::assertSame(2, $page->choices->total);
        self::assertSame((string) $equal->id, (string) $page->choices->items[0]->id);
        self::assertNotNull($page->choices->nextCursor);
        $next = $api->entries->relationChoices(
            $s->owner,
            $source->id,
            new CatalogueQuery(sort: 'date', pageSize: 1, cursor: $page->choices->nextCursor),
        );
        self::assertSame((string) $later->id, (string) $next->choices->items[0]->id);
        self::assertNull($next->choices->nextCursor);
        self::assertTrue($api->editorial->item($s->owner, $source->id)->canEditRelations);
        // The chooser must not exclude a valid target for a pending earlier source time.
        $api->entries->update(
            $s->owner,
            $source->id,
            '1',
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-10-31'))->withRelations(
                new EventRelations(['follow-up' => [$equal->id]]),
            ),
        );
        $state = $api->entries->relationChoices($s->owner, $source->id, new CatalogueQuery('Invented', sort: 'date'));
        self::assertSame((string) $equal->id, (string) $state->current['follow-up'][0]->id);
        self::assertSame('2', $state->version);
    }

    public function testPrivateMainCannotDiscloseItsOtherReadableEventsThroughChoices(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('c', 32)));
        $source = $s->event('source');
        $other = $s->accounts->active('OtherOwner', 'other-owner@example.invalid');
        InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock])->assign(
            $s->admin,
            $other->id,
            $s->role('calendify.provider'),
            TestAccounts::roleVersionFor($s->connection, $s->role('calendify.provider')),
            RoleScope::global(),
        );
        $other = $s->accounts->login->password('OtherOwner', TestAccounts::PASSWORD, $s->accounts->address);
        $publisher = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->createManaged(
            $other,
            'Other publishing space',
        )->id;
        $calendar = $api->collections->create(
            $other,
            new PublicationDraft(
                $publisher, 'calendify.calendar', 'en', 'Shared public main', 'main',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        $target = $api->entries->create(
            $other,
            new PublicationDraft(
                $publisher,
                'calendify.event',
                'en',
                'Other public event',
                'other',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        foreach ([$source->id, $target->id] as $id) {
            $api->collections->attach(
                $other,
                Identity::create(),
                new MembershipDraft($calendar->id, $id),
                $s->version($calendar->id),
            );
        }
        $api->entries->update(
            $s->owner,
            $source->id,
            $s->version($source->id),
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $api->entries->update(
            $other,
            $target->id,
            $s->version($target->id),
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $query = new CatalogueQuery();
        self::assertSame([(string) $target->id],
            array_map(static fn($item): string => (string) $item->id,
                $api->entries->relationChoices($s->owner, $source->id, $query)->choices->items));
        $api->collections->update(
            $other,
            $calendar->id,
            $s->version($calendar->id),
            CollectionPatch::in('en')->withVisibility('private'),
        );
        self::assertNotNull($api->entries->get($s->owner, $target->id));
        self::assertSame([], $api->entries->relationChoices($s->owner, $source->id, $query)->choices->items);
        $api->collections->update(
            $other,
            $calendar->id,
            $s->version($calendar->id),
            CollectionPatch::in('en')->withVisibility('public'),
        );
        self::assertCount(1, $api->entries->relationChoices($s->owner, $source->id, $query)->choices->items);
    }

    public function testRelationChoicesDoNotTurnEditorGrantsIntoOwnership(): void
    {
        $s = $this->s;
        $source = $s->event('source');
        $editor = $s->editor('Editor', ['event.manage', 'event.link.edit']);
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('c', 32)));
        self::assertFalse($api->editorial->item($editor, $source->id)->canEditRelations);
        $this->expectException(AuthorizationDenied::class);
        $api->entries->relationChoices($editor, $source->id, new CatalogueQuery());
    }

    public function testLinkEndpointsHaveRestrictedReferencesAndCannotBeDeletedWhileUsed(): void
    {
        $s = $this->s;
        SyntheticDatabase::assertMigrations($s->connection);
        $source = $s->event('source');
        $target = $s->event('target');
        $s->connection->insert(
            'publication_link',
            [
                'from_id' => $s->internal($source->id),
                'to_id' => $s->internal($target->id),
                'relation_key' => 'follow-up',
                'settings' => EventRelations::settings('follow-up'),
            ],
        );
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication_link'));
        self::assertSame(['RESTRICT', 'RESTRICT'],
            $s->connection->fetchFirstColumn(
                "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='publication_link' ORDER BY CONSTRAINT_NAME",
            ));
        $s->connection->delete('time_rule', ['content_id' => $s->internal($target->id)]);
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $s->connection->delete('publication', ['id' => $s->internal($target->id)]);
    }

    public function testLaterTimeChangesKeepRelationsAndReturnWarningsWithoutBlockingOtherEdits(): void
    {
        $s = $this->s;
        $entries = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $source = $s->event('source');
        $target = $entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Target',
                'target',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $selection = new EventRelations(['follow-up' => [$target->id]]);
        $entries->update($s->owner, $source->id, '1', EntryPatch::in('en')->withRelations($selection));
        $write = $entries->update(
            $s->owner,
            $target->id,
            '1',
            EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-10-31')),
        );
        self::assertSame(['relation.time_order_changed'], $write->warnings);
        self::assertSame('2', $s->version($source->id));
        self::assertSame(
            (string) $target->id,
            (string) $entries->get(null, $source->id)?->relations['follow-up'][0]->id,
        );
        $entries->update(
            $s->owner,
            $source->id,
            '2',
            EntryPatch::in('en')->withTitle('Still editable')->withRelations($selection),
        );
        self::assertSame('Still editable', $entries->get(null, $source->id)?->title);
        $view = $entries->get($s->owner, $target->id);
        self::assertNotNull($view);
        $write = $entries->update(
            $s->owner,
            $target->id,
            $view->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-10-30'),
                series: Identity::fromString(
                    (string) $view->rules[0]['id'],
                ),
            ),
        );
        self::assertSame(['relation.time_order_changed'], $write->warnings);
        self::assertCount(1, $entries->get(null, $source->id)?->relations['follow-up'] ?? []);
    }

    public function testTargetOnlyDeleterRemovesTheLinkWithoutReceivingAuthorityOverItsSource(): void
    {
        $s = $this->s;
        $entries = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->entries;
        $source = $s->event('source');
        $target = $entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Target',
                'target',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        $entries->update(
            $s->owner,
            $source->id,
            '1',
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => [$target->id]])),
        );
        $before = $entries->get($s->owner, $source->id);
        self::assertNotNull($before);
        $deleter = $s->accounts->active('Deleter', 'deleter@example.invalid');
        $role = $s->accounts->role(['publication.delete']);
        $roleId = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock])->assign(
            $s->admin,
            $deleter->id,
            $roleId,
            TestAccounts::roleVersionFor($s->connection, $roleId),
            RoleScope::publication($target->id),
        );
        $deleter = $s->accounts->login->password('Deleter', TestAccounts::PASSWORD, $s->accounts->address);
        $plan = $entries->planDeletion($deleter, $target->id);
        self::assertSame([], $plan->plan->parents);
        self::assertSame([], $plan->plan->clearMain);
        $entries->deleteOne($deleter, $target->id, $plan->plan->targets[(string) $target->id]);
        self::assertNull($entries->get(null, $target->id));
        $after = $entries->get($s->owner, $source->id);
        self::assertNotNull($after);
        self::assertSame($before->title, $after->title);
        self::assertSame($before->payload, $after->payload);
        self::assertSame($before->rules, $after->rules);
        self::assertSame([], $after->relations);
        self::assertSame('3', $after->version);
        // Removing the target-scoped grant also invalidates its old authenticated binding.
        $deleter = $s->accounts->login->password('Deleter', TestAccounts::PASSWORD, $s->accounts->address);
        $this->expectException(AuthorizationDenied::class);
        $entries->currentVersion($deleter, $source->id);
    }

    public function testAnEditorGrantDoesNotReplaceGenuineSourceOwnership(): void
    {
        $source = $this->s->event('source');
        $editor = $this->s->editor('Editor', ['event.manage', 'event.link.edit']);
        $entries = (new CoreFactory($this->s->connection, $this->s->accounts->clock))->resources()->entries;
        $this->expectException(AuthorizationDenied::class);
        $entries->update(
            $editor,
            $source->id,
            '1',
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => []])),
        );
    }

    public function testAnotherOwnersEventRequiresTheSameNonNullMainCollection(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('c', 32)));
        $source = $s->event('source');
        $other = $s->accounts->active('OtherOwner', 'other-owner@example.invalid');
        $roles = InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock]);
        $roles->assign(
            $s->admin,
            $other->id,
            $s->role('calendify.provider'),
            TestAccounts::roleVersionFor($s->connection, $s->role('calendify.provider')),
            RoleScope::global(),
        );
        $other = $s->accounts->login->password('OtherOwner', TestAccounts::PASSWORD, $s->accounts->address);
        $publisher = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->createManaged(
            $other,
            'Other publishing space',
        )->id;
        $target = $api->entries->create(
            $other,
            new PublicationDraft(
                $publisher,
                'calendify.event',
                'en',
                'Other event',
                'other',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-02'),
            ),
        );
        self::assertSame([],
            $api->entries->relationChoices($s->owner, $source->id, new CatalogueQuery())->choices->items);
        $selection = new EventRelations(['follow-up' => [$target->id]]);
        try {
            $api->entries->update($s->owner, $source->id, '1', EntryPatch::in('en')->withRelations($selection));
            self::fail('Two standalone events do not share a main collection.');
        } catch (AuthorizationDenied) {
            self::assertSame('1', $s->version($source->id));
        }
        $calendar = $s->calendar('shared');
        // A real scoped editing grant permits establishing Main, without transferring ownership.
        $role = $s->accounts->role(['event.manage', 'event.link.edit']);
        $roleId = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $roles->assign(
            $s->admin,
            $s->owner->id,
            $roleId,
            TestAccounts::roleVersionFor($s->connection, $roleId),
            RoleScope::publication($target->id),
        );
        $actor = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        foreach ([$source->id, $target->id] as $id) {
            $api->collections->attach(
                $actor,
                Identity::create(),
                new MembershipDraft($calendar->id, $id),
                $s->version($calendar->id),
            );
            $api->entries->update(
                $actor,
                $id,
                $s->version($id),
                EntryPatch::in('en')->withMainCollection($calendar->id),
            );
        }
        $own = $factory->catalogueReader(str_repeat('synthetic-relation-key-', 3))->read(
            $actor,
            new CatalogueQuery(kind: 'content', type: 'calendify.event', personal: 'owned'),
        );
        self::assertSame([(string) $source->id],
            array_map(static fn($item): string => (string) $item->id, $own->items),
        );
        $choices = $api->entries->relationChoices($actor, $source->id, new CatalogueQuery());
        self::assertSame([(string) $target->id],
            array_map(static fn($item): string => (string) $item->id, $choices->choices->items));
        $api->entries->update(
            $actor,
            $source->id,
            $s->version($source->id),
            EntryPatch::in('en')->withRelations($selection),
        );
        self::assertSame(
            (string) $target->id,
            (string) $api->entries->get(null, $source->id)?->relations['follow-up'][0]->id,
        );
        $api->entries->update(
            $other,
            $target->id,
            $s->version($target->id),
            EntryPatch::in('en')->withVisibility('private'),
        );
        $hidden = $api->entries->relationChoices($actor, $source->id, new CatalogueQuery());
        self::assertFalse($hidden->previewAvailable);
        self::assertSame([], $hidden->current);
        self::assertSame([], $hidden->choices->items);
        $api->entries->update(
            $other,
            $target->id,
            $s->version($target->id),
            EntryPatch::in('en')->withVisibility('public'),
        );
        $api->entries->update(
            $actor,
            $target->id,
            $s->version($target->id),
            EntryPatch::in('en')->withoutMainCollection(),
        );
        $this->expectException(AuthorizationDenied::class);
        $api->entries->update(
            $actor,
            $source->id,
            $s->version($source->id),
            EntryPatch::in('en')->withRelations(new EventRelations(['substitute' => [$target->id]])),
        );
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
