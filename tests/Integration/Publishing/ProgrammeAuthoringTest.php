<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineQuery;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\ProgrammeReaderInterface;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Personal\StreamProfiles;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use DOMDocument;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/** Actual public authoring; dated starts/read/UI are checked alongside their subsequent operations. */
final class ProgrammeAuthoringTest extends TestCase
{
    private Connection $connection;
    private RecordingOperationLogger $logs;
    private TestAccounts $accounts;
    private AuthenticatedAccount $owner;
    private CalendifyApi $api;
    private Identity $publisher;

    public function testCreatorFollowHasNoAnchorAndUndoKeepsIndependentStarts(): void
    {
        $programme = $this->programme();
        $this->api->entries->create($this->owner, $this->entry($programme));
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $marks = $factory->personalMarks();
        $stream = $factory->personalStreamReader(str_repeat('s', 32), profile: StreamProfiles::fixedAndRelative());
        $query = new OccurrenceQuery('2026-03-01', '2026-05-01', 'Europe/Berlin');
        self::assertTrue($marks->has($this->owner, $programme, 'follow'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertCount(0, $stream->read($this->owner, $query)->items);
        $runs = $factory->programmeRuns();
        $first = Identity::create();
        $second = Identity::create();
        $runs->start($this->owner, $first, $programme, '2026-03-28', 'Europe/Berlin');
        $runs->start($this->owner, $second, $programme, '2026-04-01', 'Europe/Berlin');
        self::assertCount(2, $stream->read($this->owner, $query)->items);
        $marks->set($this->owner, $programme, 'follow', false);
        $marks->set($this->owner, $programme, 'follow', false);
        self::assertFalse($marks->has($this->owner, $programme, 'follow'));
        self::assertSame('active', $runs->get($this->owner, $first)->state);
        self::assertSame('2026-04-01', $runs->get($this->owner, $second)->anchorDate);
        self::assertCount(2, $runs->page($this->owner)->items);
        self::assertCount(2, $stream->read($this->owner, $query)->items);
        $this->refused(fn() => $marks->set($this->owner, $programme, 'follow', true), 'programme.start_required');
    }

    private function programme(string $slug = 'invented-programme'): Identity
    {
        return $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.programme', 'en', 'Invented programme', $slug,
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        )->id;
    }

    private function entry(
        Identity $programme,
        string $version = '1',
        string $slug = 'invented-entry',
        ?RelativeTimeDefinition $time = null,
    ): PublicationDraft {
        return new PublicationDraft(
            $this->publisher,
            'calendify.entry',
            'en',
            'Invented day one',
            $slug,
            '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
            'public',
            'published',
            $time ?? RelativeTimeDefinition::date(0),
            context: $programme,
            contextVersion: $version,
        );
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Unsupported authoring succeeded.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testProgrammeAndRelativeEntryUseRealMembershipWithoutCanonicalSchedule(): void
    {
        $programme = $this->programme();
        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_subscription WHERE run_id IS NULL'),
        );
        $context = $this->api->editorial->creation($this->owner, $this->publisher, 'calendify.entry', $programme);
        self::assertSame('1', $context->contextVersion);
        self::assertContains('calendify.entry', $context->publishableTypes);
        $entry = $this->api->entries->create($this->owner, $this->entry($programme));
        $read = $this->api->find(null, $entry->id);
        self::assertNotNull($read);
        self::assertSame('calendify.entry', $read->type);
        self::assertSame('calendify.relative', $read->rules[0]['provider']);
        $internal = $this->internal($entry->id);
        self::assertNull(
            $this->connection->fetchOne('SELECT canonical_schedule_id FROM content WHERE id=?', [$internal]),
        );
        self::assertSame(
            '0',
            (string) $this->connection->fetchOne('SELECT offset_days FROM time_rule WHERE content_id=?', [$internal]),
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM collection_item WHERE collection_id=? AND child_id=?',
                [$this->internal($programme), $internal],
            ),
        );
        self::assertSame('2', $this->view($programme)->version);
        $marks = (new CoreFactory($this->connection, $this->accounts->clock))->personalMarks();
        $this->refused(fn() => $marks->set($this->owner, $programme, 'follow', true), 'programme.start_required');
        $marks->set($this->owner, $programme, 'like', true);
        self::assertTrue($marks->has($this->owner, $programme, 'like'));
    }

    private function internal(Identity $id): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT id FROM publication WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @phpstan-impure */
    private function view(Identity $id): AuthoredItem
    {
        return $this->api->find($this->owner, $id) ?? throw new LogicException('Synthetic publication missing.');
    }

