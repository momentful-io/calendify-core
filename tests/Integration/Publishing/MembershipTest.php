<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\MainCollectionWrites;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\RepeatableCollectionType;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MembershipTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    private Memberships $members;
    private MainCollectionWrites $main;

    public function testManagementInventoryPagesPlacementsWithoutReadingTimeOrPrivatePayload(): void
    {
        $s = $this->scenario;
        $calendar = $s->calendar();
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $expected = [];
        foreach (range(1, 3) as $n) {
            $event = $s->event('inventory-' . $n);
            $api->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('de')->withTitle('Erfundener Eintrag ' . $n),
            );
            $expected[] = (string) $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id, $n),
                $s->version($calendar->id),
            )->id;
        }
        sort($expected, SORT_STRING);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $collections = (new CoreFactory($connection, $s->accounts->clock))->resources()->collections;
            $after = null;
            $seen = [];
            do {
                $page = $collections->members($s->owner, $calendar->id, 'de-AT', $after, 1);
                self::assertTrue($page->previewAvailable);
                self::assertCount(1, $page->items);
                self::assertSame('de', $page->items[0]->child->titleLocale);
                self::assertStringStartsWith('Erfundener Eintrag ', $page->items[0]->child->title ?? '');
                $seen[] = (string) $page->items[0]->id;
                $after = null === $page->next ? null : Identity::fromString($page->next);
            } while (null !== $after);
            self::assertSame($expected, $seen);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\b(?:body|summary|attributes|settings|time_rule|target_key)\b/i',
                    $sql,
                );
            }
        } finally {
            $connection->close();
        }
    }

    public function testManagementReadSkipsWholeHiddenChunkAndKeepsRepeatedPlacementIdentities(): void
    {
        $s = $this->scenario;
        $types = new TypeRegistry([new EventType(), new CalendarType(), new RepeatableCollectionType()]);
        $parent = InjectedServices::make(Publications::class, [$s->connection, $s->accounts->clock, $types])->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'example.repeatable',
                'en',
                'Repeated inventory',
                'inventory-repeat',
                '{"schema":"urn:example:repeatable:1","data":{}}',
                'public',
                'published',
            ),
        );
        $hidden = $s->event('hidden-inventory', 'private');
        $visible = $s->event('visible-inventory');
        $expected = [];
        // Valid repeated-composition fixture; low private UUIDs deliberately precede all visible rows.
        foreach (range(1, 104) as $n) {
            $id = Identity::fromString(sprintf('00000000-0000-4000-8000-%012d', $n));
            $s->connection->insert('collection_item', [
                'public_uuid' => $id->bytes(),
                'collection_id' => $s->internal($parent->id),
                'child_id' => $s->internal($n <= 102 ? $hidden->id : $visible->id),
                'position' => $n,
            ], ['public_uuid' => ParameterType::BINARY]);
            if ($n > 102) {
                $expected[] = (string) $id;
            }
        }
        $editor = $s->editor('InventoryManager', ['calendar.manage']);
        $members = InjectedServices::make(Memberships::class, [$s->connection, $s->accounts->clock, $types]);
        $first = $members->members($editor, $parent->id, limit: 1);
        self::assertSame($expected[0], (string) $first->items[0]->id);
        self::assertSame($expected[0], $first->next);
        self::assertFalse($first->items[0]->canDelete);
        self::assertTrue($first->items[0]->canRemove);
        $last = $members->members($editor, $parent->id, after: Identity::fromString($first->next ?? ''), limit: 1);
        self::assertSame($expected[1], (string) $last->items[0]->id);
        self::assertNull($last->next);
        self::assertSame((string) $first->items[0]->child->id, (string) $last->items[0]->child->id);
        self::assertStringNotContainsString((string) $hidden->id, serialize($first));
    }

    public function testBlindManagementInventoryLoadsNoMembershipsOrTitles(): void
    {
        $s = $this->scenario;
        $parent = $s->calendar(visibility: 'private');
        $child = $s->event();
        $this->members->attach($s->owner, Identity::create(), new MembershipDraft($parent->id, $child->id), '1');
        $blind = $s->editor('BlindInventory', ['calendar.manage']);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $page = (new CoreFactory($connection, $s->accounts->clock))->resources()->collections->members(
                $blind,
                $parent->id,
            );
            self::assertFalse($page->previewAvailable);
            self::assertSame([], $page->items);
            self::assertNull($page->next);
            self::assertSame('2', $page->version);
            foreach ($recording->statements as $sql) {
                self::assertStringNotContainsString('FROM collection_item', $sql);
                self::assertStringNotContainsString('FROM publication_text', $sql);
            }
        } finally {
            $connection->close();
        }
    }

    public function testManagementCapabilitiesRequireSeparateMainEditAndRemovalPreservesOtherMemberships(): void
    {
        $s = $this->scenario;
        $child = $s->event();
        $one = $s->calendar('manage-one');
        $two = $s->calendar('manage-two');
        $first = $this->members->attach($s->owner, Identity::create(), new MembershipDraft($one->id, $child->id), '1');
        $this->members->attach($s->owner, Identity::create(), new MembershipDraft($two->id, $child->id), '1');
        $this->main->set($s->owner, $child->id, '1', $one->id);
        $editor = $s->editor('MainInventory', ['calendar.manage']);
        $page = $this->members->members($editor, $one->id);
        self::assertTrue($page->items[0]->clearsMain);
        self::assertFalse($page->items[0]->canRemove);
        self::assertFalse($page->items[0]->canDelete);
        $page = $this->members->members($s->owner, $one->id);
        self::assertTrue($page->items[0]->canRemove);
        self::assertTrue($page->items[0]->canDelete);
        $this->denied(fn() => $this->members->remove($s->owner, $one->id, $first->id, $page->version, '1'),
            'write.precondition_failed');
        $result = $this->members->remove(
            $s->owner,
            $one->id,
            $first->id,
            $page->version,
            $page->items[0]->contentVersion,
        );
        self::assertSame('3', $result->contentVersion);
        self::assertSame([], $this->members->members($s->owner, $one->id)->items);
        self::assertSame(
            (string) $child->id,
            (string) $this->members->members($s->owner, $two->id)->items[0]->child->id,
        );
        self::assertNotNull($s->publications->get(null, $child->id));
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('A refused Core operation succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testManagementReadUsesConfiguredAudienceAndCurrentIdentity(): void
    {
        $s = $this->scenario;
        $parent = $s->calendar();
        $private = $s->calendar('private-main-inventory', 'private');
        $child = $s->event();
        $this->members->attach($s->owner, Identity::create(), new MembershipDraft($parent->id, $child->id), '1');
        $this->members->attach($s->owner, Identity::create(), new MembershipDraft($private->id, $child->id), '1');
        $this->main->set($s->owner, $child->id, '1', $private->id);
        // Invented restored audience mismatch: read behavior must still match the configured policy.
        $s->connection->update(
            'publication',
            ['visibility' => 'public', 'visibility_inheritance' => 'follow_main'],
            ['id' => $s->internal($child->id)],
        );
        $editor = $s->editor('AudienceInventory', ['calendar.manage']);
        self::assertSame([], $this->members->members($editor, $parent->id)->items);
        $none = new CoreFactory(
            $s->connection, $s->accounts->clock, configuration: new CoreConfiguration(
                inheritanceScope: InheritanceScope::AuthorizedBoth,
            ),
        );
        self::assertCount(1, $none->resources()->collections->members($editor, $parent->id)->items);
        self::assertCount(1, $this->members->members($s->owner, $parent->id)->items);
        $s->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE public_uuid=?',
            [$editor->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->denied(fn() => $this->members->members($editor, $parent->id), 'authentication.no_longer_valid');
    }

    public function testPlacementIdentityIsStableWithCurrentVersionAndCannotOverwriteChangedFields(): void
    {
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $request = Identity::create();
        $draft = new MembershipDraft($calendar->id, $event->id, 4);
        $first = $this->members->attach($this->scenario->owner, $request, $draft, '1');
        $this->denied(fn() => $this->members->attach($this->scenario->owner, $request, $draft, '1'),
            'write.precondition_failed');
        $repeat = $this->members->attach($this->scenario->owner, $request, $draft, '2');
        self::assertSame((string) $first->id, (string) $repeat->id);
        self::assertSame('2', $repeat->collectionVersion);
        self::assertSame(1, $this->rowCount('collection_item'));
        self::assertCount(1, $this->events());
        $audit = $this->events()[0];
        self::assertSame((string) $calendar->id, $audit['resource']);
        self::assertSame('2', (string) $audit['resourceVersion']);
        $this->denied(
            fn() => $this->members->attach(
                $this->scenario->owner,
                $request,
                new MembershipDraft($calendar->id, $event->id, 5),
                '2',
            ),
            'membership.identity_conflict',
        );
        $this->denied(fn() => $this->members->attach($this->scenario->owner, Identity::create(), $draft, '2'),
            'membership.duplicate_child');
        self::assertSame(4, (int) $this->scenario->connection->fetchOne('SELECT position FROM collection_item'));
    }

    private function rowCount(string $table): int
    {
        return (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    /** Read actual successful placement events, including concurrent processes.
     * @return list<array<string,string>>
     */
    private function events(): array
    {
        return $this->logs->read(
            $this->scenario->accounts->clock->now(),
            limit: 1000,
            action: 'membership.attach',
            result: 'success',
        )['items'];
    }

    public function testReorderPreservesIdentityAndEventTimeAndStaleWriteDoesNotWin(): void
    {
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $digest = $this->scenario->connection->fetchOne('SELECT temporal_digest FROM time_rule');
        $first = $this->members->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            '1',
        );
        $changed = $this->members->reposition($this->scenario->owner, $calendar->id, $first->id, '2', 19);
        self::assertSame((string) $first->id, (string) $changed->id);
        self::assertSame('3', $changed->collectionVersion);
        self::assertSame($digest, $this->scenario->connection->fetchOne('SELECT temporal_digest FROM time_rule'));
        self::assertSame('1', $this->scenario->version($event->id));
        $this->denied(fn() => $this->members->reposition($this->scenario->owner, $calendar->id, $first->id, '2', 20),
            'write.precondition_failed');
        self::assertSame(19, (int) $this->scenario->connection->fetchOne('SELECT position FROM collection_item'));
    }

    public function testMainRequiresRealMembershipAndRemovalClearsItWithoutDeletingTheEventOrOtherReasons(): void
    {
        $event = $this->scenario->event();
        $one = $this->scenario->calendar('calendar-one');
        $two = $this->scenario->calendar('calendar-two');
        $marks = (new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock))->personalMarks();
        $marks->set($this->scenario->admin, $event->id, 'like', true);
        $this->denied(fn() => $this->main->set($this->scenario->owner, $event->id, '1', $one->id),
            'membership.main_requires_membership');
        $first = $this->members->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($one->id, $event->id),
            '1',
        );
        $this->members->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($two->id, $event->id),
            '1',
        );
        $this->main->set($this->scenario->owner, $event->id, '1', $one->id);
        $this->denied(fn() => $this->members->remove($this->scenario->owner, $one->id, $first->id, '1'),
            'write.precondition_failed');
        self::assertSame(2, $this->rowCount('collection_item'));
        $removed = $this->members->remove($this->scenario->owner, $one->id, $first->id, '2');
        self::assertSame('3', $removed->collectionVersion);
        self::assertSame('3', $removed->contentVersion);
        self::assertNull(
            $this->scenario->connection->fetchOne("SELECT main_collection_id FROM publication WHERE kind='content'"),
        );
        self::assertSame(1, $this->rowCount('content'));
        self::assertSame(1, $this->rowCount('collection_item'));
        self::assertTrue($marks->has($this->scenario->admin, $event->id, 'like'));
        self::assertNotNull($this->scenario->publications->get(null, $event->id));
        self::assertSame(
            '3',
            $this->members->remove($this->scenario->owner, $one->id, $first->id, '2')->collectionVersion,
        );
    }

    public function testDeletedPlacementCannotBeRecreatedWithAnOldVersionAndNewPlacementGetsItsOwnIdentity(): void
    {
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $request = Identity::create();
        $draft = new MembershipDraft($calendar->id, $event->id);
        $first = $this->members->attach($this->scenario->owner, $request, $draft, '1');
        $this->members->remove($this->scenario->owner, $calendar->id, $first->id, '2');
        $this->denied(fn() => $this->members->attach($this->scenario->owner, $request, $draft, '1'),
            'write.precondition_failed');
        $second = $this->members->attach($this->scenario->owner, Identity::create(), $draft, '3');
        self::assertNotSame((string) $first->id, (string) $second->id);
        self::assertSame(1, $this->rowCount('collection_item'));
        // New service instances enforce the same current collection version.
        $new = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        $this->denied(fn() => $new->attach($this->scenario->owner, $request, $draft, '1'), 'write.precondition_failed');
    }

    public function testCurrentChildVisibilityAndSeparateChildEditAuthorityAreRequired(): void
    {
        $event = $this->scenario->event('private-event', 'private');
        $calendar = $this->scenario->calendar();
        $editor = $this->scenario->editor('CalendarEditor', ['calendar.manage']);
        $this->denied(
            fn() => $this->members->attach(
                $editor,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                '1',
            ),
            'access.denied',
        );
        $public = $this->scenario->event('public-event');
        $member = $this->members->attach(
            $editor,
            Identity::create(),
            new MembershipDraft($calendar->id, $public->id),
            '1',
        );
        $this->denied(fn() => $this->main->set($editor, $public->id, '1', $calendar->id), 'access.denied');
        $this->main->set($this->scenario->owner, $public->id, '1', $calendar->id);
        $this->denied(fn() => $this->members->remove($editor, $calendar->id, $member->id, '2', '2'), 'access.denied');
        self::assertSame(1, $this->rowCount('collection_item'));
        self::assertSame('2', $this->scenario->version($calendar->id));
        self::assertSame('2', $this->scenario->version($public->id));
    }

    public function testHoldsAndRevokedActorDenyReplayWithoutLeakingOrReinserting(): void
    {
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $request = Identity::create();
        $draft = new MembershipDraft($calendar->id, $event->id);
        $this->members->attach($this->scenario->owner, $request, $draft, '1');
        InjectedServices::make(Moderation::class, [$this->scenario->connection, $this->scenario->accounts->clock])
            ->hold($this->scenario->admin, $event->id, '1', 'Invented membership hold');
        $this->denied(fn() => $this->members->attach($this->scenario->owner, $request, $draft, '1'), 'access.denied');
        $this->scenario->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE username=?',
            ['Owner'],
        );
        $this->denied(fn() => $this->members->attach($this->scenario->owner, $request, $draft, '1'),
            'authentication.no_longer_valid');
        self::assertSame(1, $this->rowCount('collection_item'));
    }

    public function testFinalVersionFailureRollsBackMembershipVersionAndSuccessEventTogether(): void
    {
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $this->scenario->connection->executeStatement(
            "CREATE TRIGGER invented_membership_version_failure BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented membership version failure'; END IF; END",
        );
        try {
            $this->members->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                '1',
            );
            self::fail('Injected SQL failure must abort the whole operation.');
        } catch (DatabaseException) {
            self::assertSame(0, $this->rowCount('collection_item'));
            self::assertSame('1', $this->scenario->version($calendar->id));
            self::assertCount(0, $this->events());
        }
    }

    public function testRepeatedChildCapabilityAllowsDistinctIdentitiesButNeverDuplicatesAReplay(): void
    {
        $types = new TypeRegistry([new EventType(), new CalendarType(), new RepeatableCollectionType()]);
        $publication = InjectedServices::make(
            Publications::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $types],
        );
        $collection = $publication->create(
            $this->scenario->owner,
            new PublicationDraft(
                $this->scenario->publisher,
                'example.repeatable',
                'en',
                'Invented repeated composition',
                'repeated-one',
                '{"schema":"urn:example:repeatable:1","data":{}}',
                'public',
                'published',
            ),
        );
        $event = $this->scenario->event();
        $members = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $types, 2],
        );
        $draft = new MembershipDraft($collection->id, $event->id);
        $request = Identity::create();
        $first = $members->attach($this->scenario->owner, $request, $draft, '1');
        $second = $members->attach($this->scenario->owner, Identity::create(), $draft, '2');
        self::assertNotSame((string) $first->id, (string) $second->id);
        self::assertSame(
            (string) $first->id,
            (string) $members->attach($this->scenario->owner, $request, $draft, '3')->id,
        );
        $main = InjectedServices::make(
            MainCollectionWrites::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $types],
        );
        $main->set($this->scenario->owner, $event->id, '1', $collection->id);
        $members->remove($this->scenario->owner, $collection->id, $first->id, '3');
        self::assertNotNull(
            $this->scenario->connection->fetchOne("SELECT main_collection_id FROM publication WHERE kind='content'"),
        );
        $members->remove($this->scenario->owner, $collection->id, $second->id, '4', '2');
        self::assertNull(
            $this->scenario->connection->fetchOne("SELECT main_collection_id FROM publication WHERE kind='content'"),
        );
    }

    public function testQuotaAndPlacementConflictUseCurrentRowsWithoutReceiptExpiry(): void
    {
        $event = $this->scenario->event();
        $other = $this->scenario->event('event-two');
        $calendar = $this->scenario->calendar();
        $members = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types, 1],
        );
        $request = Identity::create();
        $draft = new MembershipDraft($calendar->id, $event->id);
        $first = $members->attach($this->scenario->owner, $request, $draft, '1');
        $this->denied(
            fn() => $members->attach(
                $this->scenario->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $other->id),
                '2',
            ),
            'limits.members_exhausted',
        );
        self::assertSame(
            '3',
            $members->reposition($this->scenario->owner, $calendar->id, $first->id, '2', 1)->collectionVersion,
        );
        $this->denied(fn() => $members->attach($this->scenario->owner, $request, $draft, '1'),
            'write.precondition_failed');
        $this->denied(fn() => $members->attach($this->scenario->owner, $request, $draft, '3'),
            'membership.identity_conflict');
        $this->scenario->accounts->clock->modify('+2 days');
        $actor = $this->scenario->accounts->login->password(
            'Owner',
            TestAccounts::PASSWORD,
            $this->scenario->accounts->address,
        );
        self::assertSame(
            '3',
            $members->attach(
                $actor,
                $request,
                new MembershipDraft($calendar->id, $event->id, 1),
                '3',
            )->collectionVersion,
        );
        self::assertSame(1, $this->rowCount('collection_item'));
    }

    public function testDistinctActorsRacingTheLastSlotHaveOneWinnerAndOneUnchargedConflict(): void
    {
        $this->race(false);
    }

    private function race(bool $sameChild): void
    {
        $one = $this->scenario->event('race-one');
        $two = $sameChild ? $one : $this->scenario->event('race-two');
        $calendar = $this->scenario->calendar();
        $editor = $this->scenario->editor('RaceEditor', ['calendar.manage']);
        $owner = $this->scenario->owner;
        $logger = $this->logs;
        $this->scenario->connection->close();
        $work = static function (AuthenticatedAccount $actor, Identity $child) use ($calendar, $logger): string {
            $connection = SyntheticDatabase::connect(operationLogger: $logger);
            try {
                $members = InjectedServices::make(
                    Memberships::class,
                    [
                        $connection,
                        new MockClock('2026-10-25T12:00:00+00:00'),
                        new TypeRegistry([new EventType(), new CalendarType()]),
                        1,
                    ],
                );
                try {
                    $members->attach($actor, Identity::create(), new MembershipDraft($calendar->id, $child), '1');

                    return 'success';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                }
            } finally {
                $connection->close();
            }
        };
        $results = ParallelWorkers::run(
            [fn(): string => $work($owner, $one->id), fn(): string => $work($editor, $two->id)],
        );
        sort($results);
        self::assertSame(['success', 'write.precondition_failed'], $results);
        $connection = SyntheticDatabase::connect(operationLogger: $logger);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertCount(1, $this->events());
        $connection->close();
    }

    public function testDistinctActorsRacingTheSameChildCannotCreateDuplicateMemberships(): void
    {
        $this->race(true);
    }

    public function testQuotaUsesCurrentRowsAfterAnotherActorCommitsBeyondTheTransactionSnapshot(): void
    {
        $this->oldSnapshot(false);
    }

    private function oldSnapshot(bool $sameChild): void
    {
        $one = $this->scenario->event('snapshot-one');
        $two = $sameChild ? $one : $this->scenario->event('snapshot-two');
        $calendar = $this->scenario->calendar();
        $editor = $this->scenario->editor('SnapshotEditor', ['calendar.manage']);
        $owner = $this->scenario->owner;
        $logger = $this->logs;
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($owner, $calendar, $one, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                $members = InjectedServices::make(
                    Memberships::class,
                    [
                        $connection,
                        new MockClock('2026-10-25T12:00:00+00:00'),
                        new TypeRegistry([new EventType(), new CalendarType()]),
                        1,
                    ],
                );
                $members->attach($owner, Identity::create(), new MembershipDraft($calendar->id, $one->id), '1');
                $connection->close();

                return 'success';
            },
            static function (InstallationQueryGate $gate) use ($editor, $calendar, $two, $logger): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate, operationLogger: $logger);
                try {
                    $members = InjectedServices::make(
                        Memberships::class,
                        [
                            $connection,
                            new MockClock('2026-10-25T12:00:00+00:00'),
                            new TypeRegistry([new EventType(), new CalendarType()]),
                            1,
                        ],
                    );
                    $members->attach($editor, Identity::create(), new MembershipDraft($calendar->id, $two->id), '2');

                    return 'unexpected_second_write';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['success', $sameChild ? 'membership.duplicate_child' : 'limits.members_exhausted'], $results);
        $connection = SyntheticDatabase::connect(operationLogger: $logger);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertCount(1, $this->events());
        $connection->close();
    }

    public function testUniquenessUsesCurrentRowsAfterAnotherActorCommitsBeyondTheTransactionSnapshot(): void
    {
        $this->oldSnapshot(true);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logDirectory = sys_get_temp_dir() . '/calendify-membership-events-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        $this->logs = new JsonFileLogger($this->logDirectory);
        $this->scenario = new PublicationScenario($this->logs);
        $this->members = InjectedServices::make(
            Memberships::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
        $this->main = InjectedServices::make(
            MainCollectionWrites::class,
            [$this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->types],
        );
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
