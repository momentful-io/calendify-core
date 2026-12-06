<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Doctrine\DBAL\Exception as DatabaseException;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ContentDetailsTest extends TestCase
{
    private PublicationScenario $base;
    private RecordingOperationLogger $logs;
    private PublicationEdits $edits;

    public function testCancelledContentRemainsPublishedAndDetailsDoNotChangeTimeOrModeration(): void
    {
        $created = $this->base->publications->create(
            $this->base->owner,
            new PublicationDraft(
                $this->base->publisher,
                'calendify.event',
                'de',
                'Erfundene Absage',
                'cancelled-fixture',
                '{"schema":"urn:calendify:payload:content-event:1","data":{"statusMessage":"Erfundene Nachricht"}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                details: new ContentDetails('cancelled', 'de'),
            ),
        );
        $view = $this->base->publications->get(null, $created->id);
        self::assertNotNull($view);
        self::assertNotNull($view->details);
        self::assertSame('cancelled', $view->details->eventStatus);
        self::assertSame('de', $view->details->spokenLocale);
        self::assertSame('published', $this->base->connection->fetchOne('SELECT state FROM publication'));
        $rule = $this->base->connection->fetchAssociative('SELECT public_uuid,version,temporal_digest FROM time_rule');
        InjectedServices::make(Moderation::class, [$this->base->connection, $this->base->accounts->clock])->hold(
            $this->base->admin,
            $created->id,
            '1',
            'Invented hold',
        );
        $ack = $this->edits->update(
            $this->base->owner,
            $created->id,
            '2',
            EntryPatch::in('en')->withContentDetails(new ContentDetails('tentative')),
        );
        self::assertSame('3', $ack->version);
        self::assertNull($this->base->publications->get(null, $created->id));
        self::assertSame('held', $this->base->connection->fetchOne('SELECT moderation_state FROM publication'));
        self::assertNull($this->base->connection->fetchOne('SELECT spoken_locale FROM content'));
        self::assertSame(
            $rule,
            $this->base->connection->fetchAssociative('SELECT public_uuid,version,temporal_digest FROM time_rule'),
        );
    }

    public function testManageOnlyDetailsEditPreservesOpaquePayloadAndDoesNotDeliverPrivateFields(): void
    {
        $target = $this->base->event(visibility: 'private');
        $manager = $this->base->editor('DetailsManager', ['event.manage']);
        $opaque = '{"schema":"urn:calendify:payload:content-event:99","data":{"future":"preserve"}}';
        $this->base->connection->executeStatement(
            'UPDATE content SET attributes=? WHERE id=?',
            [$opaque, $this->base->internal($target->id)],
        );
        $before = $this->base->connection->fetchOne('SELECT attributes FROM content');
        $ack = $this->edits->update(
            $manager,
            $target->id,
            '1',
            EntryPatch::in('en')->withContentDetails(new ContentDetails('rescheduled', 'en-GB')),
        );
        self::assertSame(['id', 'version', 'warnings'], array_keys(get_object_vars($ack)));
        self::assertSame([], $ack->warnings);
        self::assertNull($this->base->publications->get($manager, $target->id));
        self::assertSame($before, $this->base->connection->fetchOne('SELECT attributes FROM content'));
        self::assertSame('rescheduled', $this->base->connection->fetchOne('SELECT event_status FROM content'));
        self::assertSame('en-GB', $this->base->connection->fetchOne('SELECT spoken_locale FROM content'));
        $this->denied(
            fn() => $this->edits->update(
                $manager,
                $target->id,
                '1',
                EntryPatch::in('en')->withContentDetails(new ContentDetails()),
            ),
            'write.precondition_failed',
        );
    }

    private function denied(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected refusal: ' . $code);
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testCollectionCannotReceiveContentDetailsThroughCreationOrEditing(): void
    {
        $draft = new PublicationDraft(
            $this->base->publisher, 'calendify.calendar', 'en', 'Bad calendar details', 'bad-calendar',
            '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', details: new ContentDetails(),
        );
        $this->denied(fn() => $this->base->publications->create($this->base->owner, $draft),
            'publication.content_details_on_collection');
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        $calendar = $this->base->calendar();
        $this->denied(
            fn() => $this->edits->update(
                $this->base->owner,
                $calendar->id,
                '1',
                EntryPatch::in('en')->withContentDetails(new ContentDetails()),
            ),
            'publication.content_required',
        );
        self::assertSame('1', $this->base->version($calendar->id));
        self::assertNull($this->base->publications->get(null, $calendar->id)?->details);
    }

    public function testFailedFinalRevisionRollsBackDetailsAndPublicationRevision(): void
    {
        $target = $this->base->event();
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_details_revision_failure BEFORE UPDATE ON publication FOR EACH ROW BEGIN IF NEW.version > OLD.version THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented details revision failure'; END IF; END",
        );
        try {
            $this->edits->update(
                $this->base->owner,
                $target->id,
                '1',
                EntryPatch::in('en')->withContentDetails(new ContentDetails('cancelled', 'de')),
            );
            self::fail('The failed final revision must restore the scalar edit.');
        } catch (DatabaseException) {
            self::assertSame('1', $this->base->version($target->id));
            self::assertSame('scheduled', $this->base->connection->fetchOne('SELECT event_status FROM content'));
            self::assertNull($this->base->connection->fetchOne('SELECT spoken_locale FROM content'));
            self::assertSame([], $this->logs->matching('publication.update', 'success'));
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
        $this->base = new PublicationScenario($this->logs);
        $this->edits = InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
