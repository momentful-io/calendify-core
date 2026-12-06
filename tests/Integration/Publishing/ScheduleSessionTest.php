<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Module\Publishing\Locations;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ScheduleSessionTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private AuthenticatedAccount $admin;
    private AuthenticatedAccount $owner;
    private Identity $publisher;
    private TypeRegistry $types;
    private Publications $publications;

    public function testAuthoringCreatesCanonicalScheduleAndCrossMidnightSessionAtomically(): void
    {
        $event = $this->event();
        $schedule = $this->publications->create($this->owner, $this->schedule($event));
        $session = $this->publications->create($this->owner, $this->session($schedule->id));
        self::assertSame(
            $this->internal($event),
            (string) $this->connection->fetchOne(
                'SELECT context_content_id FROM collection WHERE id=?',
                [$this->internal($schedule->id)],
            ),
        );
        self::assertSame(
            $this->internal($schedule->id),
            (string) $this->connection->fetchOne(
                'SELECT canonical_schedule_id FROM content WHERE id=?',
                [$this->internal($session->id)],
            ),
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM collection_item WHERE collection_id=? AND child_id=?',
                [$this->internal($schedule->id), $this->internal($session->id)],
            ),
        );
        $view = $this->publications->get(null, $session->id);
        self::assertNotNull($view);
        self::assertSame('calendify.session', $view->type);
        self::assertSame('Europe/Berlin', $view->rules[0]['timezone']);
        self::assertSame('2026-11-01 22:30:00.000000', $view->rules[0]['startUtc']);
        self::assertSame('2026-11-01 23:30:00.000000', $view->rules[0]['endUtc']);
        self::assertSame(
            'Engineering',
            json_decode($view->payload, true, flags: \JSON_THROW_ON_ERROR)['data']['track'],
        );
        self::assertSame('2', $this->publications->get($this->owner, $event)?->version);
        self::assertSame('2', $this->publications->get($this->owner, $schedule->id)?->version);
        self::assertSame('1', $view->version);
    }

    private function event(): Identity
    {
        return $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.event',
                'en',
                'Invented event',
                'invented-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01', '2026-11-03'),
            ),
        )->id;
    }

    private function schedule(
        Identity $event,
        string $version = '1',
        string $slug = 'invented-schedule',
    ): PublicationDraft {
        return new PublicationDraft(
            $this->publisher,
            'calendify.schedule',
            'en',
            'Invented schedule',
            $slug,
            '{"schema":"urn:calendify:payload:collection-schedule:1","data":{"sourceUrl":"https://example.invalid/informational-only"}}',
            'public',
            'published',
            context: $event,
            contextVersion: $version,
        );
    }

    private function session(
        Identity $schedule,
        string $version = '1',
        string $slug = 'invented-session',
    ): PublicationDraft {
        return new PublicationDraft(
            $this->publisher,
            'calendify.session',
            'en',
            'Invented session',
            $slug,
            '{"schema":"urn:calendify:payload:content-session:1","data":{"track":"Engineering","format":"Talk","recordingUrl":"https://example.invalid/recording"}}',
            'public',
            'published',
            $this->sessionTime(),
            body: 'Invented description',
            context: $schedule,
            contextVersion: $version,
        );
    }

    private function sessionTime(): FixedTimeDefinition
    {
        return FixedTimeDefinition::zoned('2026-11-01T23:30:00', '2026-11-02T00:30:00', 'Europe/Berlin');
    }

    private function internal(Identity $id): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT id FROM publication WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testStaleMissingAndForeignContextsCannotCreateOrphanResources(): void
    {
        $event = $this->event();
        $schedule = $this->publications->create($this->owner, $this->schedule($event));
        $this->refused(fn() => $this->publications->create($this->owner, $this->schedule($event)),
            'write.precondition_failed');
        $foreign = $this->accounts->active('Foreign', 'foreign@example.invalid');
        $this->refused(fn() => $this->publications->create($foreign, $this->session($schedule->id)), 'access.denied');
        $missing = new PublicationDraft(
            $this->publisher, 'calendify.session', 'en', 'No parent', 'missing-parent',
            '{"schema":"urn:calendify:payload:content-session:1","data":{}}', time: $this->sessionTime(),
        );
        $this->refused(fn() => $this->publications->create($this->owner, $missing), 'publication.context_required');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Invalid contextual authoring succeeded.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testQuotaAndIncompleteSessionTimesRollBackTheWholeCreation(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $limited = InjectedServices::make(
            Publications::class,
            [$this->connection, $this->accounts->clock, $this->types, 'maxMembers' => 1],
        );
        $limited->create($this->owner, $this->session($schedule->id));
        $this->refused(fn() => $limited->create($this->owner, $this->session($schedule->id, '2', 'over-quota')),
            'limits.members_exhausted');
        $invalid = new PublicationDraft(
            $this->publisher, 'calendify.session', 'en', 'Missing end', 'missing-end',
            '{"schema":"urn:calendify:payload:content-session:1","data":{}}', time: FixedTimeDefinition::zoned(
                '2026-11-01T12:00:00',
                null,
                'Europe/Berlin',
            ),
            context: $schedule->id, contextVersion: '2',
        );
        $this->refused(fn() => $limited->create($this->owner, $invalid), 'publication.type_invalid');
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertSame('2', $this->publications->get($this->owner, $schedule->id)?->version);
    }

    public function testCreationUsesParentScopedAuthorityWithoutPublisherWideGrants(): void
    {
        $event = $this->event();
        $editor = $this->accounts->active('Scoped', 'scoped@example.invalid');
        $role = $this->accounts->role(['event.manage', 'schedule.create_for_event', 'collection.publish']);
        $roleId = Identity::fromBytes(
            (string) $this->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $editor->id,
            $roleId,
            TestAccounts::roleVersionFor($this->connection, $roleId),
            RoleScope::publication($event),
        );
        $editor = $this->accounts->login->password('Scoped', TestAccounts::PASSWORD, $this->accounts->address);
        $version = $this->publications->get($this->owner, $event)->version ?? throw new LogicException(
            'Synthetic event missing.',
        );
        $preflight = InjectedServices::make(EditorialWorkspace::class, [$this->connection, $this->types])->creation(
            $editor,
            $this->publisher,
            'calendify.schedule',
            $event,
        );
        self::assertSame($version, $preflight->contextVersion);
        self::assertContains('calendify.schedule', $preflight->publishableTypes);
        $schedule = $this->publications->create($editor, $this->schedule($event, $version));
        self::assertSame('calendify.schedule', $this->publications->get(null, $schedule->id)?->type);
        $this->refused(fn() => $this->publications->create($editor, $this->session($schedule->id)), 'access.denied');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testAnotherScheduleCannotClaimAnExistingCanonicalSession(): void
    {
        $event = $this->event();
        $one = $this->publications->create($this->owner, $this->schedule($event));
        $session = $this->publications->create($this->owner, $this->session($one->id));
        $two = $this->publications->create($this->owner, $this->schedule($event, '2', 'second-schedule'));
        $this->refused(fn()
            => InjectedServices::make(Memberships::class, [$this->connection, $this->accounts->clock, $this->types])
            ->attach(
                $this->owner,
                Identity::create(),
                new MembershipDraft($two->id, $session->id),
                '1',
            ), 'membership.canonical_context_mismatch');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertSame(
            $this->internal($one->id),
            (string) $this->connection->fetchOne(
                'SELECT canonical_schedule_id FROM content WHERE id=?',
                [$this->internal($session->id)],
            ),
        );
    }

    public function testEditorialPreflightOffersContextualCreationOnlyAtItsCurrentParent(): void
    {
        $event = $this->event();
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$this->connection, $this->types]);
        $standalone = $workspace->publisher($this->owner, $this->publisher);
        self::assertSame(['calendify.event', 'calendify.calendar'],
            array_map(static fn($type): string => $type->key, $standalone->creatable));
        self::assertSame(['calendify.schedule'],
            array_map(static fn($type): string => $type->key, $workspace->item($this->owner, $event)->creatableChildren),
        );
        $preflight = $workspace->creation($this->owner, $this->publisher, 'calendify.schedule', $event);
        self::assertSame('1', $preflight->contextVersion);
        self::assertSame(['calendify.schedule'],
            array_map(static fn($type): string => $type->key, $preflight->creatable));
        $schedule = $this->publications->create($this->owner, $this->schedule($event));
        self::assertSame(['calendify.event', 'calendify.session'],
            array_map(static fn($type): string => $type->key,
                $workspace->item($this->owner, $schedule->id)->creatableChildren));
        $this->refused(fn() => $workspace->creation($this->owner, $this->publisher, 'calendify.session', $event),
            'resource.not_found');
        $this->refused(fn() => $workspace->creation($this->owner, $this->publisher, 'calendify.schedule'),
            'publication.invalid_context');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testExternalTypeLinksUseTheExistingSafeInformationalUrlPolicy(): void
    {
        $event = $this->event();
        $badSchedule = new PublicationDraft(
            $this->publisher,
            'calendify.schedule',
            'en',
            'Invalid source',
            'invalid-source',
            '{"schema":"urn:calendify:payload:collection-schedule:1","data":{"sourceUrl":"ftp://example.invalid/source"}}',
            context: $event,
            contextVersion: '1',
        );
        $this->refused(fn() => $this->publications->create($this->owner, $badSchedule), 'publication.invalid_website');
        $schedule = $this->publications->create($this->owner, $this->schedule($event));
        $badSession = new PublicationDraft(
            $this->publisher,
            'calendify.session',
            'en',
            'Invalid recording',
            'invalid-recording',
            '{"schema":"urn:calendify:payload:content-session:1","data":{"recordingUrl":"ftp://example.invalid/recording"}}',
            time: $this->sessionTime(),
            context: $schedule->id,
            contextVersion: '1',
        );
        $this->refused(fn() => $this->publications->create($this->owner, $badSession), 'publication.invalid_website');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM time_rule'));
    }

    public function testTypeDataAndLanguageChangeTogetherWithoutChangingSeriesOrCanonicalMembership(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $session = $this->publications->create($this->owner, $this->session($schedule->id));
        $before = $this->publications->get($this->owner, $session->id);
        self::assertNotNull($before);
        $revision = (int) $this->connection->fetchOne(
            'SELECT read_revision FROM collection WHERE id=?',
            [$this->internal($schedule->id)],
        );
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $payload = '{"schema":"urn:calendify:payload:content-session:1","data":{"track":"Updated track","format":"Workshop","extensions":{}}}';
        $result = $edits->update(
            $this->owner,
            $session->id,
            '1',
            EntryPatch::in('en')->withPayload($payload)->withContentDetails(new ContentDetails('tentative', 'fr')),
        );
        self::assertSame('2', $result->version);
        $view = $this->publications->get($this->owner, $session->id);
        self::assertNotNull($view);
        self::assertSame('Workshop', json_decode($view->payload, true, flags: \JSON_THROW_ON_ERROR)['data']['format']);
        self::assertNotNull($view->details);
        self::assertSame('tentative', $view->details->eventStatus);
        self::assertSame('fr', $view->details->spokenLocale);
        self::assertSame($before->rules, $view->rules);
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM collection_item WHERE collection_id=? AND child_id=?',
                [$this->internal($schedule->id), $this->internal($session->id)],
            ),
        );
        self::assertGreaterThan(
            $revision,
            (int) $this->connection->fetchOne(
                'SELECT read_revision FROM collection WHERE id=?',
                [$this->internal($schedule->id)],
            ),
        );
        $edits->update(
            $this->owner,
            $session->id,
            '2',
            EntryPatch::in('en')->withPayload($payload)->withContentDetails(new ContentDetails('tentative')),
        );
        self::assertNull($this->publications->get($this->owner, $session->id)?->details?->spokenLocale);
        $source = '{"schema":"urn:calendify:payload:collection-schedule:1","data":{"sourceUrl":"https://example.invalid/updated-source"}}';
        $edits->update($this->owner, $schedule->id, '2', EntryPatch::in('en')->withPayload($source));
        $updated = $this->publications->get($this->owner, $schedule->id);
        self::assertNotNull($updated);
        self::assertSame(
            'https://example.invalid/updated-source',
            json_decode($updated->payload, true, flags: \JSON_THROW_ON_ERROR)['data']['sourceUrl'],
        );
    }

    public function testTypeDataRefusesUnsupportedStoredPayloadWhileUnrelatedTextKeepsIt(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $session = $this->publications->create($this->owner, $this->session($schedule->id));
        $this->connection->update(
            'content',
            ['attributes' => '{"schema":"urn:calendify:payload:content-session:99","data":{"future":{}}}'],
            ['id' => $this->internal($session->id)],
        );
        $before = $this->publications->get($this->owner, $session->id);
        self::assertNotNull($before);
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $this->refused(
            fn() => $edits->update(
                $this->owner,
                $session->id,
                '1',
                EntryPatch::in('en')->withPayload($this->session($schedule->id)->payload),
            ),
            'payload.wrong_selector',
        );
        self::assertSame('1', $this->publications->get($this->owner, $session->id)?->version);
        $edits->update(
            $this->owner,
            $session->id,
            '1',
            EntryPatch::in('en')->withTitle('Renamed without payload replacement'),
        );
        self::assertSame($before->payload, $this->publications->get($this->owner, $session->id)->payload);
    }

    public function testTypeDataKeepsManagementIndependentOfPrivateReadAndRejectsStaleWrites(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $draft = new PublicationDraft(
            $this->publisher,
            'calendify.session',
            'en',
            'Private session',
            'private-session',
            '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
            'private',
            'published',
            $this->sessionTime(),
            context: $schedule->id,
            contextVersion: '1',
        );
        $session = $this->publications->create($this->owner, $draft);
        $blind = $this->accounts->active('BlindDataEditor', 'blind-data@example.invalid');
        $this->accounts->grant($blind, $this->accounts->role(['session.manage']), $this->publisher);
        self::assertNull($this->publications->get($blind, $session->id));
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $payload = '{"schema":"urn:calendify:payload:content-session:1","data":{"track":"Explicit replacement"}}';
        self::assertSame(
            '2',
            $edits->update($blind, $session->id, '1', EntryPatch::in('en')->withPayload($payload))->version,
        );
        self::assertSame(
            '3',
            $edits->update($blind, $session->id, '2', EntryPatch::in('en')->withPayload($payload))->version,
        );
        self::assertNull($this->publications->get($blind, $session->id));
        $this->refused(
            fn() => $edits->update($this->owner, $session->id, '1', EntryPatch::in('en')->withPayload($payload)),
            'write.precondition_failed',
        );
        $foreign = $this->accounts->active('OtherDataEditor', 'other-data@example.invalid');
        $this->refused(fn() => $edits->update($foreign, $session->id, '3', EntryPatch::in('en')->withPayload($payload)),
            'resource.not_found');
        self::assertSame('3', $this->publications->get($this->owner, $session->id)?->version);
    }

    public function testInvalidTypeStateAndLateVersionFailureRollBackPayloadDetailsAndReadRevision(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $session = $this->publications->create($this->owner, $this->session($schedule->id));
        $before = $this->publications->get($this->owner, $session->id);
        self::assertNotNull($before);
        $revision = $this->connection->fetchOne(
            'SELECT read_revision FROM collection WHERE id=?',
            [$this->internal($schedule->id)],
        );
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $invalid = '{"schema":"urn:calendify:payload:content-session:1","data":{"recordingUrl":"ftp://example.invalid/recording"}}';
        $this->refused(
            fn() => $edits->update(
                $this->owner,
                $session->id,
                '1',
                EntryPatch::in('en')->withPayload($invalid)->withContentDetails(new ContentDetails('tentative', 'fr')),
            ),
            'publication.invalid_website',
        );
        self::assertSame($before->payload, $this->publications->get($this->owner, $session->id)?->payload);
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_type_data_revision BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.revision_unavailable'; END IF; END",
        );
        try {
            $edits->update(
                $this->owner,
                $session->id,
                '1',
                EntryPatch::in('en')->withPayload($before->payload)->withContentDetails(
                    new ContentDetails('tentative', 'fr'),
                ),
            );
            self::fail('Type data committed despite a failed final version.');
        } catch (DriverException) {
            $view = $this->publications->get($this->owner, $session->id);
            self::assertSame('1', $view->version);
            self::assertSame($before->payload, $view->payload);
            self::assertEquals($before->details, $view->details);
            self::assertSame(
                $revision,
                $this->connection->fetchOne(
                    'SELECT read_revision FROM collection WHERE id=?',
                    [$this->internal($schedule->id)],
                ),
            );
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_type_data_revision');
        }
    }

    public function testRoomsReuseLocationsAndRemovalPreservesSessionLocation(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $session = $this->publications->create($this->owner, $this->session($schedule->id));
        $places = InjectedServices::make(Locations::class, [$this->connection, $this->accounts->clock, $this->types]);
        $room = $places->create($this->owner, $this->publisher, new LocationDetails('Hall A'));
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        self::assertSame(
            '3',
            $edits->setRoom($this->owner, $schedule->id, '2', $room->id, 'https://example.invalid/stream')->version,
        );
        $view = $this->publications->get(null, $schedule->id);
        self::assertNotNull($view);
        self::assertCount(1, $view->rooms);
        self::assertSame((string) $room->id, (string) $view->rooms[0]->location->id);
        self::assertSame('https://example.invalid/stream', $view->rooms[0]->liveStreamUrl);
        self::assertTrue(
            InjectedServices::make(EditorialWorkspace::class, [$this->connection, $this->types])->item(
                $this->owner,
                $schedule->id,
            )->canEditRooms,
        );
        self::assertSame(
            (string) $room->id,
            (string) $places->forPublication($this->owner, $schedule->id, rooms: true)->items[0]->id,
        );
        $this->refused(fn() => $places->forPublication($this->owner, $schedule->id),
            'publication.location_not_supported');
        self::assertSame(
            (string) $room->id,
            (string) $places->forPublication($this->owner, $session->id)->items[0]->id,
        );
        $this->refused(fn() => $places->forPublication($this->owner, $session->id, rooms: true),
            'publication.location_not_supported');
        $edits->update($this->owner, $session->id, '1', EntryPatch::in('en')->withExistingLocation($room->id));
        $this->refused(fn() => $places->delete($this->owner, $room->id, '1'), 'location.in_use');
        $updated = $places->update($this->owner, $room->id, '1', new LocationDetails('Updated hall'));
        self::assertSame('Updated hall', $this->requiredView($schedule->id)->rooms[0]->location->details->label);
        $edits->setRoom($this->owner, $schedule->id, '3', $room->id);
        self::assertNull($this->requiredView($schedule->id)->rooms[0]->liveStreamUrl);
        $edits->setRoom($this->owner, $schedule->id, '4', $room->id, remove: true);
        self::assertSame([], $this->requiredView($schedule->id)->rooms);
        self::assertSame((string) $room->id, (string) $this->requiredView($session->id)->location?->id);
        $this->refused(fn() => $places->delete($this->owner, $room->id, $updated->version), 'location.in_use');
        $edits->update($this->owner, $session->id, '2', EntryPatch::in('en')->withoutLocation());
        $places->delete($this->owner, $room->id, $updated->version);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM location'));
    }

    /** @phpstan-impure */
    private function requiredView(Identity $id): AuthoredItem
    {
        return $this->publications->get($this->owner, $id) ?? throw new LogicException(
            'Synthetic publication missing.',
        );
    }

    public function testRoomsKeepCurrentManagementReuseAndPrivateReadIndependent(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $places = InjectedServices::make(Locations::class, [$this->connection, $this->accounts->clock, $this->types]);
        $room = $places->create($this->owner, $this->publisher, new LocationDetails('Private hall'));
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $edits->update(
            $this->owner,
            $schedule->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $blind = $this->accounts->active('BlindRoomEditor', 'blind-room@example.invalid');
        $this->accounts->grant($blind, $this->accounts->role(['schedule.manage']), $this->publisher);
        $version = $this->requiredView($schedule->id)->version;
        self::assertNull($this->publications->get($blind, $schedule->id));
        $this->refused(fn() => $edits->setRoom($blind, $schedule->id, $version, $room->id), 'access.denied');
        $this->accounts->grant($blind, $this->accounts->role(['location.use']), $this->publisher);
        $version = $this->requiredView($schedule->id)->version;
        $result = $edits->setRoom($blind, $schedule->id, $version, $room->id);
        self::assertNull($this->publications->get($blind, $schedule->id));
        $this->refused(fn() => $edits->setRoom($this->owner, $schedule->id, $version, $room->id),
            'write.precondition_failed');
        $this->refused(fn() => $edits->setRoom($this->owner, $schedule->id, $result->version, Identity::create()),
            'resource.not_found');
        $otherPublisher = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])
            ->createManaged($this->owner, 'Other invented publisher')->id;
        $foreign = $places->create($this->owner, $otherPublisher, new LocationDetails('Other hall'));
        $this->refused(fn() => $edits->setRoom($this->owner, $schedule->id, $result->version, $foreign->id),
            'resource.not_found');
        $this->refused(
            fn() => $edits->setRoom($this->owner, $schedule->id, $result->version, $room->id, 'javascript:alert(1)'),
            'publication.invalid_website',
        );
        self::assertCount(1, $this->requiredView($schedule->id)->rooms);
    }

    public function testRoomVersionRollbackAndUnknownIncomingReferencesPreserveAssociations(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $places = InjectedServices::make(Locations::class, [$this->connection, $this->accounts->clock, $this->types]);
        $room = $places->create($this->owner, $this->publisher, new LocationDetails('Guarded hall'));
        $edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $revision = $this->connection->fetchOne(
            'SELECT read_revision FROM collection WHERE id=?',
            [$this->internal($schedule->id)],
        );
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_room_revision BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.revision_unavailable'; END IF; END",
        );
        try {
            $edits->setRoom($this->owner, $schedule->id, '1', $room->id);
            self::fail('Room committed despite a failed final version.');
        } catch (DriverException) {
            self::assertSame([], $this->requiredView($schedule->id)->rooms);
            self::assertSame('1', $this->requiredView($schedule->id)->version);
            self::assertSame(
                $revision,
                $this->connection->fetchOne(
                    'SELECT read_revision FROM collection WHERE id=?',
                    [$this->internal($schedule->id)],
                ),
            );
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_room_revision');
        }
        $edits->setRoom($this->owner, $schedule->id, '1', $room->id);
        $this->connection->executeStatement(
            'CREATE TABLE synthetic_room_reference(collection_id BIGINT UNSIGNED NOT NULL,location_id BIGINT UNSIGNED NOT NULL,
            FOREIGN KEY(collection_id,location_id) REFERENCES collection_location(collection_id,location_id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $this->refused(fn() => $edits->setRoom($this->owner, $schedule->id, '2', $room->id, remove: true),
            'schedule.room_references_require_resolution');
        self::assertFalse(InjectedServices::make(DeletionReferenceQueries::class, [$this->connection])->publications());
        self::assertCount(1, $this->requiredView($schedule->id)->rooms);
    }

    public function testCollectionDeletionRemovesRoomAssociationsAndKeepsReusablePlace(): void
    {
        $schedule = $this->publications->create($this->owner, $this->schedule($this->event()));
        $room = InjectedServices::make(Locations::class, [$this->connection, $this->accounts->clock, $this->types])
            ->create($this->owner, $this->publisher, new LocationDetails('Surviving hall'));
        InjectedServices::make(PublicationEdits::class, [$this->connection, $this->accounts->clock, $this->types])
            ->setRoom($this->owner, $schedule->id, '1', $room->id);
        self::assertTrue(InjectedServices::make(DeletionReferenceQueries::class, [$this->connection])->publications());
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
        $preview = $deletion->plan($this->owner, $schedule->id);
        $deletion->deleteMany($this->owner, $preview->plan->targets);
        self::assertNull($this->publications->get($this->owner, $schedule->id));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM collection_location'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM location'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
        $initial = $this->accounts->active('Administrator', 'admin@example.invalid');
        $this->admin = InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])
            ->claimFirstAdministrator($initial->id);
        $this->owner = $this->accounts->active('Owner', 'owner@example.invalid');
        $this->accounts->grant($this->owner, $this->accounts->role(['publisher.create']));
        $this->publisher = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])
            ->createManaged($this->owner, 'Invented conference')->id;
        $this->types = new TypeRegistry([new EventType(), new CalendarType(), new ScheduleType(), new SessionType()]);
        $this->publications = InjectedServices::make(
            Publications::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
