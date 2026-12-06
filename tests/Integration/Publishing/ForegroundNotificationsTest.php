<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class ForegroundNotificationsTest extends TestCase
{
    private PublicationScenario $s;
    private CoreFactory $factory;

    public function testPublicationBaselineCurrentSubscriptionsAndNoRepeatedOrPrivateDelivery(): void
    {
        $api = $this->factory->resources();
        $reader = $this->s->accounts->active('NotifyReader', 'notify-reader@example.invalid');
        $settings = $api->accounts->settings($reader);
        $api->accounts->update(
            $reader,
            $reader->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(publicationNotifications: true),
            )->withoutBiography()->withoutWebsite(),
        );
        $calendar = $this->s->calendar();
        $first = $this->s->event('existing');
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $first->id),
            $this->s->version($calendar->id),
        );
        $this->factory->personalMarks()->set($reader, $calendar->id, 'follow', true);
        $notifications = $this->factory->foregroundNotifications();
        $baseline = $notifications->poll($reader);
        self::assertSame([], $baseline->items);
        self::assertCount(1, $baseline->known);
        $second = $this->s->event('added');
        $private = $this->s->event('hidden', 'private');
        foreach ([$second, $private] as $event) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $this->s->version($calendar->id),
            );
        }
        $page = $notifications->poll($reader, $baseline->known);
        self::assertCount(1, $page->items);
        self::assertSame((string) $second->id, (string) $page->items[0]->publication);
        self::assertSame('publication', $page->items[0]->type);
        self::assertSame([], $notifications->poll($reader, $page->known)->items);
        $api->collections->update(
            $this->s->owner,
            $calendar->id,
            $this->s->version($calendar->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame([], $notifications->poll($reader, [])->known);
        self::assertSame([], $notifications->poll($reader)->items);
    }

    public function testTimedRemindersUseCurrentCoreTimeAndConfiguredLeadWithoutInventingDateClocks(): void
    {
        $api = $this->factory->resources();
        $settings = $api->accounts->settings($this->s->owner);
        $api->accounts->update(
            $this->s->owner,
            $this->s->owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(reminderNotifications: true),
            )->withoutBiography()->withoutWebsite(),
        );
        $calendar = $this->s->calendar();
        $now = $this->s->accounts->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $event = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.event', 'en', 'Upcoming reminder', 'reminder',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published',
                FixedTimeDefinition::zoned(
                    $now
                        ->modify('+15 minutes')->format('Y-m-d\TH:i:s'),
                    $now
                        ->modify('+65 minutes')->format('Y-m-d\TH:i:s'),
                    'UTC',
                ),
            ),
        );
        $date = $this->s->event('no-invented-clock');
        foreach ([$event, $date] as $item) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $item->id),
                $this->s->version($calendar->id),
            );
        }
        $notifications = $this->factory->foregroundNotifications();
        $baseline = $notifications->poll($this->s->owner);
        self::assertSame([], $baseline->items);
        $this->s->accounts->clock->sleep(360);
        self::assertSame([], $this->factory->foregroundNotifications(1)->poll($this->s->owner, [])->items);
        self::assertSame([], $notifications->poll($this->s->owner)->items);
        $first = $notifications->poll($this->s->owner, $baseline->known);
        self::assertCount(1, $first->items);
        self::assertSame(['reminder', (string) $event->id],
            [$first->items[0]->type, (string) $first->items[0]->publication]);
        self::assertSame([], $notifications->poll($this->s->owner, $first->known)->items);
        $this->s->accounts->clock->sleep(601);
        self::assertSame([], $notifications->poll($this->s->owner)->items);
    }

    public function testSystemMessagesRespectIndependentOptInLocalizationAndNoDurableHistory(): void
    {
        $notifications = $this->factory->foregroundNotifications(
            systemMessages: ['maintenance' => ['en' => 'Invented update', 'de' => 'Erfundener Hinweis']],
        );
        self::assertSame([], $notifications->poll($this->s->owner)->items);
        $api = $this->factory->resources()->accounts;
        $before = $api->settings($this->s->owner);
        $api->update(
            $this->s->owner,
            $this->s->owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(systemNotifications: true),
            )->withoutBiography()->withoutWebsite(),
        );
        $page = $notifications->poll($this->s->owner, locale: 'de');
        self::assertCount(1, $page->items);
        self::assertSame('Erfundener Hinweis', $page->items[0]->title);
        self::assertNull($page->items[0]->publication);
        self::assertSame([], $notifications->poll($this->s->owner, $page->known, 'de')->items);
        self::assertCount(1, $notifications->poll($this->s->owner, locale: 'de')->items);
        $current = $api->settings($this->s->owner);
        $api->update(
            $this->s->owner,
            $this->s->owner->id,
            $current->version,
            AccountPatch::empty()->withDisplayName('')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        self::assertSame([], $notifications->poll($this->s->owner, $page->known, 'de')->known);
    }

    public function testProgrammeRemindersUseOwnAnchorAndStopAfterEndingParticipationOrAccountRevocation(): void
    {
        $api = $this->factory->resources();
        $before = $api->accounts->settings($this->s->owner);
        $api->accounts->update(
            $this->s->owner,
            $this->s->owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(reminderNotifications: true),
            )->withoutBiography()->withoutWebsite(),
        );
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Reminder programme', 'reminder-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.entry', 'en', 'Anchored reminder', 'anchored-reminder',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}', 'public', 'published',
                RelativeTimeDefinition::zoned(0, '12:15:00', 600), context: $programme->id, contextVersion: '1',
            ),
        );
        $runs = $this->factory->programmeRuns();
        $run = Identity::create();
        $runs->start($this->s->owner, $run, $programme->id, '2026-10-25', 'UTC');
        $notifications = $this->factory->foregroundNotifications();
        $baseline = $notifications->poll($this->s->owner);
        $this->s->accounts->clock->sleep(360);
        $page = $notifications->poll($this->s->owner, $baseline->known);
        self::assertCount(1, $page->items);
        self::assertSame((string) $entry->id, (string) $page->items[0]->publication);
        $runs->end($this->s->owner, $run);
        self::assertSame([], $notifications->poll($this->s->owner)->items);
        $this->s->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE id=?',
            [$this->s->accounts->internal($this->s->owner)],
        );
        $this->expectException(AuthenticationFailed::class);
        $notifications->poll($this->s->owner);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
