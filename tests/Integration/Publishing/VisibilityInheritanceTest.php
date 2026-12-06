<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\MainCollectionWrites;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\RepeatableCollectionType;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception;
use PHPUnit\Framework\TestCase;

final class VisibilityInheritanceTest extends TestCase
{
    private PublicationScenario $s;
    private RecordingOperationLogger $logs;
    private PublicationEdits $edits;

    public function testFollowMainAndLockedOverrideDoNotChangeLifecycleOrTime(): void
    {
        $parent = $this->s->calendar(visibility: 'private')->id;
        $child = $this->s->event()->id;
        $digest = $this->s->connection->fetchOne('SELECT temporal_digest FROM time_rule');
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        $this->main($parent, $child);
        self::assertSame('private', $this->audience($child));
        self::assertNull($this->s->publications->get(null, $child));
        $this->audienceWrite($parent, 'registered');
        self::assertSame('registered', $this->audience($child));
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $this->audienceWrite($parent, 'public');
        self::assertSame('registered', $this->audience($child));
        self::assertSame(
            'published',
            $this->s->connection->fetchOne('SELECT state FROM publication WHERE id=?', [$this->s->internal($child)]),
        );
        self::assertSame($digest, $this->s->connection->fetchOne('SELECT temporal_digest FROM time_rule'));
        self::assertNotEmpty($this->logs->matching('publication.visibility_inherited', 'success'));
    }

