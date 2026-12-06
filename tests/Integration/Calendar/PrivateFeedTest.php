<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\PersonalUse\PrivateFeedsInterface;
use Calendify\Core\Api\PersonalUse\Value\FeedScope;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Module\Privacy\ErasurePrivateData;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

final class PrivateFeedTest extends TestCase
{
    private PublicationScenario $s;
    private RecordingOperationLogger $logs;
    private CoreFactory $factory;
    private PrivateFeedsInterface $feeds;

    public function testPrivateReadOnlyScopeDigestRotationAndRevocation(): void
    {
        $event = $this->s->event(visibility: 'private');
        $issued = $this->feeds->issue($this->s->owner, new FeedScope('content', $event->id));
        self::assertNull($issued->credential->expiresAt);
        $wire = $issued->secret->reveal();
        self::assertMatchesRegularExpression('/\Afc1\.[0-9a-f-]{14}4[0-9a-f-]{21}\.[A-Za-z0-9_-]{43}\z/', $wire);
        $hash = $this->s->connection->fetchOne(
            'SELECT token_hash FROM feed_credential WHERE public_uuid=?',
            [$issued->credential->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertSame($issued->secret->digest(), $hash);
        self::assertNotSame($wire, $hash);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03');
        foreach (['ics', 'rss', 'atom'] as $format) {
            $read = $this->feeds->read($wire, $format, $query);
            self::assertSame(1, $read->eventCount);
            self::assertStringContainsString('Invented event', $read->body);
        }
        $other = $this->s->event('other-private', 'private');
        self::assertStringNotContainsString((string) $other->id, $this->feeds->read($wire, 'atom', $query)->body);
        $page = $this->feeds->page($this->s->owner, limit: 1);
        self::assertCount(1, $page->items);
        self::assertSame(['id', 'scope', 'createdAt', 'expiresAt', 'revokedAt', 'active', 'source', 'anchorDate'],
            array_keys(get_object_vars($page->items[0])));
        $rotated = $this->feeds->rotate($this->s->owner, $issued->credential->id);
        self::assertNotSame((string) $issued->credential->id, (string) $rotated->credential->id);
        self::assertNull($rotated->credential->expiresAt);
        $this->unavailable(fn() => $this->feeds->read($wire, 'ics', $query));
        self::assertSame(1, $this->feeds->read($rotated->secret->reveal(), 'ics', $query)->eventCount);
        $this->feeds->revoke($this->s->owner, $rotated->credential->id);
        $this->feeds->revoke($this->s->owner, $rotated->credential->id);
        $this->unavailable(fn() => $this->feeds->read($rotated->secret->reveal(), 'ics', $query));
        $this->unavailable(fn() => $this->feeds->read('not-a-feed', 'ics', $query));
        self::assertCount(2, $this->feeds->page($this->s->owner)->items);
        self::assertCount(1, $this->logs->matching('feed.revoke', 'success'));
    }

    private function unavailable(callable $work): void
    {
        try {
            $work();
            self::fail('Invalid/private feed admission succeeded.');
        } catch (AuthenticationFailed $failure) {
            self::assertSame('feed.unavailable', $failure->getMessage());
        }
    }

    public function testManagementCaptionsUseCurrentBatchRightsAndLanguage(): void
    {
        $event = $this->s->event();
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('de')->withTitle('Aktueller Kalendertitel'),
        );
        $reader = $this->s->accounts->active('CaptionReader', 'caption-reader@example.invalid');
        $issued = $this->feeds->issue($reader, new FeedScope('content', $event->id));
        $page = $this->feeds->page($reader, locale: 'de');
        self::assertSame('Aktueller Kalendertitel', $page->items[0]->source?->title);
        self::assertSame('de', $page->items[0]->source->titleLocale);
        self::assertSame((string) $event->id, (string) $page->items[0]->source->id);
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $page = $this->feeds->page($reader, locale: 'de');
        self::assertNull($page->items[0]->source);
        self::assertSame((string) $issued->credential->id, (string) $page->items[0]->id);
        $this->feeds->revoke($reader, $issued->credential->id);
        self::assertFalse($this->feeds->page($reader)->items[0]->active);
    }

    public function testExpiryCurrentAccountPermissionAndAccountErasureStopDelivery(): void
    {
        $event = $this->s->event();
        $alice = $this->s->accounts->active('FeedAlice', 'feed-alice@example.invalid');
        $bob = $this->s->accounts->active('FeedBob', 'feed-bob@example.invalid');
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03');
        $first = $this->feeds->issue(
            $alice,
            new FeedScope('content', $event->id),
            $this->s->accounts->clock
                ->now()->modify('+1 second'),
        );
        self::assertCount(0, $this->feeds->page($bob)->items);
        $this->feeds->revoke($bob, $first->credential->id);
        self::assertSame(1, $this->feeds->read($first->secret->reveal(), 'ics', $query)->eventCount);
        $this->s->accounts->clock->sleep(1);
        $this->unavailable(fn() => $this->feeds->read($first->secret->reveal(), 'ics', $query));
        $current = $this->feeds->issue($alice, new FeedScope('content', $event->id));
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->unavailable(fn() => $this->feeds->read($current->secret->reveal(), 'ics', $query));
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withVisibility('public')->withState('published'),
        );
        self::assertSame(1, $this->feeds->read($current->secret->reveal(), 'ics', $query)->eventCount);
        $account = $this->s->accounts->internal($alice);
        $this->s->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE id=?',
            [$account],
        );
        $this->unavailable(fn() => $this->feeds->read($current->secret->reveal(), 'ics', $query));
        $this->s->connection->beginTransaction();
        // This private-phase fixture has no publishing content; the preceding resource phase retires its empty self scope.
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication WHERE publisher_id=?', [$account]),
        );
        self::assertSame(
            1,
            $this->s->connection->executeStatement('DELETE FROM ownership_scope WHERE publisher_id=?', [$account]),
        );
        $this->s->connection->update('account', ['state' => 'erasing'], ['id' => $account]);
        InjectedServices::make(ErasurePrivateData::class, [$this->s->connection, $this->s->accounts->clock])->remove(
            $alice->id,
        );
        $this->s->connection->commit();
        self::assertSame(
            0,
            (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM feed_credential WHERE account_id=?', [$account]),
        );
        $this->unavailable(fn() => $this->feeds->read($current->secret->reveal(), 'ics', $query));
    }

    public function testProgrammeScopeUsesCurrentSpanAndRejectsOtherOrEndedStarts(): void
    {
        $api = $this->factory->resources();
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.programme',
                'en',
                'Private feed programme',
                'feed-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}',
                'public',
                'published',
            ),
        );
        $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'First private feed entry',
                'feed-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(0),
                context: $programme->id,
                contextVersion: '1',
            ),
        );
        $alice = $this->s->accounts->active('RunFeedAlice', 'run-feed-alice@example.invalid');
        $bob = $this->s->accounts->active('RunFeedBob', 'run-feed-bob@example.invalid');
        $run = Identity::create();
        $runs = $this->factory->programmeRuns();
        $runs->start($alice, $run, $programme->id, '2005-02-03', 'Pacific/Honolulu');
        $issued = $this->feeds->issue($alice, new FeedScope('programme_run', $run));
        $read = $this->feeds->read($issued->secret->reveal(), 'ics');
        self::assertSame(['2005-02-03', '2005-02-04', 1], [$read->dateFrom, $read->dateUntil, $read->eventCount]);
        $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Added private feed entry',
                'feed-added',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(9),
                context: $programme->id,
                contextVersion: $this->s->version($programme->id),
            ),
        );
        $read = $this->feeds->read($issued->secret->reveal(), 'ics');
        self::assertSame(['2005-02-13', 2], [$read->dateUntil, $read->eventCount]);
        $this->unavailable(fn() => $this->feeds->issue($bob, new FeedScope('programme_run', $run)));
        $runs->end($alice, $run);
        $this->unavailable(fn() => $this->feeds->read($issued->secret->reveal(), 'ics'));
    }

    public function testCanonicalAgendaScopeAndPublicationDeletionCannotWidenOrLeaveCredentials(): void
    {
        $api = $this->factory->resources();
        $event = $this->s->event();
        $sessions = [];
        $schedules = [];
        foreach ([0, 1] as $n) {
            $schedule = $api->collections->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.schedule',
                    'en',
                    'Private feed schedule ' . $n,
                    'feed-schedule-' . $n,
                    '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                    'public',
                    'published',
                    context: $event->id,
                    contextVersion: $this->s->version($event->id),
                ),
            );
            $session = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.session',
                    'en',
                    'Scoped favorite ' . $n,
                    'feed-session-' . $n,
                    '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                    context: $schedule->id,
                    contextVersion: '1',
                ),
            );
            $this->factory->personalMarks()->set($this->s->owner, $session->id, 'like', true);
            $sessions[] = $session;
            $schedules[] = $schedule;
        }
        $all = $this->feeds->issue($this->s->owner, new FeedScope('agenda'));
        $scoped = $this->feeds->issue($this->s->owner, new FeedScope('agenda', context: $schedules[0]->id));
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03');
        self::assertSame(2, $this->feeds->read($all->secret->reveal(), 'ics', $query)->eventCount);
        $read = $this->feeds->read($scoped->secret->reveal(), 'atom', $query);
        self::assertSame(1, $read->eventCount);
        self::assertStringContainsString('Scoped favorite 0', $read->body);
        self::assertStringNotContainsString('Scoped favorite 1', $read->body);
        $favorite = $this->feeds->issue($this->s->owner, new FeedScope('collection', $schedules[0]->id, true));
        $this->factory->personalMarks()->set($this->s->owner, $sessions[0]->id, 'like', false);
        self::assertSame(0, $this->feeds->read($favorite->secret->reveal(), 'ics', $query)->eventCount);
        $plain = $this->s->event('feed-delete');
        $issued = $this->feeds->issue($this->s->owner, new FeedScope('content', $plain->id));
        $api->deletions->deleteMany(
            $this->s->owner,
            (new DeletionPlan([(string) $plain->id => $this->s->version($plain->id)]))->targets,
        );
        self::assertFalse(
            $this->s->connection->fetchOne(
                'SELECT id FROM feed_credential WHERE public_uuid=?',
                [$issued->credential->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $this->unavailable(fn() => $this->feeds->read($issued->secret->reveal(), 'ics', $query));
    }

    public function testRevocationAfterInitialProofIsRecheckedBeforeTheFormatter(): void
    {
        $event = $this->s->event(visibility: 'private');
        $issued = $this->feeds->issue($this->s->owner, new FeedScope('content', $event->id));
        $gate = new class (fn() => $this->feeds->revoke($this->s->owner, $issued->credential->id)) extends
            AbstractLogger {
            public int $proofs = 0;

            public function __construct(private Closure $revoke) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $sql = (string) ($context['sql'] ?? '');
                if (str_starts_with($sql, 'SELECT f.id,f.public_uuid') && str_contains($sql, 'AND f.account_id=?')
                    && 2 === ++$this->proofs) {
                    ($this->revoke)();
                }
            }
        };
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        $formatter = new class implements PublicationFormatter {
            public int $calls = 0;

            public function formats(): array
            {
                return ['ics' => 'text/calendar'];
            }

            public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
            {
                ++$this->calls;
                throw new LogicException('synthetic.revoked_feed_reached_formatter');
            }
        };
        $feeds = (new CoreFactory($connection, $this->s->accounts->clock))->privateFeeds($formatter);
        try {
            $this->unavailable(
                fn() => $feeds->read($issued->secret->reveal(), 'ics', new OccurrenceQuery('2026-11-01', '2026-11-03')),
            );
            self::assertGreaterThanOrEqual(2, $gate->proofs);
            self::assertSame(0, $formatter->calls);
        } finally {
            $connection->close();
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
        $this->factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $this->feeds = $this->factory->privateFeeds(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