    public function testRepeatedProgrammePlacementsKeepIdentityAndCreationQuotaIsAtomic(): void
    {
        $programme = $this->programme();
        $entry = $this->api->entries->create($this->owner, $this->entry($programme));
        $second = $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $entry->id, offsetDays: 2),
            '2',
        );
        self::assertSame('3', $second->collectionVersion);
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM collection_item WHERE collection_id=?',
                [$this->internal($programme)],
            ),
        );
        $limited = (new CoreFactory(
            $this->connection, $this->accounts->clock, configuration: new CoreConfiguration(
                maxMembers: 2,
            ),
        ))->resources();
        $this->refused(fn() => $limited->entries->create($this->owner, $this->entry($programme, '3', 'over-quota')),
            'limits.members_exhausted');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
        self::assertSame('3', $this->view($programme)->version);
    }

    public function testStaleContextWrongTypeAndLateRevisionCannotLeaveOrphanEntries(): void
    {
        $programme = $this->programme();
        $this->api->entries->create($this->owner, $this->entry($programme));
        $this->refused(fn() => $this->api->entries->create($this->owner, $this->entry($programme)),
            'write.precondition_failed');
        $bad = new PublicationDraft(
            $this->publisher, 'calendify.event', 'en', 'Relative ordinary event', 'invalid-event',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}', time: RelativeTimeDefinition::date(0),
        );
        $this->refused(fn() => $this->api->entries->create($this->owner, $bad), 'publication.type_invalid');
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_programme_revision BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.revision_unavailable'; END IF; END",
        );
        try {
            $this->api->entries->create($this->owner, $this->entry($programme, '2', 'failed-revision'));
            self::fail('Programme entry committed despite a failed final parent revision.');
        } catch (DriverException) {
            self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
            self::assertSame('2', $this->view($programme)->version);
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_programme_revision');
        }
    }

    public function testRelativeEditsKeepIdentityAndProjectOnlySupportedTimeFields(): void
    {
        $entry = $this->api->entries->create($this->owner, $this->entry($this->programme()));
        $before = $this->rule($entry->id);
        $series = Identity::fromBytes((string) $before['public_uuid']);
        $time = RelativeTimeDefinition::zoned(2, '23:59:59.123456', 90, 'elapsed', FoldPolicy::Later, gap: 'skip');
        $edited = $this->api->entries->update(
            $this->owner,
            $entry->id,
            '1',
            EntryPatch::in('en')->withRelativeTime($time, series: $series),
        );
        self::assertSame('2', $edited->version);
        self::assertSame($before['id'], $this->rule($entry->id)['id']);
        self::assertSame($before['public_uuid'], $this->rule($entry->id)['public_uuid']);
        self::assertSame('2', (string) $this->rule($entry->id)['version']);
        $rule = $this->view($entry->id)->rules[0];
        self::assertSame('2', $rule['offsetDays']);
        self::assertSame('zoned', $rule['relativeShape']);
        self::assertSame('23:59:59.123456', $rule['clock']);
        self::assertSame('90', $rule['durationSeconds']);
        self::assertNull($rule['durationDays']);
        self::assertArrayNotHasKey('parameters', $rule);
        $same = $this->api->entries->update(
            $this->owner,
            $entry->id,
            '2',
            EntryPatch::in('en')->withRelativeTime($time, series: $series),
        );
        self::assertSame('2', $same->version);
        self::assertSame('2', (string) $this->rule($entry->id)['version']);
        self::assertCount(1, $this->logs->matching('publication.update', 'success'));
    }

    /** @return array<string,mixed> */
    private function rule(Identity $entry): array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM time_rule WHERE content_id=?',
            [$this->internal($entry)],
        )
            ?: throw new LogicException('Synthetic rule missing.');
    }

    public function testRelativeEditsRefuseStaleForeignOrFutureSourcesAndLateRevisionRollsBack(): void
    {
        $entry = $this->api->entries->create($this->owner, $this->entry($this->programme()));
        $before = $this->rule($entry->id);
        $series = Identity::fromBytes((string) $before['public_uuid']);
        $time = RelativeTimeDefinition::date(1);
        $this->refused(
            fn() => $this->api->entries->update(
                $this->owner,
                $entry->id,
                '2',
                EntryPatch::in('en')->withRelativeTime($time, series: $series),
            ),
            'write.precondition_failed',
        );
        $this->refused(
            fn() => $this->api->entries->update(
                $this->owner,
                $entry->id,
                '1',
                EntryPatch::in('en')->withRelativeTime($time, series: Identity::create()),
            ),
            'time.single_relative_series_required',
        );
        $future = '{"schema":"urn:invented:relative:99","data":{"private":"not-a-field"}}';
        $this->connection->update('time_rule', ['parameters' => $future], ['id' => $before['id']]);
        $storedFuture = $this->rule($entry->id)['parameters'];
        self::assertArrayNotHasKey('relativeShape', $this->view($entry->id)->rules[0]);
        $this->refused(
            fn() => $this->api->entries->update(
                $this->owner,
                $entry->id,
                '1',
                EntryPatch::in('en')->withRelativeTime($time, series: $series),
            ),
            'time.relative_source_unsupported',
        );
        self::assertSame($storedFuture, $this->rule($entry->id)['parameters']);
        $this->connection->update('time_rule', ['parameters' => $before['parameters']], ['id' => $before['id']]);
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_programme_revision BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.revision_unavailable'; END IF; END",
        );
        try {
            $this->api->entries->update(
                $this->owner,
                $entry->id,
                '1',
                EntryPatch::in('en')->withRelativeTime($time, series: $series),
            );
            self::fail('Relative edit committed despite a failed final revision.');
        } catch (DriverException) {
            self::assertSame($before, $this->rule($entry->id));
            self::assertSame('1', $this->view($entry->id)->version);
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_programme_revision');
        }
    }

    public function testRealStartsKeepDistinctAnchorsAndReadCurrentProgrammeChanges(): void
    {
        $programme = $this->programme();
        $entry = $this->api->entries->create($this->owner, $this->entry($programme));
        $participant = $this->accounts->active('Participant', 'participant@example.invalid');
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $runs = $factory->programmeRuns();
        $first = Identity::create();
        $second = Identity::create();
        $runs->start($participant, $first, $programme, '2026-03-28', 'Europe/Berlin');
        $runs->start($participant, $second, $programme, '2026-04-01', 'Pacific/Apia');
        self::assertEquals($first, $runs->start($participant, $first, $programme, '2026-03-28', 'Europe/Berlin')->id);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM ownership_scope WHERE collection_run_id IS NOT NULL AND resolved=1',
            ),
        );
        $page = $runs->page($participant, limit: 1);
        self::assertCount(1, $page->items);
        self::assertEquals($page->items[0]->id, $page->nextAfter);
        $next = $runs->page($participant, after: $page->nextAfter, limit: 1);
        self::assertCount(1, $next->items);
        self::assertNull($next->nextAfter);
        self::assertNotEquals($page->items[0]->id, $next->items[0]->id);
        $before = $factory->runOccurrences()->read($participant, $this->window());
        self::assertSame(['2026-03-28', '2026-04-01'], $this->dates($before));
        $this->api->entries->update(
            $this->owner,
            $entry->id,
            '1',
            EntryPatch::in('en')->withRelativeTime(
                RelativeTimeDefinition::date(2),
                series: Identity::fromBytes(
                    (string) $this->rule($entry->id)['public_uuid'],
                ),
            ),
        );
        $after = $factory->runOccurrences()->read($participant, $this->window());
        self::assertSame(['2026-03-30', '2026-04-03'], $this->dates($after));
        self::assertEquals($before[0]->target, $after[0]->target);
        self::assertSame('2026-03-28', $runs->get($participant, $first)->anchorDate);
        $stream = $factory->personalStreamReader(str_repeat('s', 32), profile: StreamProfiles::fixedAndRelative());
        self::assertCount(
            2,
            $stream->read($participant, new OccurrenceQuery('2026-03-01', '2026-05-01', 'Europe/Berlin'))->items,
        );
    }

    private function window(): ReadWindow
    {
        return new ReadWindow(
            CivilDate::fromString('2026-03-01'), CivilDate::fromString('2026-05-01'),
            new DateTimeImmutable('2026-03-01T00:00:00Z'), new DateTimeImmutable('2026-05-01T00:00:00Z'),
        );
    }

    /** @param list<TemporalOccurrence> $rows
     * @return list<string|null>
     */
    private function dates(array $rows): array
    {
        $dates = array_map(static fn($row): ?string => $row->time->startDate, $rows);
        sort($dates);

        return $dates;
    }

    public function testEndingOwnParticipationKeepsOtherParticipantsAndDoesNotRejoinOnRetry(): void
    {
        $programme = $this->programme();
        $alice = $this->accounts->active('Alice', 'run-alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'run-bob@example.invalid');
        $runs = (new CoreFactory($this->connection, $this->accounts->clock))->programmeRuns();
        $run = Identity::create();
        $runs->start($alice, $run, $programme, '2026-03-28', 'UTC');
        $internal = (string) $this->connection->fetchOne('SELECT id FROM collection_run');
        // Existing model supports shared participation; no new join/invitation feature is implied.
        $bobKey = $this->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$bob->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->connection->insert(
            'collection_subscription',
            ['account_id' => $bobKey, 'run_id' => $internal, 'state' => 'active', 'created_at' => '2026-03-01 00:00:00'],
        );
        self::assertSame('ended', $runs->end($alice, $run)->state);
        self::assertSame('ended', $runs->end($alice, $run)->state);
        self::assertSame('ended', $runs->start($alice, $run, $programme, '2026-03-28', 'UTC')->state);
        self::assertSame([], $runs->page($alice)->items);
        self::assertSame('active', $runs->get($bob, $run)->state);
        self::assertSame('2026-03-28', $runs->get($bob, $run)->anchorDate);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertCount(1, $this->logs->matching('programme.end', 'success'));
    }

    public function testOwnRunMetadataNeverConfersProgrammeOrForeignParticipantAccess(): void
    {
        $programme = $this->programme();
        $alice = $this->accounts->active('Alice', 'run-alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'run-bob@example.invalid');
        $runs = (new CoreFactory($this->connection, $this->accounts->clock))->programmeRuns();
        $run = Identity::create();
        $runs->start($alice, $run, $programme, '2026-03-28', 'UTC');
        $this->refused(fn() => $runs->start($alice, $run, $programme, '2026-03-29', 'UTC'), 'programme.run_conflict');
        $this->refused(fn() => $runs->get($bob, $run), 'resource.not_found');
        $this->refused(fn() => $runs->end($bob, $run), 'resource.not_found');
        $this->refused(fn() => $runs->start($bob, $run, $programme, '2026-03-29', 'UTC'), 'resource.not_found');
        $this->refused(fn() => $runs->get($this->owner, $run), 'resource.not_found');
        $this->api->collections->update(
            $this->owner,
            $programme,
            '1',
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $view = $runs->get($alice, $run);
        self::assertSame('2026-03-28', $view->anchorDate);
        self::assertNull($view->programme);
        self::assertNull($view->title);
        self::assertNull($runs->page($alice)->items[0]->title);
        $this->refused(fn() => $runs->start($alice, Identity::create(), $programme, '2026-03-28', 'UTC'),
            'resource.not_found');
        self::assertSame('ended', $runs->end($alice, $run)->state);
    }

    public function testRunStartFailureLeavesNoAnchorSubscriptionOrOwnershipBehind(): void
    {
        $programme = $this->programme();
        $this->api->entries->create($this->owner, $this->entry($programme));
        $alice = $this->accounts->active('Alice', 'run-alice@example.invalid');
        $runs = (new CoreFactory($this->connection, $this->accounts->clock))->programmeRuns();
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_programme_scope BEFORE INSERT ON ownership_scope FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.scope_unavailable'",
        );
        try {
            $runs->start($alice, Identity::create(), $programme, '2026-03-28', 'UTC');
            self::fail('Start committed without ownership custody.');
        } catch (DriverException) {
            self::assertSame(0, $this->runCount());
            // The programme creator already follows it; failed starts add no subscription.
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_subscription'));
            self::assertSame(
                0,
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM ownership_scope WHERE collection_run_id IS NOT NULL',
                ),
            );
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_programme_scope');
        }
    }

    /** @phpstan-impure */
    private function runCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_run');
    }

    public function testCurrentDayUsesRunZoneAndLateEntriesExtendTheLiveSpanBeyondOneYear(): void
    {
        $programme = $this->programme();
        $this->api->entries->create($this->owner, $this->entry($programme));
        $alice = $this->accounts->active('Alice', 'progress-alice@example.invalid');
        $runs = (new CoreFactory($this->connection, $this->accounts->clock))->programmeRuns();
        $utc = Identity::create();
        $apia = Identity::create();
        $runs->start($alice, $utc, $programme, '2026-10-25', 'UTC');
        $runs->start($alice, $apia, $programme, '2026-10-25', 'Pacific/Apia');
        self::assertSame(1, $runs->get($alice, $utc)->currentDay);
        self::assertSame(2, $runs->get($alice, $apia)->currentDay);
        self::assertSame(1, $runs->get($alice, $utc)->spanDays);
        self::assertSame('2026-10-25', $runs->get($alice, $utc)->endDate);
        $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '2', 'late-day', RelativeTimeDefinition::date(400)),
        );
        $view = $runs->get($alice, $utc);
        self::assertSame(401, $view->spanDays);
        self::assertSame('2027-11-29', $view->endDate);
        self::assertSame('2026-10-25', $view->anchorDate);
        foreach ($runs->page($alice)->items as $item) {
            self::assertSame(401, $item->spanDays);
        }
    }

    public function testNestedRepeatedClockAndUnknownEntriesUseExclusiveCivilEnds(): void
    {
        $programme = $this->programme();
        $branch = $this->programme('branch-programme');
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $branch, offsetDays: 2),
            '1',
        );
        $entry = $this->api->entries->create(
            $this->owner,
            $this->entry($branch, '1', 'midnight-end', RelativeTimeDefinition::zoned(1, '23:30:00', 1800)),
        );
        $alice = $this->accounts->active('Alice', 'progress-alice@example.invalid');
        $runs = (new CoreFactory($this->connection, $this->accounts->clock))->programmeRuns();
        $run = Identity::create();
        $runs->start($alice, $run, $programme, '2026-10-25', 'Europe/Berlin');
        self::assertSame(4, $runs->get($alice, $run)->spanDays);
        self::assertSame('2026-10-28', $runs->get($alice, $run)->endDate);
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $entry->id, offsetDays: 7),
            '2',
        );
        self::assertSame(9, $runs->get($alice, $run)->spanDays);
        $unknown = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '3', 'unknown-end', RelativeTimeDefinition::date(10, null, true)),
        );
        self::assertSame(11, $runs->get($alice, $run)->spanDays);
        self::assertSame('2026-11-04', $runs->get($alice, $run)->endDate);
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $unknown->id, offsetSeconds: 1),
            '4',
        );
        self::assertNull($runs->get($alice, $run)->spanDays);
    }

    public function testSpanUsesCurrentExceptionsWithoutHiddenEntryOrFutureFormatLeakage(): void
    {
        $programme = $this->programme();
        $visible = $this->api->entries->create($this->owner, $this->entry($programme));
        $hidden = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '2', 'hidden-day', RelativeTimeDefinition::date(99)),
        );
        $this->api->entries->update(
            $this->owner,
            $hidden->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $alice = $this->accounts->active('Alice', 'progress-alice@example.invalid');
        $runs = (new CoreFactory($this->connection, $this->accounts->clock))->programmeRuns();
        $run = Identity::create();
        $ownerRun = Identity::create();
        $runs->start($alice, $run, $programme, '2026-10-25', 'UTC');
        $runs->start($this->owner, $ownerRun, $programme, '2026-10-25', 'UTC');
        self::assertSame(1, $runs->get($alice, $run)->spanDays);
        self::assertSame(100, $runs->get($this->owner, $ownerRun)->spanDays);
        $rule = $this->rule($visible->id);
        $override = Identity::create();
        $this->connection->insert('occurrence_override', [
            'public_uuid' => $override->bytes(),
            'rule_id' => $rule['id'],
            'original_key' => 'unit',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        self::assertSame(0, $runs->get($alice, $run)->spanDays);
        $this->connection->update(
            'occurrence_override',
            [
                'action' => 'move',
                'replacement_shape' => 'date',
                'start_date' => '2027-04-01',
                'end_date' => '2027-04-02',
            ],
            ['rule_id' => $rule['id']],
        );
        self::assertSame(159, $runs->get($alice, $run)->spanDays);
        self::assertSame('2027-04-01', $runs->get($alice, $run)->endDate);
        $this->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"urn:invented:future:99","data":{}}'],
            ['id' => $rule['id']],
        );
        self::assertNull($runs->get($alice, $run)->spanDays);
        self::assertNull($runs->get($alice, $run)->endDate);
        $version = $this->connection->fetchOne('SELECT time_data_version FROM core_installation WHERE id=1');
        $this->connection->update('core_installation', ['time_data_version' => 'synthetic-old-time-data'], ['id' => 1]);
        try {
            self::assertNull($runs->page($alice)->items[0]->spanDays);
            self::assertSame('ended', $runs->end($alice, $run)->state);
        } finally {
            $this->connection->update('core_installation', ['time_data_version' => $version], ['id' => 1]);
        }
    }

    public function testPublicOutlineOrdersLogicalDaysAndKeepsRepeatedPlacementIdentity(): void
    {
        $programme = $this->programme();
        $late = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '1', 'late', RelativeTimeDefinition::zoned(2, '09:30:00', 1800)),
        );
        $early = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '2', 'early', RelativeTimeDefinition::date(0)),
        );
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $early->id, offsetDays: 7),
            '3',
        );
        $reader = (new CoreFactory($this->connection, $this->accounts->clock))->programmeReader(
            str_repeat('synthetic-outline-', 3),
        );
        $first = $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1));
        self::assertSame(1, $first->items[0]->programmeDay);
        self::assertSame((string) $early->id, (string) $first->items[0]->publication->id);
        self::assertNotNull($first->nextCursor);
        $second = $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1, cursor: $first->nextCursor));
        self::assertSame(3, $second->items[0]->programmeDay);
        self::assertSame('09:30:00.000000', $second->items[0]->clock);
        self::assertSame((string) $late->id, (string) $second->items[0]->publication->id);
        $third = $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1, cursor: $second->nextCursor));
        self::assertSame(8, $third->items[0]->programmeDay);
        self::assertSame((string) $early->id, (string) $third->items[0]->publication->id);
        self::assertNotSame($first->items[0]->placementPath, $third->items[0]->placementPath);
        self::assertNull($third->nextCursor);
        self::assertSame(1, $first->subscriberCount); // The creator follows the newly created collection.
        self::assertNull($first->programme->publisher); // Default private publisher is independently protected.
        $this->refused(
            fn() => $reader->read(
                $this->owner,
                $programme,
                new ProgrammeOutlineQuery(pageSize: 1, cursor: $first->nextCursor),
            ),
            'cursor.restart_required',
        );
        $this->refused(
            fn() => $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 2, cursor: $first->nextCursor)),
            'cursor.restart_required',
        );
    }

    public function testOutlineUsesCurrentVisibilityAndLeavesUnsupportedTimeIdentifiable(): void
    {
        $programme = $this->programme();
        $visible = $this->api->entries->create($this->owner, $this->entry($programme));
        $hidden = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '2', 'hidden-outline', RelativeTimeDefinition::date(99)),
        );
        $this->api->entries->update(
            $this->owner,
            $hidden->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $reader = (new CoreFactory($this->connection, $this->accounts->clock))->programmeReader(
            str_repeat('synthetic-outline-', 3),
        );
        $page = $reader->read(null, $programme);
        self::assertCount(1, $page->items);
        self::assertSame(1, $page->items[0]->programmeDay);
        self::assertStringNotContainsString((string) $hidden->id, serialize($page));
        $rule = $this->rule($visible->id);
        $this->connection->update(
            'time_rule',
            ['parameters' => '{"schema":"urn:invented:future:99","data":{}}'],
            ['id' => $rule['id']],
        );
        $unknown = $reader->read(null, $programme);
        self::assertCount(1, $unknown->items);
        self::assertSame((string) $visible->id, (string) $unknown->items[0]->publication->id);
        self::assertNull($unknown->items[0]->programmeDay);
        self::assertNull($unknown->items[0]->clock);
        $this->api->collections->update(
            $this->owner,
            $programme,
            '3',
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->refused(fn() => $reader->read(null, $programme), 'resource.not_found');
    }

    public function testProgrammeFilterPaginatesBeforeLimitingAndCountIsDistinctActiveHumans(): void
    {
        $programme = $this->programme();
        $other = $this->programme('other-outline');
        $alice = $this->accounts->active('Alice', 'outline-alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'outline-bob@example.invalid');
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $runs = $factory->programmeRuns();
        $ids = [
            Identity::fromString('00000000-0000-4000-8000-000000000001'),
            Identity::fromString('00000000-0000-4000-8000-000000000002'),
            Identity::fromString('00000000-0000-4000-8000-000000000003'),
        ];
        $runs->start($alice, $ids[0], $other, '2026-10-25', 'UTC');
        $runs->start($alice, $ids[1], $programme, '2026-10-25', 'UTC');
        $runs->start($alice, $ids[2], $programme, '2026-11-01', 'Pacific/Apia');
        $bobRun = Identity::create();
        $runs->start($bob, $bobRun, $programme, '2026-11-10', 'UTC');
        $page = $runs->page($alice, limit: 1, programme: $programme);
        self::assertCount(1, $page->items);
        self::assertSame((string) $ids[1], (string) $page->items[0]->id);
        self::assertSame(
            (string) $ids[2],
            (string) $runs->page($alice, after: $page->nextAfter, limit: 1, programme: $programme)->items[0]->id,
        );
        $reader = $factory->programmeReader(str_repeat('synthetic-outline-', 3));
        self::assertSame(3, $this->subscriberCount($reader, $programme));
        $runs->end($alice, $ids[1]);
        self::assertSame(3, $this->subscriberCount($reader, $programme));
        $runs->end($bob, $bobRun);
        self::assertSame(2, $this->subscriberCount($reader, $programme));
        $this->api->collections->update(
            $this->owner,
            $programme,
            '1',
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->refused(fn() => $runs->page($alice, programme: $programme), 'resource.not_found');
        self::assertCount(
            2,
            $runs->page($alice)->items,
        ); // Own metadata still permits removal; no guessed private root filter.
    }

    /** @phpstan-impure */
    private function subscriberCount(ProgrammeReaderInterface $reader, Identity $programme): int
    {
        return $reader->read(null, $programme)->subscriberCount;
    }

    public function testOutlineStrictCursorIgnoresHiddenEditsAndRestartsOnVisibleRuleChange(): void
    {
        $programme = $this->programme();
        $early = $this->api->entries->create($this->owner, $this->entry($programme));
        $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '2', 'strict-later', RelativeTimeDefinition::date(2)),
        );
        $hidden = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '3', 'strict-hidden', RelativeTimeDefinition::date(99)),
        );
        $this->api->entries->update(
            $this->owner,
            $hidden->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $configured = SyntheticDatabase::withReadPolicy(
            $this->connection,
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $reader = (new CoreFactory($configured, $this->accounts->clock))->programmeReader(
            str_repeat('synthetic-outline-', 3),
        );
        $first = $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1));
        $this->api->entries->update(
            $this->owner,
            $hidden->id,
            '2',
            EntryPatch::in('en')->withTitle('A private change'),
        );
        $next = $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1, cursor: $first->nextCursor));
        self::assertSame(3, $next->items[0]->programmeDay);
        $series = Identity::fromString((string) $this->view($early->id)->rules[0]['id']);
        $this->api->entries->update(
            $this->owner,
            $early->id,
            '1',
            EntryPatch::in('en')->withRelativeTime(RelativeTimeDefinition::date(4), series: $series),
        );
        $this->refused(
            fn() => $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1, cursor: $first->nextCursor)),
            'cursor.restart_required',
        );
    }

    public function testOutlineNestedAndElapsedPlacementsNeverInventDatesOrShiftedClocks(): void
    {
        $programme = $this->programme();
        $branch = $this->programme('outline-branch');
        $entry = $this->api->entries->create(
            $this->owner,
            $this->entry($branch, '1', 'nested-outline', RelativeTimeDefinition::zoned(1, '09:30:00', 1800)),
        );
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $branch, offsetDays: 2),
            '1',
        );
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $entry->id, offsetDays: 7, offsetSeconds: 60),
            '2',
        );
        $reader = (new CoreFactory($this->connection, $this->accounts->clock))->programmeReader(
            str_repeat('synthetic-outline-', 3),
        );
        $page = $reader->read(null, $programme);
        self::assertSame([4, 9], array_map(static fn($item): ?int => $item->programmeDay, $page->items));
        self::assertSame('09:30:00.000000', $page->items[0]->clock);
        self::assertNull($page->items[1]->clock);
        self::assertSame(60, $page->items[1]->elapsedShiftSeconds);
        self::assertTrue($page->items[1]->startDependent);
        $rule = $this->rule($entry->id);
        $this->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule['id'],
            'original_key' => 'unit',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $changed = $reader->read(null, $programme);
        self::assertCount(
            2,
            $changed->items,
        ); // Authored entries remain identifiable; this is not a dated occurrence list.
        self::assertNull($changed->items[0]->programmeDay);
        self::assertTrue($changed->items[0]->startDependent);
    }

    public function testProductionFamiliesShareOneMonthStreamWithDedupIgnoreAndIndependentEnding(): void
    {
        $programme = $this->programme();
        $entry = $this->api->entries->create($this->owner, $this->entry($programme));
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $entry->id, offsetDays: 2),
            '2',
        );
        $alice = $this->accounts->active('Alice', 'mixed-month-alice@example.invalid');
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $runs = $factory->programmeRuns();
        $first = Identity::create();
        $second = Identity::create();
        $runs->start($alice, $first, $programme, '2026-11-01', 'Europe/Berlin');
        $runs->start($alice, $second, $programme, '2026-11-01', 'Pacific/Apia');
        $fixed = FixedTimeDefinition::date('2026-11-01');
        $event = $this->api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.event', 'en', 'One shared event', 'mixed-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $fixed,
            ),
        );
        $calendars = [];
        foreach (['a', 'b'] as $suffix) {
            $calendar = $this->api->collections->create(
                $this->owner,
                new PublicationDraft(
                    $this->publisher,
                    'calendify.calendar',
                    'en',
                    'Mixed calendar ' . $suffix,
                    'mixed-calendar-' . $suffix,
                    '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                    'public',
                    'published',
                ),
            );
            $this->api->collections->attach(
                $this->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                '1',
            );
            $calendars[] = $calendar->id;
        }
        $conference = $this->api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.event',
                'en',
                'Mixed conference',
                'mixed-conference',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01', '2026-11-04'),
            ),
        );
        $schedule = $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.schedule',
                'en',
                'Mixed schedule',
                'mixed-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $conference->id,
                contextVersion: '1',
            ),
        );
        $session = $this->api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.session',
                'en',
                'Mixed session',
                'mixed-session',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T23:30:00', '2026-11-02T00:30:00', 'Europe/Berlin'),
                context: $schedule->id,
                contextVersion: '1',
            ),
        );
        $marks = $factory->personalMarks();
        foreach ($calendars as $calendar) {
            $marks->set($alice, $calendar, 'follow', true);
        }
        $marks->set($alice, $event->id, 'like', true);
        $marks->set($alice, $session->id, 'like', true);
        $items = $this->monthItems($alice);
        self::assertCount(6, $items);
        self::assertCount(
            6,
            array_unique(array_map(static fn($item): string => bin2hex($item->target->digest()), $items)),
        );
        self::assertCount(
            1,
            array_filter($items, static fn($item): bool => $item->target->publication->bytes() === $event->id->bytes()),
        );
        self::assertCount(4, array_filter($items, static fn($item): bool => null !== $item->target->run));
        $marks->set($alice, $event->id, 'ignore', true);
        self::assertCount(5, $this->monthItems($alice));
        $marks->set($alice, $calendars[0], 'follow', false);
        self::assertCount(5, $this->monthItems($alice));
        $marks->set($alice, $event->id, 'ignore', false);
        self::assertCount(6, $this->monthItems($alice));
        $marks->set($alice, $calendars[1], 'follow', false);
        $marks->set($alice, $event->id, 'like', false);
        self::assertCount(5, $this->monthItems($alice));
        $runs->end($alice, $first);
        self::assertCount(3, $this->monthItems($alice));
        $runs->end($alice, $second);
        self::assertCount(1, $this->monthItems($alice));
        $this->api->entries->update(
            $this->owner,
            $session->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertCount(0, $this->monthItems($alice));
    }

    /** @phpstan-impure
     * @return list<OccurrenceItem>
     */
    private function monthItems(AuthenticatedAccount $actor): array
    {
        $reader = (new CoreFactory($this->connection, $this->accounts->clock))->personalStreamReader(
            str_repeat('synthetic-mixed-month-', 3),
        );
        $items = [];
        $after = null;
        do {
            $page = $reader->read(
                $actor,
                new OccurrenceQuery('2026-11-01', '2026-12-01', 'Europe/Berlin', pageSize: 2, after: $after),
            );
            array_push($items, ...$page->items);
            $after = $page->nextCursor;
        } while (null !== $after);

        return $items;
    }

    public function testRunExportsRetainCurrentAnchorsPathsAndUidsWithoutOtherStarts(): void
    {
        $programme = $this->programme();
        $entry = $this->api->entries->create($this->owner, $this->entry($programme));
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $entry->id, offsetDays: 2),
            '2',
        );
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $runs = $factory->programmeRuns();
        $alice = $this->accounts->active('ExportAlice', 'export-alice@example.invalid');
        $bob = $this->accounts->active('ExportBob', 'export-bob@example.invalid');
        $first = Identity::create();
        $second = Identity::create();
        $foreign = Identity::create();
        $runs->start($alice, $first, $programme, '2005-02-03', 'Europe/Berlin');
        $runs->start($alice, $second, $programme, '2027-03-28', 'Pacific/Honolulu');
        $runs->start($bob, $foreign, $programme, '2005-02-03', 'UTC');
        $exports = $factory->publicationExports(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = OccurrenceQuery::forProgrammeRun($runs->get($alice, $first));
        self::assertSame(['2005-02-03', '2005-02-06'], [$query->dateFrom, $query->dateUntil]);
        $read = $exports->exportProgrammeRun($alice, $first, $query, 'ics');
        self::assertSame(2, $read->eventCount);
        $calendar = Reader::read($read->body);
        self::assertInstanceOf(VCalendar::class, $calendar);
        $events = $calendar->select('VEVENT');
        $uids = array_map(static fn($event): string => (string) $event->UID, $events);
        self::assertCount(2, array_unique($uids));
        self::assertSame(['20050203', '20050205'],
            array_map(static fn($event): string => (string) $event->DTSTART, $events));
        foreach (['rss', 'atom'] as $format) {
            $output = $exports->exportProgrammeRun($alice, $first, $query, $format);
            $document = new DOMDocument();
            self::assertTrue($document->loadXML($output->body, LIBXML_NONET));
            self::assertSame(2, $output->eventCount);
            self::assertStringNotContainsString((string) $foreign, $output->body);
            self::assertStringNotContainsString((string) $second, $output->body);
        }
        $other = Reader::read(
            $exports->exportProgrammeRun(
                $alice,
                $second,
                OccurrenceQuery::forProgrammeRun($runs->get($alice, $second)),
                'ics',
            )->body,
        );
        self::assertInstanceOf(VCalendar::class, $other);
        self::assertSame([],
            array_intersect(
                $uids,
                array_map(static fn($event): string => (string) $event->UID, $other->select('VEVENT')),
            ));
        $series = Identity::fromBytes((string) $this->rule($entry->id)['public_uuid']);
        $this->api->entries->update(
            $this->owner,
            $entry->id,
            '1',
            EntryPatch::in('en')->withRelativeTime(RelativeTimeDefinition::date(1), series: $series),
        );
        $current = Reader::read(
            $exports->exportProgrammeRun(
                $alice,
                $first,
                OccurrenceQuery::forProgrammeRun($runs->get($alice, $first)),
                'ics',
            )->body,
        );
        self::assertInstanceOf(VCalendar::class, $current);
        self::assertSame(
            $uids,
            array_map(static fn($event): string => (string) $event->UID, $current->select('VEVENT')),
        );
        self::assertSame(['20050204', '20050206'],
            array_map(static fn($event): string => (string) $event->DTSTART, $current->select('VEVENT')));
        $this->api->entries->create(
            $this->owner,
            $this->entry($programme, $this->view($programme)->version, 'added-export', RelativeTimeDefinition::date(9)),
        );
        $grown = OccurrenceQuery::forProgrammeRun($runs->get($alice, $first));
        self::assertSame('2005-02-13', $grown->dateUntil);
        self::assertSame(3, $exports->exportProgrammeRun($alice, $first, $grown, 'ics')->eventCount);
        $this->refused(fn() => $exports->exportProgrammeRun($bob, $first, $grown, 'ics'), 'resource.not_found');
        $this->refused(fn() => $exports->exportProgrammeRun($this->owner, $first, $grown, 'ics'), 'resource.not_found');
        $runs->end($alice, $first);
        $this->refused(fn() => $exports->exportProgrammeRun($alice, $first, $grown, 'ics'), 'resource.not_found');
        $this->api->collections->update(
            $this->owner,
            $programme,
            $this->view($programme)->version,
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->refused(
            fn() => $exports->exportProgrammeRun(
                $alice,
                $second,
                new OccurrenceQuery('2027-03-28', '2027-04-28'),
                'ics',
            ),
            'resource.not_found',
        );
    }

    /** @phpstan-impure */
    public function testOutlineCriteriaAndRanksSelectReadableEntriesBeforePaging(): void
    {
        $programme = $this->programme();
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $entries = [];
        foreach (
            [
                'Workshop basic',
                'Workshop Workshop advanced',
                'Other',
                'Workshop Workshop Workshop private',
            ] as $index => $title
        ) {
            $entry = $this->api->entries->create(
                $this->owner,
                $this->entry(
                    $programme,
                    $this->view($programme)->version,
                    'ranked-entry-' . $index,
                    RelativeTimeDefinition::date($index),
                ),
            );
            $this->api->entries->update($this->owner, $entry->id, '1', EntryPatch::in('en')->withTitle($title));
            $entries[] = $entry->id;
        }
        $category = $factory
            ->categories()->create($this->owner, $this->publisher, new CategoryDetails('workshops', 'Workshops'));
        $hiddenCategory = $factory
            ->categories()->create(
                $this->owner,
                $this->publisher,
                new CategoryDetails('private-workshops', 'Private category'),
            );
        $place = $factory
            ->locations()->create($this->owner, $this->publisher, new LocationDetails('Workshop place'))->id;
        foreach ([0, 1, 3] as $index) {
            $id = $entries[$index];
            $this->api->entries->update(
                $this->owner,
                $id,
                $this->view($id)->version,
                EntryPatch::in('en')->withCategories(
                    new CategorySelection([3 === $index ? $hiddenCategory->id : $category->id]),
                ),
            );
            $this->api->entries->update(
                $this->owner,
                $id,
                $this->view($id)->version,
                EntryPatch::in('en')->withExistingLocation($place),
            );
        }
        $this->api->entries->update(
            $this->owner,
            $entries[3],
            $this->view($entries[3])->version,
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($programme, $entries[1], offsetDays: 8),
            $this->view($programme)->version,
        );
        $reader = $factory->programmeReader(str_repeat('synthetic-outline-', 3));
        $query = new ProgrammeOutlineQuery(
            pageSize: 1,
            categories: [(string) $category->id],
            locations: [(string) $place],
            text: 'workshop',
            sort: 'relevance',
            options: true,
        );
        $page = $reader->read(null, $programme, $query);
        self::assertSame((string) $entries[1], (string) $page->items[0]->publication->id);
        self::assertSame(2, $page->items[0]->programmeDay);
        self::assertSame(['Workshops'], array_column($page->filterOptions['categories'], 'label'));
        self::assertSame(['Workshop place'], array_column($page->filterOptions['locations'], 'label'));
        self::assertStringNotContainsString((string) $hiddenCategory->id, serialize($page));
        self::assertStringNotContainsString((string) $entries[3], serialize($page));
        $second = $reader->read(
            null,
            $programme,
            new ProgrammeOutlineQuery(
                pageSize: 1,
                cursor: $page->nextCursor,
                categories: [(string) $category->id],
                locations: [(string) $place],
                text: 'workshop',
                sort: 'relevance',
                options: true,
            ),
        );
        self::assertSame((string) $entries[1], (string) $second->items[0]->publication->id);
        self::assertSame(10, $second->items[0]->programmeDay);
        self::assertNotSame($page->items[0]->placementPath, $second->items[0]->placementPath);
        self::assertCount(
            0,
            $reader->read(null, $programme, new ProgrammeOutlineQuery(categories: [(string) Identity::create()]))->items,
        );
        self::assertCount(
            0,
            $reader->read(null, $programme, new ProgrammeOutlineQuery(locations: [(string) Identity::create()]))->items,
        );
        $this->refused(
            fn() => $reader->read(
                null,
                $programme,
                new ProgrammeOutlineQuery(pageSize: 1, cursor: $page->nextCursor, text: 'workshop', sort: 'popular'),
            ),
            'cursor.restart_required',
        );
        $marks = $factory->personalMarks();
        $other = $this->accounts->active('OutlineReader', 'outline-reader@example.invalid');
        $marks->set($this->owner, $entries[0], 'like', true);
        $marks->set($this->owner, $entries[1], 'like', true);
        $marks->set($other, $entries[1], 'like', true);
        $popular = $reader->read(null, $programme, new ProgrammeOutlineQuery(sort: 'popular'));
        self::assertSame([2, 10, 1, 3], array_map(static fn($item) => $item->programmeDay, $popular->items));
        self::assertStringNotContainsString((string) $other->id, serialize($popular));
        self::assertSame([], $popular->filterOptions);
    }

    public function testOutlineStrictRankCursorsIgnorePrivateCountsAndRestartOnVisibleCounts(): void
    {
        $programme = $this->programme();
        $first = $this->api->entries->create($this->owner, $this->entry($programme));
        $second = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '2', 'later-ranked', RelativeTimeDefinition::date(2)),
        );
        $hidden = $this->api->entries->create(
            $this->owner,
            $this->entry($programme, '3', 'private-ranked', RelativeTimeDefinition::date(3)),
        );
        $this->api->entries->update(
            $this->owner,
            $hidden->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $marks = $factory->personalMarks();
        $marks->set($this->owner, $first->id, 'like', true);
        $configured = SyntheticDatabase::withReadPolicy(
            $this->connection,
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $reader = (new CoreFactory($configured, $this->accounts->clock))->programmeReader(
            str_repeat('synthetic-outline-', 3),
        );
        $page = $reader->read(null, $programme, new ProgrammeOutlineQuery(pageSize: 1, sort: 'popular'));
        $marks->set($this->owner, $hidden->id, 'like', true);
        $next = $reader->read(
            null,
            $programme,
            new ProgrammeOutlineQuery(pageSize: 1, cursor: $page->nextCursor, sort: 'popular'),
        );
        self::assertSame((string) $second->id, (string) $next->items[0]->publication->id);
        $marks->set($this->owner, $second->id, 'like', true);
        $this->refused(
            fn() => $reader->read(
                null,
                $programme,
                new ProgrammeOutlineQuery(pageSize: 1, cursor: $page->nextCursor, sort: 'popular'),
            ),
            'cursor.restart_required',
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
        $first = $this->accounts->active('Administrator', 'admin@example.invalid');
        InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])->claimFirstAdministrator(
            $first->id,
        );
        $this->owner = $this->accounts->active('ProgrammeOwner', 'programme-owner@example.invalid');
        $this->accounts->grant($this->owner, $this->accounts->role(['publisher.create']));
        $this->api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $this->publisher = $this->api->accounts->createManaged($this->owner, 'Invented reusable programmes')->id;
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