    private function main(Identity $parent, Identity $child, ?TypeRegistry $types = null): void
    {
        $types ??= $this->s->types;
        InjectedServices::make(Memberships::class, [$this->s->connection, $this->s->accounts->clock, $types])->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($parent, $child),
            $this->s->version($parent),
        );
        InjectedServices::make(MainCollectionWrites::class, [$this->s->connection, $this->s->accounts->clock, $types])
            ->set($this->s->owner, $child, $this->s->version($child), $parent);
    }

    private function audience(Identity $id): string
    {
        return (string) $this->s->connection->fetchOne(
            'SELECT visibility FROM publication WHERE id=?',
            [$this->s->internal($id)],
        );
    }

    private function audienceWrite(Identity $id, string $visibility): void
    {
        $this->edits->update(
            $this->s->owner,
            $id,
            $this->s->version($id),
            EntryPatch::in('en')->withVisibility($visibility)->withState('published'),
        );
    }

    public function testPropagatingCollectionCopiesNormalChildrenButKeepsDraftAndHold(): void
    {
        $parent = $this->s->calendar(visibility: 'private')->id;
        $child = $this->s->event(visibility: 'private')->id;
        $this->main($parent, $child);
        $this->s->connection->executeStatement(
            "UPDATE publication SET state='draft',moderation_state='held' WHERE id=?",
            [$this->s->internal($child)],
        );
        $this->edits->update(
            $this->s->owner,
            $parent,
            $this->s->version($parent),
            CollectionPatch::in('en')->withInheritanceMode('normal')->withPropagateVisibility(true),
        );
        $this->audienceWrite($parent, 'public');
        self::assertSame('public', $this->audience($child));
        self::assertSame(['draft', 'held'],
            array_values(
                $this->s->connection->fetchAssociative(
                    'SELECT state,moderation_state FROM publication WHERE id=?',
                    [$this->s->internal($child)],
                ) ?: [],
            ));
        self::assertNull($this->s->publications->get(null, $child));
    }

    public function testUnmodifiableFollowingChildCannotBlockParentAndWarningIsOpaque(): void
    {
        $parent = $this->s->calendar(visibility: 'private')->id;
        $child = $this->s->event(visibility: 'private')->id;
        $this->main($parent, $child);
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        $editor = $this->s->accounts->active('ParentEditor', 'parent-editor@example.invalid');
        $role = $this->s->accounts->role(['calendar.manage', 'collection.publish']);
        $roleId = Identity::fromBytes(
            (string) $this->s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock])->assign(
            $this->s->admin,
            $editor->id,
            $roleId,
            TestAccounts::roleVersionFor($this->s->connection, $roleId),
            RoleScope::publication($parent),
        );
        $editor = $this->s->accounts->login->password(
            'ParentEditor',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        $before = $this->s->version($child);
        $result = $this->edits->update(
            $editor,
            $parent,
            $this->s->version($parent),
            EntryPatch::in('en')->withVisibility('public')->withState('published'),
        );
        self::assertSame(['visibility.inheritance_skipped'], $result->warnings);
        self::assertSame('public', $this->audience($parent));
        self::assertSame('private', $this->audience($child));
        self::assertSame($before, $this->s->version($child));
        self::assertNotNull(
            $this->s->publications->get($this->s->owner, $child),
            'Skipped inheritance cannot remove current explicit child access or make a narrower child unreadable.',
        );
    }

    public function testInheritedAudienceAuditPreservesUnsignedVersionsAbovePhpIntegerRange(): void
    {
        $parent = $this->s->calendar(visibility: 'private')->id;
        $child = $this->s->event(visibility: 'private')->id;
        $this->main($parent, $child);
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        $this->s->connection->executeStatement(
            "UPDATE publication SET version='9223372036854775807',access_version='9223372036854775807' WHERE id=?",
            [$this->s->internal($child)],
        );
        $this->audienceWrite($parent, 'public');
        self::assertSame('9223372036854775808', $this->s->version($child));
        $events = $this->logs->matching('publication.visibility_inherited', 'success');
        $audit = end($events);
        self::assertIsArray($audit);
        self::assertSame('9223372036854775808', $audit['resourceVersion']);
        self::assertSame('9223372036854775808', $audit['accessVersion']);
    }

    public function testForeignPublisherRequiresExplicitOperatorPolicyAndBothCurrentAuthorities(): void
    {
        $parent = $this->s->calendar(visibility: 'public')->id;
        $foreign = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])
            ->createManaged($this->s->owner, 'Other invented owner space')->id;
        $child = $this->s->publications->create(
            $this->s->owner,
            new PublicationDraft(
                $foreign,
                'calendify.event',
                'en',
                'Foreign invented event',
                'foreign',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        )->id;
        $this->main($parent, $child);
        $result = $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        self::assertSame(['visibility.inheritance_skipped'], $result->warnings);
        self::assertSame('private', $this->audience($child));
        $opt = InjectedServices::make(
            PublicationEdits::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types, InheritanceScope::AuthorizedBoth],
        );
        $version = $this->s->version($child);
        $result = $opt->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        self::assertSame([], $result->warnings, 'An identical aggregate patch does not reconcile unchanged fields.');
        self::assertSame($version, $result->version);
        self::assertSame('private', $this->audience($child));
        $opt->update($this->s->owner, $child, $version, EntryPatch::in('en')->withInheritanceMode('normal'));
        $result = $opt->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        self::assertSame(['visibility.inherited'], $result->warnings);
        self::assertSame('public', $this->audience($child));
    }

    public function testSingularMainGuardRejectsStaleInheritedAudienceButLockedChildOverrides(): void
    {
        $parent = $this->s->calendar(visibility: 'private')->id;
        $child = $this->s->event(visibility: 'private')->id;
        $this->main($parent, $child);
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        // Controlled external maintenance deliberately leaves a mismatched stored audience.
        $this->s->connection->executeStatement(
            "UPDATE publication SET visibility='public' WHERE id=?",
            [$this->s->internal($child)],
        );
        self::assertNull($this->s->publications->get(null, $child));
        self::assertNotNull(
            $this->s->publications->get($this->s->owner, $child),
            'Current explicit child private-read grants remain stronger than the optional main observation.',
        );
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        self::assertNotNull($this->s->publications->get(null, $child));
    }

    public function testMainRegisteredAudienceDoesNotBlockACurrentRegisteredReader(): void
    {
        $parent = $this->s->calendar(visibility: 'registered')->id;
        $child = $this->s->event()->id;
        $this->main($parent, $child);
        // Incomplete external editorial maintenance, without changing current item grants.
        $this->s->connection->executeStatement(
            "UPDATE publication SET visibility_inheritance='follow_main' WHERE id=?",
            [$this->s->internal($child)],
        );
        $registered = $this->s->accounts->active('DetailReader', 'detail-reader@example.invalid');
        self::assertNull($this->s->publications->get(null, $child));
        self::assertNotNull($this->s->publications->get($registered, $child));
    }

    public function testUnrelatedMainParentEditCannotBlockAnOtherwiseReadableDetail(): void
    {
        $parent = $this->s->calendar()->id;
        $child = $this->s->event()->id;
        $this->main($parent, $child);
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        $reader = SyntheticDatabase::connect();
        $reader->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        $this->s->connection->beginTransaction();
        try {
            $this->s->connection->executeStatement(
                "UPDATE publication SET slug='uncommitted-main-title-edit' WHERE id=?",
                [$this->s->internal($parent)],
            );
            $view = InjectedServices::make(Publications::class, [$reader, $this->s->accounts->clock, $this->s->types])
                ->get(null, $child);
            self::assertNotNull(
                $view,
                'The optional main consistency check must not introduce a parent write lock dependency.',
            );
            self::assertSame((string) $child, (string) $view->id);
        } finally {
            $this->s->connection->rollBack();
            $reader->close();
        }
    }

    public function testMainSubcollectionUsesSameModelAndPropagatesTransitively(): void
    {
        $types = new TypeRegistry(
            [
                new RepeatableCollectionType(),
                ...array_map(fn($d) => $this->s->types->require($d->key), $this->s->types->definitions()),
            ],
        );
        $publications = InjectedServices::make(
            Publications::class,
            [$this->s->connection, $this->s->accounts->clock, $types],
        );
        $parent = $publications->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'example.repeatable',
                'en',
                'Parent',
                'parent',
                '{"schema":"urn:example:repeatable:1","data":{}}',
                'private',
                'published',
            ),
        )->id;
        $nested = $publications->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'example.repeatable',
                'en',
                'Nested',
                'nested',
                '{"schema":"urn:example:repeatable:1","data":{}}',
                'private',
                'published',
            ),
        )->id;
        $child = $this->s->event(visibility: 'private')->id;
        $this->main($parent, $nested, $types);
        $this->main($nested, $child, $types);
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->s->connection, $this->s->accounts->clock, $types],
        );
        $edits->update(
            $this->s->owner,
            $nested,
            $this->s->version($nested),
            CollectionPatch::in('en')->withInheritanceMode('follow_main')->withPropagateVisibility(true),
        );
        $edits->update(
            $this->s->owner,
            $parent,
            $this->s->version($parent),
            CollectionPatch::in('en')->withInheritanceMode('normal')->withPropagateVisibility(true),
        );
        $edits->update(
            $this->s->owner,
            $parent,
            $this->s->version($parent),
            EntryPatch::in('en')->withVisibility('public')->withState('published'),
        );
        self::assertSame('public', $this->audience($nested));
        self::assertSame('public', $this->audience($child));
    }

    public function testSkippedBroaderChildKeepsItemListRightsAndTheApplicableDetailGuard(): void
    {
        $parent = $this->s->calendar()->id;
        $other = $this->s->calendar('public-list')->id;
        $child = $this->s->event()->id;
        $this->main($parent, $child);
        InjectedServices::make(Memberships::class, [$this->s->connection, $this->s->accounts->clock, $this->s->types])
            ->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($other, $child),
                $this->s->version($other),
            );
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        $editor = $this->s->accounts->active('ParentOnly', 'parent-only@example.invalid');
        $role = $this->s->accounts->role(['calendar.manage', 'collection.publish']);
        $roleId = Identity::fromBytes(
            (string) $this->s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock])->assign(
            $this->s->admin,
            $editor->id,
            $roleId,
            TestAccounts::roleVersionFor($this->s->connection, $roleId),
            RoleScope::publication($parent),
        );
        $editor = $this->s->accounts->login->password(
            'ParentOnly',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        $before = $this->s->version($child);
        $ack = $this->edits->update(
            $editor,
            $parent,
            $this->s->version($parent),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(['visibility.inheritance_skipped'], $ack->warnings);
        self::assertSame('private', $this->audience($parent));
        self::assertSame('public', $this->audience($child));
        self::assertSame($before, $this->s->version($child));
        self::assertNull($this->s->publications->get(null, $child));
        self::assertNotNull($this->s->publications->get($this->s->owner, $child));
        $temporal = InjectedServices::make(
            CalendarOccurrences::class,
            [
                $this->s->connection,
                $this->s->accounts->clock,
                new RuleRegistry([new FixedRuleProvider()]),
                'prepareFixed' => false,
            ],
        );
        $reader = InjectedServices::make(
            CollectionOccurrences::class,
            [
                $temporal,
                $this->s->types,
                new SignedReadCursor($this->s->accounts->clock, str_repeat('synthetic-cursor-', 4)),
            ],
        );
        $page = $reader->read(null, $other, new OccurrenceQuery('2026-11-01', '2026-11-02'));
        self::assertCount(1, $page->items);
        self::assertSame((string) $child, (string) $page->items[0]->publication->id);
    }

    public function testDifferentCreatorWithCurrentPublisherAuthorityCanInherit(): void
    {
        $parent = $this->s->calendar()->id;
        $coeditor = $this->s->editor('Coeditor', ['event.create', 'event.manage', 'event.publish']);
        $child = $this->s->publications->create(
            $coeditor,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Coedited event',
                'coedited',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        )->id;
        $this->main($parent, $child);
        $this->edits->update(
            $this->s->owner,
            $child,
            $this->s->version($child),
            EntryPatch::in('en')->withInheritanceMode('follow_main'),
        );
        self::assertNotSame((string) $this->s->owner->id, (string) $coeditor->id);
        $parentEvents = array_values(
            array_filter(
                $this->logs->matching('publication.create', 'success'),
                static fn(array $event): bool => $event['resource'] === (string) $parent,
            ),
        );
        self::assertCount(1, $parentEvents);
        $parentCreator = $parentEvents[0]['actor'];
        $childEvents = array_values(
            array_filter(
                $this->logs->matching('publication.create', 'success'),
                static fn(array $event): bool => $event['resource'] === (string) $child,
            ),
        );
        self::assertCount(1, $childEvents);
        $childCreator = $childEvents[0]['actor'];
        self::assertNotSame($parentCreator, $childCreator);
        $ack = $this->edits->update(
            $this->s->owner,
            $parent,
            $this->s->version($parent),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame([], $ack->warnings);
        self::assertSame('private', $this->audience($child));
        self::assertNull($this->s->publications->get(null, $child));
        self::assertNotNull($this->s->publications->get($this->s->owner, $child));
    }

    public function testBatchPropagationIntersectsResourceSpecificManageAndPublishAuthority(): void
    {
        $parent = $this->s->calendar()->id;
        $children = [];
        foreach (['both', 'manage-only', 'neither'] as $slug) {
            $child = $this->s->event($slug)->id;
            $this->main($parent, $child);
            $this->edits->update(
                $this->s->owner,
                $child,
                $this->s->version($child),
                EntryPatch::in('en')->withInheritanceMode('follow_main'),
            );
            $children[] = $child;
        }
        $editor = $this->s->accounts->active('ScopedEditor', 'scoped-editor@example.invalid');
        foreach (
            [
                [$parent, ['calendar.manage', 'collection.publish']],
                [$children[0], ['event.manage', 'event.publish']],
                [$children[1], ['event.manage']],
            ] as [$target, $actions]
        ) {
            $role = $this->s->accounts->role($actions);
            $roleId = Identity::fromBytes(
                (string) $this->s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
            );
            InjectedServices::make(RoleAssignments::class, [$this->s->connection, $this->s->accounts->clock])->assign(
                $this->s->admin,
                $editor->id,
                $roleId,
                TestAccounts::roleVersionFor($this->s->connection, $roleId),
                RoleScope::publication($target),
            );
        }
        $editor = $this->s->accounts->login->password(
            'ScopedEditor',
            TestAccounts::PASSWORD,
            $this->s->accounts->address,
        );
        $before = array_map(fn(Identity $id): string => $this->s->version($id), $children);
        $ack = $this->edits->update(
            $editor,
            $parent,
            $this->s->version($parent),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(['visibility.inheritance_skipped'], $ack->warnings);
        self::assertSame(['private', 'public', 'public'], array_map($this->audience(...), $children));
        self::assertSame([(string) ((int) $before[0] + 1), $before[1], $before[2]],
            array_map(fn(Identity $id): string => $this->s->version($id), $children));
        self::assertCount(1, $this->logs->matching('publication.visibility_inherited', 'success'));
    }

    public function testLaterBatchFailureRollsBackParentChildrenVersionsAndIndividualAudit(): void
    {
        $parent = $this->s->calendar()->id;
        $children = [];
        for ($i = 0; $i < 101; ++$i) {
            $child = $this->s->event('atomic-' . $i)->id;
            $this->main($parent, $child);
            $children[] = $child;
        }
        $this->edits->update(
            $this->s->owner,
            $parent,
            $this->s->version($parent),
            CollectionPatch::in('en')->withInheritanceMode('normal')->withPropagateVisibility(true),
        );
        $before = $this->s->version($parent);
        $childBefore = $this->s->version($children[0]);
        $this->s->connection->executeStatement(
            "UPDATE publication SET version='18446744073709551615' WHERE id=?",
            [$this->s->internal($children[100])],
        );
        try {
            $this->audienceWrite($parent, 'private');
            self::fail('A failed final batch must not commit the first batch.');
        } catch (Exception) {
            self::assertSame('public', $this->audience($parent));
            self::assertSame($before, $this->s->version($parent));
            self::assertSame('public', $this->audience($children[0]));
            self::assertSame($childBefore, $this->s->version($children[0]));
            self::assertCount(0, $this->logs->matching('publication.visibility_inherited', 'success'));
            self::assertFalse($this->s->connection->isTransactionActive());
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->s = new PublicationScenario($this->logs);
        $this->edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
