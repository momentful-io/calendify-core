<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\ExportEvent;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use DomainException;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

final class PublicationExportTest extends TestCase
{
    private PublicationScenario $s;

    public function testNativeTitleSearchAndSeparateRepairApplyToCollectionAndContentExports(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $root = $s->calendar()->id;
        $wanted = $s->event('native-export-wanted')->id;
        $other = $s->event('native-export-other')->id;
        $api->entries->update(
            $s->owner,
            $wanted,
            $s->version($wanted),
            EntryPatch::in('en')->withTitle('Visible translation'),
        );
        $api->entries->update(
            $s->owner,
            $wanted,
            $s->version($wanted),
            EntryPatch::in('de')->withTitle('Orchard Harbour'),
        );
        $api->entries->update(
            $s->owner,
            $other,
            $s->version($other),
            EntryPatch::in('en')->withTitle('Orchard elsewhere'),
        );
        foreach ([$wanted, $other] as $id) {
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($root, $id),
                $s->version($root),
            );
        }
        $exports = $factory->publicationExports(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
            new ReadPolicy(FreshnessPolicy::VerifyOnRead),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-02', locale: 'en', text: 'Harbour orchard');
        $version = $s->version($wanted);
        foreach (['exportCollection' => $root, 'exportEntry' => $wanted] as $operation => $target) {
            $s->connection->delete('publication_search_title', ['publication_id' => $s->internal($wanted)]);
            $output = $exports->{$operation}(null, $target, $query, 'ics');
            self::assertSame(1, $output->eventCount);
            self::assertStringContainsString('SUMMARY:Visible translation', $output->body);
            self::assertStringNotContainsString('Orchard elsewhere', $output->body);
            self::assertSame($version, $s->version($wanted));
            self::assertSame([],
                $s->connection->transactional(
                    fn(): array => (new TitleDocumentQueries($s->connection))->differences([$s->internal($wanted)]),
                ));
            self::assertSame(
                0,
                $exports->{$operation}(
                    null,
                    $target,
                    new OccurrenceQuery('2026-11-01', '2026-11-02', text: 'UnmatchedNativeWord'),
                    'ics',
                )->eventCount,
            );
        }
    }

    public function testGroupedSabreKeepsCompleteUidGroupsAndMatchesTheFullTreeBytes(): void
    {
        $links = static fn(Identity $id, string $kind): string => 'https://calendar.example.invalid/' . $kind . '/'
            . $id;
        $full = new CalendarFormatter($links, PHP_INT_MAX);
        $grouped = new CalendarFormatter($links, 0);
        $root = Identity::create();
        $content = Identity::create();
        $series = Identity::create();
        $events = [];
        foreach (range(1, 3) as $day) {
            $original = OccurrenceTime::date('2020-01-0' . $day, '2020-01-0' . ($day + 1));
            $moved = OccurrenceTime::date('2020-02-0' . $day, '2020-02-0' . ($day + 1));
            $events[] = new ExportEvent(
                SelectionTarget::occurrence($content, $series, 'day-' . $day),
                $moved,
                $original,
                'invented-series@example.invalid',
                'Moved, ünicode; title',
                str_repeat('Long escaped \"description\"; \n', 40),
                3 === $day ? 'cancelled' : null,
                recurring: true,
                updatedAt: new DateTimeImmutable('2026-11-01T00:00:00Z'),
            );
        }
        $fixed = OccurrenceTime::utc('2020-03-01 10:00:00', '2020-03-01 11:00:00');
        $events[] = new ExportEvent(
            SelectionTarget::occurrence(Identity::create(), Identity::create(), 'unit'), $fixed, $fixed,
            'invented-fixed@example.invalid', 'Fixed title', typeAvailable: false,
        );
        foreach ([[], $events] as $selected) {
            $snapshot = new AuthorizedExportSnapshot(
                $root, 'Complete historical export', '2020-01-01', '2020-04-01',
                'UTC', 'de', new DateTimeImmutable('2026-11-01T12:00:00Z'), $selected,
            );
            $expected = $full->format($snapshot, 'ics');
            $actual = $grouped->format($snapshot, 'ics');
            self::assertSame($expected->body, $actual->body);
            self::assertSame(\count($selected), $actual->eventCount);
            $parsed = Reader::read($actual->body);
            self::assertInstanceOf(VCalendar::class, $parsed);
            self::assertSame([], $parsed->validate());
            self::assertCount([] === $selected ? 0 : 5, $parsed->select('VEVENT'));
            $parsed->destroy();
        }
    }

