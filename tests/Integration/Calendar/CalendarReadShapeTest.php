<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineQuery;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use PHPUnit\Framework\TestCase;

final class CalendarReadShapeTest extends TestCase
{
    public function testSummaryLoadingPreservesLocaleSelectionPagesAndTheRequestedHeader(): void
    {
        $scenario = new PublicationScenario();
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        $core = new CoreServices($connection, $scenario->accounts->clock);
        try {
            $root = $scenario->calendar('read-shape')->id;
            $api = $core->resources();
            $entry = $api->entries->create(
                $scenario->owner,
                new PublicationDraft(
                    $scenario->publisher,
                    'calendify.event',
                    'en',
                    'English title',
                    'read-shape-entry',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-01')->repeating('DAILY', count: 5),
                ),
            )->id;
            $api->entries->update(
                $scenario->owner,
                $entry,
                $scenario->version($entry),
                EntryPatch::in('en')->withSummary('English summary')->withBody(str_repeat('e', 65536)),
            );
            $api->entries->update(
                $scenario->owner,
                $entry,
                $scenario->version($entry),
                EntryPatch::in('de')->withTitle('Deutscher Titel')->withSummary('')->withBody(str_repeat('d', 65536)),
            );
            $api->collections->update(
                $scenario->owner,
                $root,
                $scenario->version($root),
                CollectionPatch::in('en')->withBody('Required complete header'),
            );
            $api->collections->attach(
                $scenario->owner,
                Identity::create(),
                new MembershipDraft($root, $entry),
                $scenario->version($root),
            );
            $core->personalMarks()->set($scenario->owner, $root, 'follow', true);
            $query = new OccurrenceQuery('2026-11-01', '2026-11-08', locale: 'de-AT', pageSize: 2);
            $core->preparationMaintenance()->execute(MaintenanceAction::Rebuild, $root, $query);
            $reader = $core->collectionOccurrences(str_repeat('read-shape-', 4));
            $full = $reader->read($scenario->owner, $root, $query);
            self::assertSame(str_repeat('d', 65536), $full->items[0]->publication->body);
            $expected = $this->items($full);
            foreach ($expected as &$item) {
                unset($item['publication']['body'], $item['publication']['textLocales']['body']);
            }
            unset($item);
            foreach ([PublicationReadShape::Summary, PublicationReadShape::Page] as $shape) {
                $recording->statements = [];
                $lean = $reader->read($scenario->owner, $root, $query->withRepresentation($shape));
                self::assertSame($expected, $this->items($lean));
                self::assertSame('', $lean->items[0]->publication->summary);
                self::assertSame('de', $lean->items[0]->publication->textLocales['title']);
                self::assertFalse($lean->items[0]->publication->bodyAvailable);
                $bodyLoads = array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM publication_text')
                        && str_contains(
                            $sql,
                            ',body',
                        ),
                );
                self::assertCount(PublicationReadShape::Page === $shape ? 1 : 0, $bodyLoads);
                self::assertSame(
                    PublicationReadShape::Page === $shape ? $full->collection->body : null,
                    $lean->collection->body,
                );
                self::assertSame(PublicationReadShape::Page === $shape, $lean->collection->bodyAvailable);
                $next = $reader->read(
                    $scenario->owner,
                    $root,
                    new OccurrenceQuery(
                        $query->dateFrom, $query->dateUntil, locale: $query->locale,
                        pageSize: 2, after: $lean->nextCursor, representation: $shape,
                    ),
                );
                self::assertCount(2, $next->items);
                self::assertNotSame($lean->items[0]->target->key(), $next->items[0]->target->key());
            }
            $personal = $core
                ->personalStreamReader(str_repeat('read-shape-', 4))->read(
                    $scenario->owner,
                    $query->withRepresentation(PublicationReadShape::Page),
                );
            self::assertSame($expected, $this->items($personal));
            self::assertFalse($personal->items[0]->publication->bodyAvailable);
            $recording->statements = [];
            $catalogue = $core->catalogueReader(str_repeat('read-shape-', 4))->occurrences(
                $scenario->owner,
                new CatalogueQuery(kind: 'content', type: 'calendify.event', locale: $query->locale),
                $query->withRepresentation(PublicationReadShape::Page),
            );
            self::assertCount(2, $catalogue->items);
            self::assertSame($expected, $this->items($catalogue));
            self::assertFalse($catalogue->items[0]->publication->bodyAvailable);
        } finally {
            $connection->close();
            $scenario->connection->close();
        }
    }

    /** @return list<array<string,mixed>> */
    private function items(
        CollectionOccurrencePage|PersonalStreamPage|CollectionHistoryPage|CatalogueOccurrencePage $page,
    ): array {
        return json_decode((new CalendarPageEncoder())->encode($page), true, 32, \JSON_THROW_ON_ERROR)['items'];
    }

    public function testHistoryShapeKeepsCompletedOrderWithCoreMaintainedMemberships(): void
    {
        $scenario = new PublicationScenario();
        $connection = SyntheticDatabase::connect(classificationCache: ClassificationCacheMode::OnWrite);
        $core = new CoreServices($connection, $scenario->accounts->clock);
        try {
            $root = $scenario->calendar('history-shape')->id;
            $api = $core->resources();
            $api->collections->update(
                $scenario->owner,
                $root,
                $scenario->version($root),
                CollectionPatch::in('en')->withBody('History header'),
            );
            foreach (range(1, 4) as $day) {
                $entry = $api->entries->create(
                    $scenario->owner,
                    new PublicationDraft(
                        $scenario->publisher,
                        'calendify.event',
                        'en',
                        'History ' . $day,
                        'history-shape-' . $day,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'public',
                        'published',
                        FixedTimeDefinition::date('2026-10-0' . $day),
                    ),
                )->id;
                $api->entries->update(
                    $scenario->owner,
                    $entry,
                    $scenario->version($entry),
                    EntryPatch::in('en')->withBody(str_repeat('h', 65536)),
                );
                $api->collections->attach(
                    $scenario->owner,
                    Identity::create(),
                    new MembershipDraft($root, $entry),
                    $scenario->version($root),
                );
            }
            $reader = $core->collectionOccurrences(str_repeat('history-shape-', 3));
            $query = new OccurrenceHistoryQuery(pageSize: 2);
            $full = $reader->history(null, $root, $query);
            $expected = $this->items($full);
            foreach ($expected as &$item) {
                unset($item['publication']['body'], $item['publication']['textLocales']['body']);
            }
            unset($item);
            $lean = $reader->history(null, $root, $query->withRepresentation(PublicationReadShape::Page));
            self::assertCount(2, $lean->items);
            self::assertSame($expected, $this->items($lean));
            self::assertSame($full->collection->body, $lean->collection->body);
            self::assertFalse($lean->items[0]->publication->bodyAvailable);
        } finally {
            $connection->close();
            $scenario->connection->close();
        }
    }

    public function testOutlineShapeKeepsAuthoredDaysAndCompleteHeader(): void
    {
        $scenario = new PublicationScenario();
        $connection = SyntheticDatabase::connect(classificationCache: ClassificationCacheMode::OnWrite);
        $core = new CoreServices($connection, $scenario->accounts->clock);
        try {
            $api = $core->resources();
            $root = $api->collections->create(
                $scenario->owner,
                new PublicationDraft(
                    $scenario->publisher,
                    'calendify.programme',
                    'en',
                    'Outline',
                    'outline-shape',
                    '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}',
                    'public',
                    'published',
                ),
            )->id;
            $api->collections->update(
                $scenario->owner,
                $root,
                $scenario->version($root),
                CollectionPatch::in('en')->withBody('Outline header'),
            );
            foreach (range(0, 2) as $day) {
                $entry = $api->entries->create(
                    $scenario->owner,
                    new PublicationDraft(
                        $scenario->publisher,
                        'calendify.entry',
                        'en',
                        'Entry ' . $day,
                        'outline-shape-' . $day,
                        '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                        'public',
                        'published',
                        RelativeTimeDefinition::date($day),
                        context: $root,
                        contextVersion: $scenario->version($root),
                    ),
                )->id;
                $api->entries->update(
                    $scenario->owner,
                    $entry,
                    $scenario->version($entry),
                    EntryPatch::in('en')->withBody(str_repeat('o', 65536)),
                );
            }
            $reader = $core->programmeReader(str_repeat('outline-shape-', 3));
            $query = new ProgrammeOutlineQuery(pageSize: 2);
            $full = $reader->read(null, $root, $query);
            $lean = $reader->read(null, $root, $query->withRepresentation(PublicationReadShape::Page));
            self::assertCount(2, $lean->items);
            self::assertSame(array_column($full->items, 'programmeDay'), array_column($lean->items, 'programmeDay'));
            self::assertSame(array_map(static fn($item): string => (string) $item->publication->id, $full->items),
                array_map(static fn($item): string => (string) $item->publication->id, $lean->items));
            self::assertSame($full->programme->body, $lean->programme->body);
            self::assertSame(65536, \strlen($full->items[0]->publication->body ?? ''));
            self::assertFalse($lean->items[0]->publication->bodyAvailable);
            self::assertNull($lean->items[0]->publication->body);
        } finally {
            $connection->close();
            $scenario->connection->close();
        }
    }
}
