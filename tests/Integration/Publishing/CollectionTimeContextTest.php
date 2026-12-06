<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\ContextCollectionType;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CollectionTimeContextTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private AuthenticatedAccount $owner;
    private CalendifyApi $api;
    private Identity $publisher;

    public function testOrdinaryCollectionPersistsDisabledTemporalPoliciesUnderStrictSql(): void
    {
        $calendar = $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.calendar', 'en', 'Ordinary calendar', 'ordinary-context-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        $policy = $this->connection->fetchAssociative(
            'SELECT c.resolve_relative_from_context,c.derive_period_from_members FROM collection c JOIN publication p ON p.id=c.id WHERE p.public_uuid=?',
            [$calendar->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertNotFalse($policy);
        self::assertSame(0, (int) $policy['resolve_relative_from_context']);
        self::assertSame(0, (int) $policy['derive_period_from_members']);
    }

    public function testScheduleContextResolvesOnceAndLaterEventEditsDoNotMoveSessions(): void
    {
        $event = $this->event(
            FixedTimeDefinition::zoned('2026-11-01T09:00:00', '2026-11-03T18:00:00', 'Europe/Berlin'),
        );
        $schedule = $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.schedule',
                'en',
                'Invented context schedule',
                'context-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event,
                contextVersion: '1',
            ),
        );
        $first = $this->api->entries->create($this->owner, $this->session($schedule->id));
        $view = $this->api->find($this->owner, $first->id);
        self::assertNotNull($view);
        self::assertSame('calendify.fixed', $view->rules[0]['provider']);
        self::assertSame('Europe/Berlin', $view->rules[0]['timezone']);
        self::assertSame('2026-11-02 22:30:00.000000', $view->rules[0]['startUtc']);
        self::assertSame('2026-11-02 23:30:00.000000', $view->rules[0]['endUtc']);
        $eventView = $this->api->find($this->owner, $event);
        self::assertNotNull($eventView);
        $this->api->entries->update(
            $this->owner,
            $event,
            $eventView->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::zoned('2026-11-10T09:00:00', '2026-11-12T18:00:00', 'America/New_York'),
                series: Identity::fromString((string) $eventView->rules[0]['id']),
            ),
        );
        self::assertSame($view->rules, $this->api->find($this->owner, $first->id)?->rules);
        $second = $this->api->entries->create($this->owner, $this->session($schedule->id, '2', 'later-context'));
        $secondView = $this->api->find($this->owner, $second->id);
        self::assertNotNull($secondView);
        self::assertSame('America/New_York', $secondView->rules[0]['timezone']);
        self::assertSame('2026-11-12 04:30:00.000000', $secondView->rules[0]['startUtc']);
        $edited = $this->api->entries->update(
            $this->owner,
            $first->id,
            $view->version,
            EntryPatch::in('en')->withRelativeTime(
                RelativeTimeDefinition::zoned(0, '10:00:00', 1800),
                series: Identity::fromString((string) $view->rules[0]['id']),
                contextTimezone: 'Europe/Lisbon',
            ),
        );
        $after = $this->api->find($this->owner, $first->id);
        self::assertNotNull($after);
        self::assertSame($view->rules[0]['id'], $after->rules[0]['id']);
        self::assertSame('calendify.fixed', $after->rules[0]['provider']);
        self::assertSame('Europe/Lisbon', $after->rules[0]['timezone']);
        self::assertSame('2026-11-10 10:00:00.000000', $after->rules[0]['startUtc']);
        self::assertSame('2026-11-10 10:30:00.000000', $after->rules[0]['endUtc']);
        self::assertSame($edited->version, $after->version);
        self::assertTrue($this->api->editorial->item($this->owner, $first->id)->resolveRelativeFromContext);
    }

    private function event(FixedTimeDefinition $time, string $slug = 'context-event'): Identity
    {
        return $this->api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.event', 'en', 'Invented context event', $slug,
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
            ),
        )->id;
    }

    private function session(
        Identity $schedule,
        string $version = '1',
        string $slug = 'context-session',
        ?FixedTimeDefinition $time = null,
        string $visibility = 'public',
    ): PublicationDraft {
        return new PublicationDraft(
            $this->publisher,
            'calendify.session',
            'en',
            'Invented contextual session',
            $slug,
            '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
            $visibility,
            'published',
            $time ?? RelativeTimeDefinition::zoned(1, '23:30:00', 3600),
            context: $schedule,
            contextVersion: $version,
        );
    }

    public function testExplicitDatesInheritOnlyTheTimezoneAndRetainFoldEndAndSeriesIdentity(): void
    {
        $event = $this->event(
            FixedTimeDefinition::zoned('2026-10-24T09:00:00', '2026-10-24T18:00:00', 'Europe/Berlin'),
        );
        $schedule = $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.schedule',
                'en',
                'Explicit date schedule',
                'explicit-date-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event,
                contextVersion: '1',
            ),
        );
        $input = new ContextTimeInput(
            '2026-10-25T02:30:00',
            '2026-10-25T02:45:00',
            FoldPolicy::Earlier,
            FoldPolicy::Later,
            'elapsed',
        );
        $created = $this->api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.session',
                'en',
                'Explicit repeated clock',
                'explicit-repeated-clock',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                $input,
                context: $schedule->id,
                contextVersion: '1',
            ),
        );
        $before = $this->api->find($this->owner, $created->id);
        self::assertNotNull($before);
        self::assertSame('calendify.fixed', $before->rules[0]['provider']);
        self::assertSame('2026-10-25 00:30:00.000000', $before->rules[0]['startUtc']);
        self::assertSame('2026-10-25 01:45:00.000000', $before->rules[0]['endUtc']);
        self::assertSame('Europe/Berlin', $before->rules[0]['timezone']);
        $eventView = $this->api->find($this->owner, $event);
        self::assertNotNull($eventView);
        $this->api->entries->update(
            $this->owner,
            $event,
            $eventView->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::zoned('2026-11-10T09:00:00', '2026-11-12T18:00:00', 'America/New_York'),
                series: Identity::fromString((string) $eventView->rules[0]['id']),
            ),
        );
        self::assertSame($before->rules, $this->api->find($this->owner, $created->id)?->rules);
        $this->api->entries->update(
            $this->owner,
            $created->id,
            $before->version,
            EntryPatch::in('en')->withFixedTime(
                new ContextTimeInput('2026-11-03T23:30:00.123456', '2026-11-04T00:30:00.123456'),
                series: Identity::fromString((string) $before->rules[0]['id']),
            ),
        );
        $after = $this->api->find($this->owner, $created->id);
        self::assertNotNull($after);
        self::assertSame($before->rules[0]['id'], $after->rules[0]['id']);
        self::assertSame('America/New_York', $after->rules[0]['timezone']);
        self::assertSame('2026-11-04 04:30:00.123456', $after->rules[0]['startUtc']);
        self::assertSame('2026-11-04 05:30:00.123456', $after->rules[0]['endUtc']);
    }

    public function testInheritedExplicitDatesCannotGuessAZoneWithoutAnEnabledContext(): void
    {
        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication');
        try {
            $this->api->entries->create(
                $this->owner,
                new PublicationDraft(
                    $this->publisher, 'calendify.event', 'en', 'No context', 'no-context-zone',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}', time: new ContextTimeInput(
                        '2026-11-01T10:00:00', '2026-11-01T11:00:00',
                    ),
                ),
            );
            self::fail('An omitted zone is not UTC or the current machine zone.');
        } catch (DomainException $failure) {
            self::assertSame('time.context_not_enabled', $failure->getMessage());
        }
        self::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testIndependentCollectionUsesTheSameStandardPolicyAndDateSourceNeedsExplicitZone(): void
    {
        $types = [new CalendarType(), new EventType(), new ContextCollectionType()];
        $api = (new CoreFactory($this->connection, $this->accounts->clock, types: $types))->resources();
        $event = $this->event(FixedTimeDefinition::date('2026-11-01', '2026-11-04'));
        $collection = $api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'example.context_collection',
                'en',
                'Independent clock collection',
                'independent-clock',
                '{"schema":"urn:example:context:1","data":{}}',
                'public',
                'published',
                context: $event,
                contextVersion: '1',
            ),
        );
        $draft = new PublicationDraft(
            $this->publisher,
            'calendify.event',
            'en',
            'Independent context event',
            'independent-context-event',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            RelativeTimeDefinition::zoned(1, '09:30:00', 3600),
            context: $collection->id,
            contextVersion: '1',
        );
        try {
            $api->entries->create($this->owner, $draft);
            self::fail('DATE context cannot invent a clock timezone.');
        } catch (DomainException $failure) {
            self::assertSame('time.context_timezone_required', $failure->getMessage());
        }
        $created = $api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.event',
                'en',
                $draft->title,
                $draft->slug,
                $draft->payload,
                'public',
                'published',
                $draft->time,
                context: $collection->id,
                contextVersion: '1',
                contextTimezone: 'Pacific/Apia',
            ),
        );
        $view = $api->find($this->owner, $created->id);
        self::assertNotNull($view);
        self::assertSame('2026-11-01 20:30:00.000000', $view->rules[0]['startUtc']);
        self::assertSame('Pacific/Apia', $view->rules[0]['timezone']);
    }

    public function testContextualEditRechecksSourceReadAndRollsBackWithoutChangingTheFixedRule(): void
    {
        $event = $this->event(
            FixedTimeDefinition::zoned('2026-11-01T09:00:00', '2026-11-01T18:00:00', 'Europe/Berlin'),
        );
        $schedule = $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.schedule',
                'en',
                'Public context schedule',
                'context-privacy',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event,
                contextVersion: '1',
            ),
        );
        $session = $this->api->entries->create($this->owner, $this->session($schedule->id));
        $before = $this->api->find($this->owner, $session->id);
        self::assertNotNull($before);
        $eventView = $this->api->find($this->owner, $event);
        self::assertNotNull($eventView);
        $this->api->entries->update(
            $this->owner,
            $event,
            $eventView->version,
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $manager = $this->accounts->active('ContextManager', 'context-manager@example.invalid');
        $this->accounts->grant($manager, $this->accounts->role(['session.manage']), $this->publisher);
        try {
            $this->api->entries->update(
                $manager,
                $session->id,
                $before->version,
                EntryPatch::in('en')->withFixedTime(
                    new ContextTimeInput('2026-11-01T10:00:00', '2026-11-01T11:00:00'),
                    series: Identity::fromString((string) $before->rules[0]['id']),
                ),
            );
            self::fail('A child edit grant must not confer access to its private source.');
        } catch (AuthorizationDenied $failure) {
            self::assertSame('publication.read', $failure->action);
        }
        $after = $this->api->find($this->owner, $session->id);
        self::assertNotNull($after);
        self::assertSame($before->rules, $after->rules);
        self::assertSame($before->version, $after->version);
    }

    public function testMaintainedSchedulePeriodFollowsParentVisibilityAndSurvivesCurrentEditsAndDeletion(): void
    {
        $event = $this->event(
            FixedTimeDefinition::zoned('2026-11-01T09:00:00', '2026-11-03T18:00:00', 'Europe/Berlin'),
        );
        $schedule = $this->api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.schedule',
                'en',
                'Public period schedule',
                'period-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event,
                contextVersion: '1',
            ),
        );
        self::assertTrue($this->api->find(null, $schedule->id)?->period?->complete);
        $public = $this->api->entries->create(
            $this->owner,
            $this->session(
                $schedule->id,
                time: FixedTimeDefinition::zoned(
                    '2026-11-01T10:00:00',
                    '2026-11-01T11:00:00',
                    'Europe/Berlin',
                ),
            ),
        );
        $private = $this->api->entries->create(
            $this->owner,
            $this->session(
                $schedule->id,
                '2',
                'private-period-session',
                FixedTimeDefinition::zoned('2026-11-01T08:00:00', '2026-11-01T09:00:00', 'Europe/Berlin'),
                'private',
            ),
        );
        self::assertNull($this->api->find(null, $private->id));
        $period = $this->api->find(null, $schedule->id)?->period;
        self::assertNotNull($period);
        self::assertTrue($period->complete);
        self::assertSame('2026-11-01 07:00:00.000000', $period->startUtc);
        self::assertSame('2026-11-01 10:00:00.000000', $period->endUtc);
        self::assertNull($period->dateFrom);
        $privateView = $this->api->find($this->owner, $private->id);
        self::assertNotNull($privateView);
        $this->api->entries->update(
            $this->owner,
            $private->id,
            $privateView->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::zoned('2026-11-01T06:00:00', '2026-11-01T07:00:00', 'Europe/Berlin'),
                series: Identity::fromString((string) $privateView->rules[0]['id']),
            ),
        );
        self::assertSame('2026-11-01 05:00:00.000000', $this->api->find(null, $schedule->id)?->period?->startUtc);
        $this->api->deletions->deleteOne(
            $this->owner,
            $private->id,
            $this->api->entries->currentVersion($this->owner, $private->id)->version,
        );
        $remaining = $this->api->find(null, $schedule->id);
        self::assertNotNull($remaining);
        self::assertNotNull($remaining->period);
        self::assertSame('2026-11-01 09:00:00.000000', $remaining->period->startUtc);
        $recording = new QueryRecording();
        $reader = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $read = (new CoreFactory($reader, $this->accounts->clock))->resources()->find(null, $schedule->id);
            self::assertSame('2026-11-01 09:00:00.000000', $read?->period?->startUtc);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\b(?:collection_item|time_rule|occurrence_override)\b/i',
                    $sql,
                );
            }
        } finally {
            $reader->close();
        }
        $this->api->deletions->deleteOne(
            $this->owner,
            $public->id,
            $this->api->entries->currentVersion($this->owner, $public->id)->version,
        );
        $empty = $this->api->find(null, $schedule->id)?->period;
        self::assertNotNull($empty);
        self::assertTrue($empty->complete);
        self::assertNull($empty->startUtc);
        self::assertNull($empty->endUtc);
    }

    public function testIndependentCollectionMaintainsSeparateCivilBoundsAndAtomicRollback(): void
    {
        $types = [new CalendarType(), new EventType(), new ContextCollectionType()];
        $api = (new CoreFactory($this->connection, $this->accounts->clock, types: $types))->resources();
        $event = $this->event(FixedTimeDefinition::date('2026-11-01', '2026-11-04'));
        $collection = $api->collections->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'example.context_collection',
                'en',
                'Independent period',
                'independent-period',
                '{"schema":"urn:example:context:1","data":{}}',
                'public',
                'published',
                context: $event,
                contextVersion: '1',
            ),
        );
        $item = $api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.event',
                'en',
                'Civil member',
                'civil-period-member',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-02', '2026-11-05'),
                context: $collection->id,
                contextVersion: '1',
            ),
        );
        $before = $api->find(null, $collection->id)?->period;
        self::assertNotNull($before);
        self::assertTrue($before->complete);
        self::assertSame('2026-11-02', $before->dateFrom);
        self::assertSame('2026-11-05', $before->dateUntil);
        self::assertNull($before->startUtc);
        $row = $this->connection->fetchAssociative(
            'SELECT r.* FROM time_rule r JOIN publication p ON p.id=r.content_id WHERE p.public_uuid=?',
            [$item->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertNotFalse($row);
        try {
            $this->connection->transactional(function () use ($row): void {
                InjectedServices::make(AuthoredRuleWorkflow::class, [$this->connection])->replace(
                    $row,
                    FixedTimeDefinition::date('2026-12-01', '2026-12-03'),
                );
                throw new RuntimeException('synthetic.after_period_write');
            });
        } catch (RuntimeException $failure) {
            self::assertSame('synthetic.after_period_write', $failure->getMessage());
        }
        self::assertEquals($before, $api->find(null, $collection->id)?->period);
        self::assertSame('2026-11-02', $api->find($this->owner, $item->id)?->rules[0]['startDate']);
        $this->connection->executeStatement(
            'UPDATE collection c JOIN publication p ON p.id=c.id SET c.derived_time_version=? WHERE p.public_uuid=?',
            ['synthetic-old-time-data', $collection->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $stale = $api->find(null, $collection->id)?->period;
        self::assertNotNull($stale);
        self::assertFalse($stale->complete);
        self::assertNull($stale->dateFrom);
    }

    public function testNestedCollectionPeriodsFollowMembershipChangesAndDoNotFabricateUnknownEnds(): void
    {
        $types = [new CalendarType(), new EventType(), new ContextCollectionType()];
        $api = (new CoreFactory($this->connection, $this->accounts->clock, types: $types))->resources();
        $event = $this->event(FixedTimeDefinition::date('2026-11-01', '2026-11-04'));
        $collections = [];
        foreach (['outer', 'inner'] as $index => $name) {
            $collections[] = $api->collections->create(
                $this->owner,
                new PublicationDraft(
                    $this->publisher,
                    'example.context_collection',
                    'en',
                    'Nested ' . $name,
                    'period-' . $name,
                    '{"schema":"urn:example:context:1","data":{}}',
                    'public',
                    'published',
                    context: $event,
                    contextVersion: (string) ($index + 1),
                ),
            )->id;
        }
        [$outer, $inner] = $collections;
        $api->collections->attach($this->owner, Identity::create(), new MembershipDraft($outer, $inner), '1');
        $item = $this->event(FixedTimeDefinition::date('2026-11-02', '2026-11-05'), 'nested-member');
        $placement = $api->collections->attach(
            $this->owner,
            Identity::create(),
            new MembershipDraft($inner, $item),
            '1',
        );
        self::assertSame('2026-11-02', $api->find(null, $outer)?->period?->dateFrom);
        $api->collections->remove($this->owner, $inner, $placement->id, $placement->collectionVersion);
        $removed = $api->find(null, $outer);
        self::assertNotNull($removed);
        self::assertNotNull($removed->period);
        self::assertNull($removed->period->dateFrom);
        $unknown = $this->api->entries->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.event',
                'en',
                'Unknown-end member',
                'unknown-end-member',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-10', unknownTime: true),
            ),
        );
        $api->collections->attach($this->owner, Identity::create(), new MembershipDraft($inner, $unknown->id), '3');
        $incomplete = $api->find(null, $outer)?->period;
        self::assertNotNull($incomplete);
        self::assertFalse($incomplete->complete);
        self::assertNull($incomplete->dateFrom);
        self::assertNull($incomplete->dateUntil);
        $view = $api->find($this->owner, $unknown->id);
        self::assertNotNull($view);
        $api->entries->update(
            $this->owner,
            $unknown->id,
            $view->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-10', '2026-11-12'),
                series: Identity::fromString((string) $view->rules[0]['id']),
            ),
        );
        $complete = $api->find(null, $outer)?->period;
        self::assertNotNull($complete);
        self::assertTrue($complete->complete);
        self::assertSame('2026-11-10', $complete->dateFrom);
        self::assertSame('2026-11-12', $complete->dateUntil);
        // An external source edit and corrupt stored aggregate are checked only under
        // the installation's explicit source-verification policy, without read-time writes.
        $this->connection->executeStatement(
            'UPDATE time_rule r JOIN publication p ON p.id=r.content_id SET r.start_date=?,r.end_date=? WHERE p.public_uuid=?',
            ['2026-11-20', '2026-11-22', $unknown->id->bytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
        $this->connection->executeStatement(
            'UPDATE collection c JOIN publication p ON p.id=c.id SET c.derived_date_from=?,c.derived_date_until=? WHERE p.public_uuid=?',
            ['2026-12-01', '2026-12-31', $outer->bytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
        $configured = SyntheticDatabase::withReadPolicy(
            $this->connection,
            new ReadPolicy(FreshnessPolicy::VerifyOnRead),
        );
        $api = (new CoreFactory($configured, $this->accounts->clock, types: $types))->resources();
        $verified = $api->find(null, $outer)?->period;
        self::assertNotNull($verified);
        self::assertTrue($verified->complete);
        self::assertSame('2026-11-20', $verified->dateFrom);
        self::assertSame('2026-11-22', $verified->dateUntil);
        self::assertNull($api->find(null, $unknown->id));
        self::assertSame(
            '2026-12-01',
            $this->connection->fetchOne(
                'SELECT c.derived_date_from FROM collection c JOIN publication p ON p.id=c.id WHERE p.public_uuid=?',
                [$outer->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $internal = $this->connection->fetchOne(
            'SELECT id FROM publication WHERE public_uuid=?',
            [$outer->bytes()],
            [ParameterType::BINARY],
        );
        $this->connection->update(
            'calendar_read_maintenance',
            ['maintenance' => 1, 'epoch' => str_repeat('v', 16)],
            ['root_id' => $internal],
            ['epoch' => ParameterType::BINARY],
        );
        $this->expectExceptionMessage('installation.read_freshness_maintenance');
        $api->find(null, $outer);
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
        $admin = $this->accounts->active('Administrator', 'context-admin@example.invalid');
        InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])->claimFirstAdministrator(
            $admin->id,
        );
        $this->owner = $this->accounts->active('ContextOwner', 'context-owner@example.invalid');
        $this->accounts->grant($this->owner, $this->accounts->role(['publisher.create']));
        $this->api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $this->publisher = $this->api->accounts->createManaged($this->owner, 'Invented context publisher')->id;
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
