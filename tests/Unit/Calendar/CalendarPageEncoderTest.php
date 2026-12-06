<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\IdentityAccess\Dto\Publisher as PublisherView;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection as CalendarPublication;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder;
use DateTimeImmutable;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CalendarPageEncoderTest extends TestCase
{
    public function testHistoryJsonXmlAndPublishedSchemaHaveAnExplicitPointInsteadOfAFakeWindow(): void
    {
        $ordinary = $this->page('Invented historical text');
        $query = (new OccurrenceHistoryQuery())->at(new DateTimeImmutable('2026-11-01T10:00:00Z'));
        $page = new CollectionHistoryPage($ordinary->collection, $ordinary->items, 'older', 'newer', $query);
        $document = json_decode((new CalendarPageEncoder())->encode($page), false, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('2026-11-01T10:00:00.000000Z', $document->history->asOf);
        self::assertSame('start_desc', $document->history->order);
        self::assertSame('older', $document->nextCursor);
        self::assertSame('newer', $document->previousCursor);
        self::assertObjectNotHasProperty('window', $document);
        $xml = (new XmlOccurrencePageEncoder())->encode($page);
        self::assertStringContainsString('<calendarHistoryPage ', $xml);
        self::assertStringContainsString('<previousCursor>newer</previousCursor>', $xml);
        self::assertStringNotContainsString('<window>', $xml);
        $source = file_get_contents(__DIR__ . '/../../../resources/openapi/calendar-page-1.schema.json');
        self::assertIsString($source);
        $resolver = new SchemaResolver();
        $resolver->registerRaw(
            json_decode($source, false, flags: \JSON_THROW_ON_ERROR),
            'urn:calendify:response:calendar-page:1',
        );
        $validator = (new Validator())->setResolver($resolver);
        self::assertTrue(
            $validator
                ->validate($document, 'urn:calendify:response:calendar-page:1#/$defs/CalendarHistoryPage')->isValid(),
        );
        $document->window = new stdClass();
        self::assertFalse(
            $validator
                ->validate($document, 'urn:calendify:response:calendar-page:1#/$defs/CalendarHistoryPage')->isValid(),
        );
    }

    private function page(string $body): CollectionOccurrencePage
    {
        $root = new CalendarPublication(
            Identity::create(),
            'calendify.calendar',
            '1',
            true,
            'Invented calendar',
            null,
            null,
            [],
            null,
            null,
            null,
        );
        $content = new CalendarPublication(
            Identity::create(),
            'calendify.event',
            '2',
            true,
            '',
            'Invented summary',
            $body,
            ['title' => 'de', 'body' => 'en'],
            'scheduled',
            'en',
            new PublisherView(Identity::create(), 'Invented publisher', 'public', '1'),
            locationType: 'virtual',
            virtualLocationName: 'Invented webinar',
            virtualLocationUrl: 'https://example.invalid/join',
        );
        $target = SelectionTarget::occurrence($content->id, Identity::create(), 'unit');
        $item = new OccurrenceItem($target, OccurrenceTime::utc('2026-11-01 01:02:03.000001', null), $content);

        return new CollectionOccurrencePage($root, [$item], null, '2026-11-01', '2026-11-08', 'UTC', 'de-CH');
    }

    public function testFullJsonKeepsPublicIdentityExactTimeTextLanguagesAndInlineProjectionCapabilities(): void
    {
        $body = str_repeat("Invented \"text\" / \\ \n😀 é\t", 1000);
        $page = $this->page($body);
        $encoded = (new CalendarPageEncoder())->encode($page);
        $document = json_decode($encoded, true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame($body, $document['items'][0]['publication']['body']);
        self::assertSame((string) $page->items[0]->target->series, $document['items'][0]['target']['seriesId']);
        self::assertSame('2026-11-01 01:02:03.000001', $document['items'][0]['time']['start_utc']);
        self::assertSame(['title' => 'de', 'body' => 'en'], $document['items'][0]['publication']['textLocales']);
        self::assertSame('Invented publisher', $document['items'][0]['publication']['publisher']['name']);
        self::assertSame(['media' => true, 'facets' => true], $document['items'][0]['publication']['capabilities']);
        self::assertNull($document['items'][0]['publication']['cover']);
        self::assertSame([], $document['items'][0]['publication']['categories']);
        self::assertNull($document['items'][0]['target']['runId']);
        self::assertNull($document['nextCursor']);
        self::assertSame('UTC', $document['window']['timezone']);
    }

    public function testEmptyLanguageMapIsAnObjectAndEmptyPageRemainsAList(): void
    {
        $base = $this->page('');
        $empty = new CollectionOccurrencePage(
            $base->collection,
            [],
            null,
            $base->dateFrom,
            $base->dateUntil,
            'UTC',
            'en',
        );
        $wire = (new CalendarPageEncoder())->encode($empty);
        $decoded = json_decode($wire, false, 16, \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded->calendar->textLocales);
        self::assertSame([], $decoded->items);
        self::assertNull($decoded->nextCursor);
    }

    public function testPersonalPageSharesFullItemEncodingWithoutInventingAnEditorialHeader(): void
    {
        $base = $this->page('Invented private stream body');
        $page = new PersonalStreamPage(
            $base->items,
            null,
            $base->dateFrom,
            $base->dateUntil,
            $base->timezone,
            $base->locale,
        );
        $decoded = json_decode((new CalendarPageEncoder())->encode($page), true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame(['window', 'items', 'nextCursor'], array_keys($decoded));
        self::assertSame('Invented private stream body', $decoded['items'][0]['publication']['body']);
        self::assertSame('2026-11-01 01:02:03.000001', $decoded['items'][0]['time']['start_utc']);
        self::assertNull($decoded['nextCursor']);
    }
}
