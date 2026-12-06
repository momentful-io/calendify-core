<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use SplFileInfo;

/** Real account/publication operations against disposable invented SQL and a local external erasure log. */
final class ErasurePublishingResourcesTest extends TestCase
{
    private PublicationScenario $base;
    private CoreFactory $core;
    private ErasureLog $log;
    private string $directory;

    public function testSingleConfirmationRemovesOwnedPayloadMastersAndReferencesWithExactProtectedActions(): void
    {
        $s = $this->base;
        $event = $s->event(visibility: 'private');
        $calendar = $s->calendar(visibility: 'private');
        $api = $this->core->resources();
        $place = $this->core->locations()->create($s->owner, $s->publisher, new LocationDetails('Invented place'));
        $person = $this->core
            ->people()->create(
                $s->owner,
                $s->publisher,
                new PersonDetails('Invented person', 'Private owned biography'),
            );
        $category = $this->core
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('invented', 'Invented category'));
        $write = $api->entries->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withExistingLocation($place->id),
        );
        $write = $api->entries->update(
            $s->owner,
            $event->id,
            $write->version,
            EntryPatch::in('en')->withPeople(new PeopleSelection([new PersonAssignment($person->id)])),
        );
        $api->entries->update(
            $s->owner,
            $event->id,
            $write->version,
            EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
        );
        $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1');
        $erasure = $this->api();
        $receipt = $erasure->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        foreach (
            [
                'publication',
                'publication_text',
                'content',
                'collection',
                'time_rule',
                'collection_item',
                'person',
                'location',
                'facet',
                'content_person',
                'publication_facet',
            ] as $table
        ) {
            self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM ' . $table), $table);
        }
        self::assertSame(0, (int) $s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        self::assertSame([$s->admin->id->bytes()],
            $s->connection->fetchFirstColumn(
                'SELECT a.public_uuid FROM ownership_scope o JOIN account a ON a.id=o.publisher_id',
            ));
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertCount(1, $this->log->accounts($s->accounts->clock->now()));
        self::assertFalse($receipt->cleanupPending);
        self::assertSame($s->admin->id, $api->accounts->current($s->admin)->id);
    }

    private function api(): AccountErasureInterface
    {
        $s = $this->base;

        return InjectedServices::make(
            AccountErasure::class,
            [
                $s->connection,
                $s->accounts->hasher,
                $s->accounts->clock,
                $s->accounts->limits,
                $this->log,
                new NullLogger(),
            ],
        );
    }

    public function testErasureUsesGenuineOwnershipAfterOrdinaryEditorialGrantsAreRevoked(): void
    {
        $s = $this->base;
        $s->event(visibility: 'private');
        $grants = $s->connection->fetchFirstColumn(
            'SELECT public_uuid FROM role_assignment WHERE account_id=?',
            [$s->accounts->internal($s->owner)],
        );
        foreach ($grants as $grant) {
            $this->core->roleAssignments()->revoke($s->admin, Identity::fromBytes((string) $grant));
        }
        $actor = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $receipt = $this->api()->confirm($actor, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertFalse($receipt->cleanupPending);
    }

    public function testConfirmationPreservesForeignPrivateParentsAndIndependentContentWithoutReadingTheirPayload(
    ): void {
        $s = $this->base;
        $event = $s->event();
        $other = $this->otherProvider();
        $api = $this->core->resources();
        $space = $api->accounts->createManaged($other, 'Other invented space');
        $calendar = $api->collections->create(
            $other,
            new PublicationDraft(
                $space->id,
                'calendify.calendar',
                'en',
                'Foreign private title',
                'foreign-private',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                'private',
                'published',
            ),
        );
        $api->collections->attach($other, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1');
        $recording = new QueryRecording();
        $reading = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $api->collections->update(
                $other,
                $calendar->id,
                '2',
                CollectionPatch::in('en')->withTitle('Another foreign private title'),
            );
            $this->core->personalMarks()->set($other, $event->id, 'like', true);
            self::assertNull($api->find($s->owner, $calendar->id));
            $erasure = InjectedServices::make(
                AccountErasure::class,
                [
                    $reading,
                    $s->accounts->hasher,
                    $s->accounts->clock,
                    $s->accounts->limits,
                    $this->log,
                    new NullLogger(),
                ],
            );
            $receipt = $erasure->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\bSELECT\b[\s\S]*\b(?:publication_text|account_preference)\b/i',
                    $sql,
                );
                if (preg_match('/\bSELECT\b/i', $sql) && str_contains($sql, 'FROM personal_selection')) {
                    self::assertStringContainsString('p.account_id=?', $sql);
                    self::assertStringNotContainsString('target_key', $sql);
                }
            }
        } finally {
            $reading->close();
        }
        self::assertSame('4', $s->version($calendar->id));
        self::assertSame('Another foreign private title', $api->find($other, $calendar->id)?->title);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertFalse($receipt->cleanupPending);
    }

    private function otherProvider(): AuthenticatedAccount
    {
        $s = $this->base;
        $other = $s->accounts->active('OtherOwner', 'other-owner@example.invalid');
        $this->core
            ->roleAssignments()->assign(
                $s->admin,
                $other->id,
                $s->role('calendify.provider'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.provider')),
                RoleScope::global(),
            );

        return $s->accounts->login->password('OtherOwner', TestAccounts::PASSWORD, $s->accounts->address);
    }

    public function testSingleConfirmationUsesCurrentMasterStateWithoutAnEarlierReview(): void
    {
        $s = $this->base;
        $event = $s->event();
        $person = $this->core->people()->create($s->owner, $s->publisher, new PersonDetails('Before'));
        $this->core->people()->update($s->owner, $person->id, '1', new PersonDetails('After'));
        self::assertSame('1', $s->version($event->id));
        $receipt = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM person'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertFalse($receipt->cleanupPending);
    }

    public function testUnknownMasterDependentRefusesBeforeProtectedIntentAndPreservesItsPayload(): void
    {
        $s = $this->base;
        $s->event();
        $this->core->people()->create($s->owner, $s->publisher, new PersonDetails('Referenced'));
        $s->connection->executeStatement(
            'CREATE TABLE invented_erasure_person_child (person_id BIGINT UNSIGNED NOT NULL,body VARCHAR(100),FOREIGN KEY(person_id) REFERENCES person(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        try {
            $s->connection->executeStatement(
                "INSERT INTO invented_erasure_person_child SELECT id,'Keep invented child' FROM person",
            );
            $this->refused(fn() => $this
                ->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
                'erasure.resource_reconciliation_required');
            self::assertSame(
                'Keep invented child',
                $s->connection->fetchOne('SELECT body FROM invented_erasure_person_child'),
            );
            $this->assertUnchanged(1);
        } finally {
            $s->connection->executeStatement('DROP TABLE invented_erasure_person_child');
        }
    }

    private function refused(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected ' . $code);
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    private function assertUnchanged(int $publications): void
    {
        self::assertSame($publications, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(
            'active',
            $this->base->connection->fetchOne(
                'SELECT state FROM account WHERE public_uuid=?',
                [$this->base->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(0, \count($this->log->accounts($this->base->accounts->clock->now())));
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
    }

    public function testCoownedChildBlocksSolePublisherDeletionUntilOwnershipIsResolved(): void
    {
        $s = $this->base;
        $event = $s->event();
        $other = $this->otherProvider();
        $target = new OwnershipTarget('publication', $event->id);
        $ownership = $this->core->ownership();
        $state = $ownership->state($s->owner, $target);
        $offer = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $other->id,
            role: new OwnershipRole(
                $s->role('calendify.publisher_owner'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($other, $offer->id, $offer->version);
        $version = $s->version($event->id);
        $this->refused(fn() => $this
            ->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        self::assertSame($version, $s->version($event->id));
        // The subject's custody is inherited from its publisher; the other human is the direct resource owner.
        self::assertSame(
            $other->id->bytes(),
            $s->connection->fetchOne(
                'SELECT a.public_uuid FROM ownership_member m JOIN account a ON a.id=m.account_id WHERE m.scope_id=(SELECT id FROM ownership_scope WHERE publication_id=?)',
                [$s->internal($event->id)],
            ),
        );
    }

    public function testErasureClearsMainButPreservesIndependentForeignContentAndPersonalMarks(): void
    {
        $s = $this->base;
        $calendar = $s->calendar();
        $other = $this->otherProvider();
        $api = $this->core->resources();
        $space = $api->accounts->createManaged($other, 'Independent main child space');
        $event = $api->entries->create(
            $other,
            new PublicationDraft(
                $space->id,
                'calendify.event',
                'en',
                'Independent main child',
                'independent-main-child',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1');
        $write = $api->entries->update(
            $other,
            $event->id,
            '1',
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $write = $api->entries->update(
            $other,
            $event->id,
            $write->version,
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->core->personalMarks()->set($other, $event->id, 'like', true);
        self::assertNull($api->find($s->owner, $event->id));
        $receipt = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertSame((string) ((int) $write->version + 1), $s->version($event->id));
        self::assertNull(
            $s->connection->fetchOne('SELECT main_collection_id FROM publication WHERE id=?', [$s->internal($event->id)],
            ),
        );
        self::assertSame('Independent main child', $api->find($other, $event->id)?->title);
        self::assertTrue($this->core->personalMarks()->has($other, $event->id, 'like'));
        self::assertFalse($receipt->cleanupPending);
    }

    public function testSingleConfirmationDeletesAnOwnedScheduleAndItsRoomBeforeItsLocation(): void
    {
        $s = $this->base;
        $event = $s->event();
        $api = $this->core->resources();
        $schedule = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Invented room schedule',
                'erasure-room-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'private',
                'published',
                context: $event->id,
                contextVersion: $event->version,
            ),
        );
        $location = $this->core->locations()->create($s->owner, $s->publisher, new LocationDetails('Invented room'));
        $api->collections->setRoom($s->owner, $schedule->id, $s->version($schedule->id), $location->id);
        $receipt = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->publisher->bytes()],
                [ParameterType::BINARY],
            ),
        );
        foreach (['publication', 'collection_location', 'location'] as $table) {
            self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM ' . $table), $table);
        }
        self::assertFalse($receipt->cleanupPending);
    }

    public function testIndependentRoomReferenceRefusesBeforeIntentAndPreservesItsLocation(): void
    {
        $s = $this->base;
        $location = $this->core
            ->locations()->create($s->owner, $s->publisher, new LocationDetails('Invented retained room'));
        $other = $this->otherProvider();
        $space = $this->core->resources()->accounts->createManaged($other, 'Independent room space');
        $calendar = $this->core->resources()->collections->create(
            $other,
            new PublicationDraft(
                $space->id, 'calendify.calendar', 'en', 'Independent room collection', 'independent-room-collection',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'private', 'published',
            ),
        );
        // Invented older cross-space FK footprint; this does not bypass Core in a product adapter.
        $s->connection->insert(
            'collection_location',
            [
                'collection_id' => $s->internal($calendar->id),
                'location_id' => $s->connection->fetchOne('SELECT id FROM location'),
            ],
        );
        $this->refused(fn() => $this
            ->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_location'));
        self::assertSame('Invented retained room', $s->connection->fetchOne('SELECT label FROM location'));
        self::assertSame($calendar->version, $s->version($calendar->id));
        $this->assertUnchanged(1);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->base = new PublicationScenario();
        $this->core = new CoreFactory($this->base->connection, $this->base->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-publishing-erasure-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}
