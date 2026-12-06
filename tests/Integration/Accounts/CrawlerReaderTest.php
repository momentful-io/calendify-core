<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DomainException;
use PHPUnit\Framework\TestCase;

final class CrawlerReaderTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testPartitionsCoverAllPublicIdentitiesOnceWithoutHydratingProtectedData(): void
    {
        $s = $this->scenario;
        $public = [];
        foreach (['crawl-one', 'crawl-two', 'crawl-three'] as $slug) {
            $public[] = (string) $s->event($slug)->id;
        }
        $public[] = (string) $s->calendar()->id;
        $s->event('private-crawl', 'private');
        $s->event('registered-crawl', 'registered');
        $s->calendar('private-calendar-crawl', 'private');
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources()->accounts;
        $settings = $api->settings($s->owner);
        $api->update(
            $s->owner,
            $s->owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Public crawler profile')->withProfileVisibility('public')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        $public[] = (string) $s->owner->id;
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $reader = (new CoreFactory($connection, $s->accounts->clock))->crawlerReader();
            $partitions = $reader->partitions(['calendify.event', 'calendify.calendar'], limit: 2);
            self::assertCount(4, $partitions);
            $seen = [];
            foreach ($partitions as $partition) {
                $items = $reader->read($partition->kind, $partition->date, $partition->type, $partition->after, 2);
                self::assertNotEmpty($items);
                foreach ($items as $item) {
                    $seen[] = (string) $item->id;
                    self::assertSame(['id', 'kind', 'type', 'date'], array_keys(get_object_vars($item)));
                }
            }
            sort($public, SORT_STRING);
            sort($seen, SORT_STRING);
            self::assertSame($public, $seen);
            foreach ($recording->statements as $statement) {
                self::assertDoesNotMatchRegularExpression(
                    '/\b(?:username|email|password_hash|profile|payload|title|body)\b/i',
                    $statement,
                );
            }
        } finally {
            $connection->close();
        }
    }

    public function testInventoryRechecksRevokedPublicProfileVisibilityAndCurrentPublicationState(): void
    {
        $s = $this->scenario;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $event = $s->event();
        $reader = $factory->crawlerReader();
        $partitions = $reader->partitions(['calendify.event'], accounts: false);
        self::assertCount(1, $partitions);
        $day = $partitions[0]->date;
        self::assertSame((string) $event->id, (string) $reader->read('content', $day, 'calendify.event')[0]->id);
        // Deliberate synthetic source-state changes exercise current read admission, not an authority cache.
        $s->connection->executeStatement("UPDATE publication SET state='draft' WHERE id=?", [$s->internal($event->id)]);
        self::assertSame([], $reader->read('content', $day, 'calendify.event'));
        self::assertSame([], $reader->partitions(['calendify.event'], accounts: false));
        $accounts = $factory->resources()->accounts;
        $settings = $accounts->settings($s->owner);
        $saved = $accounts->update(
            $s->owner,
            $s->owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Visible then withdrawn')->withProfileVisibility('public')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        $profiles = $reader->partitions([]);
        self::assertCount(1, $profiles);
        self::assertCount(1, $reader->read('user', $profiles[0]->date));
        $accounts->update(
            $s->owner,
            $s->owner->id,
            $saved->version,
            AccountPatch::empty()->withDisplayName('Private again')->withProfileVisibility('registered')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        self::assertSame([], $reader->read('user', $profiles[0]->date));
        self::assertSame([], $reader->partitions([]));
    }

    public function testDirectoryDenialCannotBeBypassed(): void
    {
        $s = $this->scenario;
        $s->event();
        $connection = SyntheticDatabase::connect();
        try {
            $factory = new CoreFactory(
                $connection, $s->accounts->clock, configuration: new CoreConfiguration(
                    capabilities: new CoreCapabilities(directory: false),
                ),
            );
            try {
                $factory->crawlerReader()->partitions(['calendify.event']);
                self::fail('Directory enumeration must remain disabled.');
            } catch (DomainException $failure) {
                self::assertSame('capability.unavailable', $failure->getMessage());
            }
        } finally {
            $connection->close();
        }
        $reader = (new CoreFactory($s->connection, $s->accounts->clock))->crawlerReader();
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