    public function testKnownVirtualPlacesAgreeAcrossCalendarCatalogueAndFixedAndGeneralExports(): void
    {
        $s = $this->s;
        $factory = new CoreFactory($s->connection, $s->accounts->clock);
        $api = $factory->resources();
        $calendar = $s->calendar();
        $time = FixedTimeDefinition::date('2026-11-01');
        $items = [];
        foreach (['physical', 'virtual', 'physicalAndVirtual', 'hidden'] as $mode) {
            $payload = json_encode([
                'schema' => 'urn:calendify:payload:content-event:1',
                'data' => [
                    'locationType' => 'hidden' === $mode ? 'virtual' : $mode,
                    'virtualLocationName' => 'Online ' . $mode,
                    'virtualLocationUrl' => 'https://example.invalid/join/' . $mode,
                ],
            ], \JSON_THROW_ON_ERROR);
            $items[$mode] = $api->entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Place ' . $mode,
                    'place-' . strtolower($mode),
                    $payload,
                    'hidden' === $mode ? 'private' : 'public',
                    'published',
                    $time,
                    location: new LocationDetails('Hall ' . $mode),
                ),
            );
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $items[$mode]->id),
                $s->version($calendar->id),
            );
        }
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03');
        $page = $factory
            ->collectionOccurrences(str_repeat('synthetic-places-key-', 3))->read(null, $calendar->id, $query);
        self::assertCount(3, $page->items);
        foreach ($page->items as $item) {
            self::assertSame('Online ' . $item->publication->locationType, $item->publication->virtualLocationName);
            self::assertSame('Hall ' . $item->publication->locationType, $item->publication->location?->details->label);
        }
        $json = (new JsonOccurrencePageEncoder())->encode($page);
        self::assertStringNotContainsString('Online hidden', $json);
        $catalogue = $factory->catalogueReader(str_repeat('synthetic-places-key-', 3))->read(
            null,
            new CatalogueQuery(kind: 'content'),
        );
        self::assertCount(3, $catalogue->items);
        foreach ($catalogue->items as $item) {
            self::assertSame('Online ' . $item->locationType, $item->virtualLocationName);
        }
        $exports = $factory->publicationExports(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        foreach ([false, true] as $recurring) {
            if ($recurring) {
                $api->entries->update(
                    $s->owner,
                    $items['virtual']->id,
                    $s->version($items['virtual']->id),
                    EntryPatch::in('en')->withFixedTime(
                        $time->withRecurrence(RecurrenceRule::fromString('FREQ=DAILY;COUNT=2')),
                    ),
                );
            }
            foreach (['ics', 'rss', 'atom'] as $format) {
                $output = $exports->exportCollection(null, $calendar->id, $query, $format);
                self::assertStringNotContainsString('Hall virtual', $output->body);
                self::assertStringNotContainsString('Online physical https', $output->body);
                self::assertStringNotContainsString('Online hidden', $output->body);
                if ('ics' === $format) {
                    $document = Reader::read($output->body);
                    self::assertInstanceOf(VCalendar::class, $document);
                    $locations = [];
                    foreach ($document->select('VEVENT') as $event) {
                        $locations[(string) $event->SUMMARY] = (string) $event->LOCATION;
                    }
                    self::assertSame('Hall physical', $locations['Place physical']);
                    self::assertSame(
                        'Online virtual https://example.invalid/join/virtual',
                        $locations['Place virtual'],
                    );
                    self::assertSame(
                        'Hall physicalAndVirtual · Online physicalAndVirtual https://example.invalid/join/physicalAndVirtual',
                        $locations['Place physicalAndVirtual'],
                    );
                } else {
                    self::assertStringContainsString(
                        'Online virtual https://example.invalid/join/virtual',
                        $output->body,
                    );
                }
            }
        }
    }

    public function testCollectionExportIsCompleteBeyondOneHundredAndKeepsPrivateChildrenOut(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        for ($i = 0; $i < 506; ++$i) {
            $event = $this->s->event('export-event-' . $i, 505 === $i ? 'private' : 'public');
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $this->s->version($calendar->id),
            );
        }
        $exports = $factory->publicationExports(
            new CalendarFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-12-01', pageSize: 1);
        $public = $exports->exportCollection(null, $calendar->id, $query, 'ics');
        self::assertSame(505, $public->eventCount);
        $parsed = Reader::read($public->body);
        self::assertInstanceOf(VCalendar::class, $parsed);
        self::assertCount(505, $parsed->select('VEVENT'));
        $owner = $exports->exportCollection($this->s->owner, $calendar->id, $query, 'atom');
        self::assertSame(506, $owner->eventCount);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($owner->body, LIBXML_NONET));
        self::assertSame(506, $document->getElementsByTagNameNS('http://www.w3.org/2005/Atom', 'entry')->length);
    }

    public function testFixedExportPreservesImportedUidAndRejectsAnAdditionalOutOfWindowSeries(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $calendar = $this->s->calendar();
        $source = InjectedServices::make(ImportSources::class, [$this->s->connection, $this->s->accounts->clock])
            ->register($this->s->owner, $this->s->publisher, 'fixed-export-uid-source', 'synthetic.nodes:1');
        $draft = new PublicationDraft(
            $this->s->publisher,
            'calendify.event',
            'en',
            'Imported fixed event',
            'fixed-import-export',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01'),
        );
        $item = InjectedServices::make(
            ImportItems::class,
            [$this->s->connection, $this->s->accounts->clock, $this->s->types],
        )
            ->apply(
                $this->s->owner,
                $source->id,
                '1',
                new ImportPublication('event', 'fixed-export-id', $draft, 'fixed-export@example.invalid'),
            );
        $factory->resources()->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $item->id),
            $this->s->version($calendar->id),
        );
        $exports = $factory->publicationExports(
            new CalendarFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-02');
        $first = $exports->exportCollection(null, $calendar->id, $query, 'ics');
        self::assertSame(1, $first->eventCount);
        $parsed = Reader::read($first->body);
        self::assertInstanceOf(VCalendar::class, $parsed);
        self::assertSame('fixed-export@example.invalid', (string) $parsed->select('VEVENT')[0]->UID);
        // Prepare a retained multi-series fixture through the real definition/metadata workflow.
        // The second rule is outside the selected window but still makes one imported feed UID ambiguous.
        $this->s->connection->transactional(function () use ($item): void {
            InjectedServices::make(AuthoredRuleWorkflow::class, [$this->s->connection])
                ->insert($this->s->internal($item->id), FixedTimeDefinition::date('2025-01-01'));
        });
        $this->expectExceptionMessage('export.ambiguous_imported_uid');
        $exports->exportCollection(null, $calendar->id, $query, 'ics');
    }

    public function testPrivateRootNeverProducesSuccessfulEmptyOrPartialExports(): void
    {
        $calendar = $this->s->calendar(visibility: 'private');
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $exports = $factory->publicationExports(
            new CalendarFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-12-01');
        try {
            $exports->exportCollection(null, $calendar->id, $query, 'rss');
            self::fail('Private root must stay opaque.');
        } catch (DomainException $failure) {
            self::assertSame('resource.not_found', $failure->getMessage());
        }
    }

    public function testSmallWindowExportDoesNotCaptureEveryOutOfWindowMember(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        for ($index = 0; $index < 128; ++$index) {
            $outside = $this->s->event('outside-export-' . $index);
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $outside->id),
                $this->s->version($calendar->id),
            );
        }
        foreach (['public', 'private'] as $visibility) {
            $item = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.event',
                    'en',
                    'Inside ' . $visibility,
                    'inside-' . $visibility,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    $visibility,
                    'published',
                    FixedTimeDefinition::date('2026-11-02'),
                ),
            );
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $item->id),
                $this->s->version($calendar->id),
            );
        }
        $exports = $factory->publicationExports(
            new CalendarFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = new OccurrenceQuery('2026-11-02', '2026-11-03', pageSize: 1);
        foreach (['ics', 'rss', 'atom'] as $format) {
            $output = $exports->exportCollection(null, $calendar->id, $query, $format);
            self::assertSame(1, $output->eventCount);
            self::assertStringContainsString('Inside public', $output->body);
            self::assertStringNotContainsString('Inside private', $output->body);
        }
        $reader = $factory->collectionOccurrences(str_repeat('synthetic-window-read-', 3));
        foreach (['date', 'relevance', 'popular'] as $sort) {
            $page = $reader->read(
                null,
                $calendar->id,
                new OccurrenceQuery('2026-11-02', '2026-11-03', pageSize: 1, text: 'Inside', sort: $sort),
            );
            self::assertCount(1, $page->items);
            self::assertSame('Inside public', $page->items[0]->publication->title);
            self::assertNull($page->nextCursor);
        }
    }

    public function testExportReadsOnlyItsTextProjectionWhileRetainingTheStoredBody(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        $body = str_repeat('Display body ', 4000);
        $event = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Export title',
                'projected-export',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                summary: 'Export summary',
                body: $body,
                location: new LocationDetails('Export room', street: 'Retained street not used by exports'),
            ),
        );
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $this->s->version($calendar->id),
        );
        $exports = $factory->publicationExports(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        foreach (['ics', 'rss', 'atom'] as $format) {
            $output = $exports->exportCollection(
                null,
                $calendar->id,
                new OccurrenceQuery('2026-11-01', '2026-11-03'),
                $format,
            );
            self::assertSame(1, $output->eventCount);
            self::assertStringContainsString('Export summary', $output->body);
            self::assertStringNotContainsString('Display body', $output->body);
            self::assertStringNotContainsString('Retained street', $output->body);
            if ('ics' === $format) {
                self::assertStringContainsString('LOCATION:Export room', $output->body);
            }
        }
        $entry = $api->entries->get($this->s->owner, $event->id);
        self::assertNotNull($entry);
        self::assertSame($body, $entry->body);
        self::assertSame('Retained street not used by exports', $entry->location?->details->street);
        $other = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])
            ->createManaged($this->s->owner, 'Other location publisher', 'private');
        $foreign = $factory->locations()->create($this->s->owner, $other->id, new LocationDetails('Foreign room'));
        $this->s->connection->executeStatement(
            'UPDATE content SET location_id=(SELECT id FROM location WHERE public_uuid=?) WHERE id=?',
            [$foreign->id->bytes(), $this->s->internal($event->id)],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        $this->expectExceptionMessage('location.invalid_structure');
        $exports->exportCollection(null, $calendar->id, new OccurrenceQuery('2026-11-01', '2026-11-03'), 'ics');
    }

    public function testFiniteRollingExportIncludesRecurrenceAndRechecksChangedVisibility(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        $time = FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'Europe/Berlin')
            ->withRecurrence(RecurrenceRule::fromString('FREQ=DAILY;COUNT=2'));
        $event = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.event', 'en', 'Recurring export', 'recurring-export',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
            ),
        );
        $later = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.event',
                'en',
                'Late date',
                'late-export',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2027-11-01'),
            ),
        );
        foreach ([$event, $later] as $item) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $item->id),
                $this->s->version($calendar->id),
            );
        }
        $exports = $factory->publicationExports(
            new CalendarFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = new OccurrenceQuery('2026-10-05', '2027-11-05', 'Europe/Berlin');
        $output = $exports->exportCollection(null, $calendar->id, $query, 'ics');
        self::assertSame(3, $output->eventCount);
        $calendarOutput = Reader::read($output->body);
        self::assertInstanceOf(VCalendar::class, $calendarOutput);
        $expanded = $calendarOutput->expand(
            new DateTimeImmutable('2026-10-05T00:00:00Z'),
            new DateTimeImmutable('2027-11-05T00:00:00Z'),
        );
        self::assertCount(3, $expanded->select('VEVENT'));
        $api->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(1, $exports->exportCollection(null, $calendar->id, $query, 'rss')->eventCount);
        self::assertSame(3, $exports->exportCollection($this->s->owner, $calendar->id, $query, 'ics')->eventCount);
        $api->collections->update(
            $this->s->owner,
            $calendar->id,
            $this->s->version($calendar->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $this->expectExceptionMessage('resource.not_found');
        $exports->exportCollection(null, $calendar->id, $query, 'ics');
    }

    public function testFeedModificationDatesDoNotAdvanceMerelyBecauseAClientPollsAgain(): void
    {
        $this->s->accounts->clock->sleep(7 * 86400);
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        $event = $this->s->event();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $this->s->version($calendar->id),
        );
        $exports = $factory->publicationExports(
            new CalendarFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = OccurrenceQuery::forExport($this->s->accounts->clock->now());
        self::assertSame('2026-10-04', $query->dateFrom);
        self::assertSame('2027-11-01', $query->dateUntil);
        $first = $exports->exportCollection(null, $calendar->id, $query, 'atom');
        $this->s->accounts->clock->sleep(60);
        self::assertSame($first->body, $exports->exportCollection(null, $calendar->id, $query, 'atom')->body);
        $api->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withTitle('Updated export title'),
        );
        $changed = $exports->exportCollection(null, $calendar->id, $query, 'atom');
        self::assertNotSame($first->body, $changed->body);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($changed->body, LIBXML_NONET));
        $updated = $document->getElementsByTagNameNS('http://www.w3.org/2005/Atom', 'updated');
        self::assertSame($this->s->accounts->clock->now()->format(DATE_ATOM), $updated->item(1)?->textContent);
        $summary = $document->getElementsByTagNameNS('http://www.w3.org/2005/Atom', 'summary')->item(0);
        self::assertInstanceOf(DOMElement::class, $summary);
        self::assertStringStartsWith('2026-11-01', $summary->textContent);
    }

    public function testReplacementFormatterCanAddAFormatWithoutReceivingUnreadableState(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $calendar = $this->s->calendar();
        $public = $this->s->event('formatter-public');
        $private = $this->s->event('formatter-private', 'private');
        foreach ([$public, $private] as $event) {
            $api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                $this->s->version($calendar->id),
            );
        }
        $formatter = new class implements PublicationFormatter {
            public function formats(): array
            {
                return ['example.identities' => 'application/json'];
            }

            public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
            {
                $body = json_encode(
                    array_map(static fn(ExportEvent $event): string => (string) $event->target->publication,
                        $snapshot->events),
                    \JSON_THROW_ON_ERROR,
                );

                return new FormattedPublication(
                    $body,
                    $this->formats()[$format],
                    $format,
                    $snapshot->dateFrom,
                    $snapshot->dateUntil,
                    \count($snapshot->events),
                );
            }
        };
        $output = $factory
            ->publicationExports($formatter)->exportCollection(
                null,
                $calendar->id,
                new OccurrenceQuery('2026-11-01', '2026-11-03'),
                'example.identities',
            );
        self::assertSame([(string) $public->id], json_decode($output->body, true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame('application/json', $output->mediaType);
        self::assertSame(1, $output->eventCount);
    }

    public function testStandaloneContentNeedsNoCollectionAndKeepsItsUidAcrossMembershipChanges(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $event = $this->s->event();
        $exports = $factory->publicationExports(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03', pageSize: 1);
        $first = $exports->exportEntry(null, $event->id, $query, 'ics');
        self::assertSame(1, $first->eventCount);
        try {
            $factory
                ->collectionOccurrences(str_repeat('content-export-reader-key-', 3))->read(null, $event->id, $query);
            self::fail('The ordinary calendar reader must still require a collection.');
        } catch (DomainException $failure) {
            self::assertSame('resource.not_found', $failure->getMessage());
        }
        $parsed = Reader::read($first->body);
        self::assertInstanceOf(VCalendar::class, $parsed);
        $uid = (string) $parsed->select('VEVENT')[0]->UID;
        $calendar = $this->s->calendar();
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $this->s->version($calendar->id),
        );
        $throughCollection = Reader::read($exports->exportCollection(null, $calendar->id, $query, 'ics')->body);
        self::assertInstanceOf(VCalendar::class, $throughCollection);
        self::assertSame($uid, (string) $throughCollection->select('VEVENT')[0]->UID);
        $api->entries->update(
            $this->s->owner,
            $event->id,
            $this->s->version($event->id),
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertSame(1, $exports->exportEntry($this->s->owner, $event->id, $query, 'atom')->eventCount);
        $this->expectExceptionMessage('resource.not_found');
        $exports->exportEntry(null, $event->id, $query, 'ics');
    }

    public function testSessionExportUsesItsOwnRightsWithoutRevealingPrivateCanonicalParents(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $event = $this->s->event();
        $schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Hidden schedule export title',
                'export-schedule',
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
                'Independent exported session',
                'export-session',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T23:30:00', '2026-11-02T00:30:00', 'Europe/Berlin'),
                context: $schedule->id,
                contextVersion: $this->s->version($schedule->id),
            ),
        );
        $api->entries->update(
            $this->s->owner,
            $session->id,
            $this->s->version($session->id),
            EntryPatch::in('en')->withInheritanceMode('locked'),
        );
        $api->collections->update(
            $this->s->owner,
            $schedule->id,
            $this->s->version($schedule->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $formatter = CoreFactory::publicationFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        );
        foreach ([new ReadPolicy(), new ReadPolicy(FreshnessPolicy::VerifyOnRead)] as $policy) {
            $output = $factory
                ->publicationExports($formatter, $policy)->exportEntry(
                    null,
                    $session->id,
                    new OccurrenceQuery('2026-11-01', '2026-11-03'),
                    'ics',
                );
            self::assertSame(1, $output->eventCount);
            self::assertStringContainsString('Independent exported session', $output->body);
            self::assertStringContainsString('DTSTART:20261101T223000Z', $output->body);
            self::assertStringNotContainsString('Hidden schedule export title', $output->body);
            self::assertStringNotContainsString((string) $schedule->id, $output->body);
        }
    }

    public function testContentExportKeepsAllRecurrenceInstancesBeyondPageSize(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $time = FixedTimeDefinition::date('2026-01-01')->withRecurrence(
            RecurrenceRule::fromString('FREQ=DAILY;COUNT=105'),
        );
        $event = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.event', 'en', 'Recurring content export', 'recurring-content-export',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', 'public', 'published', $time,
            ),
        );
        $exports = $factory->publicationExports(
            CoreFactory::publicationFormatter(
                static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
            ),
        );
        $output = $exports->exportEntry(
            null,
            $event->id,
            new OccurrenceQuery('2026-01-01', '2026-05-01', pageSize: 1),
            'ics',
        );
        self::assertSame(105, $output->eventCount);
        $calendar = Reader::read($output->body);
        self::assertInstanceOf(VCalendar::class, $calendar);
        self::assertCount(
            105,
            $calendar
                ->expand(new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-05-01T00:00:00Z'))
                ->select('VEVENT'),
        );
    }

    public function testFavoriteAgendaExportsOnlyCurrentOwnSessionSelectionsAndIgnores(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources();
        $event = $this->s->event();
        $schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Export agenda',
                'export-agenda',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: $this->s->version($event->id),
            ),
        );
        $sessions = [];
        for ($n = 0; $n < 2; ++$n) {
            $sessions[] = $api->entries->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.session',
                    'en',
                    'Agenda session ' . $n,
                    'agenda-session-' . $n,
                    '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'Europe/Berlin'),
                    context: $schedule->id,
                    contextVersion: $this->s->version($schedule->id),
                ),
            );
        }
        $alice = $this->s->accounts->active('AgendaAlice', 'agenda-alice@example.invalid');
        $bob = $this->s->accounts->active('AgendaBob', 'agenda-bob@example.invalid');
        $marks = $factory->personalMarks();
        $marks->set($alice, $schedule->id, 'follow', true);
        $marks->set($alice, $event->id, 'like', true);
        $marks->set($alice, $sessions[0]->id, 'like', true);
        $marks->set($bob, $sessions[1]->id, 'like', true);
        $query = new OccurrenceQuery('2026-11-01', '2026-11-03', pageSize: 1);
        $formatter = CoreFactory::publicationFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        );
        foreach ([new ReadPolicy(), new ReadPolicy(FreshnessPolicy::VerifyOnRead)] as $policy) {
            $exports = $factory->publicationExports($formatter, $policy);
            foreach (['ics', 'rss', 'atom'] as $format) {
                $output = $exports->exportFavoriteSessions($alice, $query, $format);
                self::assertSame(1, $output->eventCount);
                self::assertStringContainsString('Agenda session 0', $output->body);
                self::assertStringNotContainsString('Agenda session 1', $output->body);
                self::assertStringNotContainsString('Invented event', $output->body);
                self::assertSame(
                    1,
                    $exports->exportFavoriteSessions(
                        $alice,
                        new OccurrenceQuery('2026-11-01', '2026-11-03', text: 'Agenda'),
                        $format,
                    )->eventCount,
                );
            }
        }
        $marks->set($alice, $sessions[0]->id, 'ignore', true);
        self::assertSame(0, $exports->exportFavoriteSessions($alice, $query, 'ics')->eventCount);
        self::assertSame(1, $exports->exportFavoriteSessions($bob, $query, 'ics')->eventCount);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
