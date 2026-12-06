<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\IdentityAccess\Dto\Publisher as PublisherView;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection as CalendarPublication;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder as CalendarPageEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

final class CalendarXmlEncoderTest extends TestCase
{
    /** @return iterable<string,array{OccurrenceTime}> */
    public static function times(): iterable
    {
        yield 'date stays a date' => [OccurrenceTime::date('2026-11-01', '2026-11-03')];
        yield 'unknown clock time' => [OccurrenceTime::date('2026-11-01', null, true)];
        yield 'UTC exact microseconds' => [OccurrenceTime::utc('2026-11-01 01:02:03.000001', null)];
    }

    #[DataProvider('times')]
    public function testFullXmlPreservesIdentityExactTimeNullEmptyTextLanguagesAndCapabilities(OccurrenceTime $time,
    ): void {
        $body = str_repeat("Invented <text> & \"quotes\" ' \\ é 😀\r\n\t", 1000);
        $page = $this->page($body, $time);
        $wire = (new CalendarPageEncoder())->encode($page);
        $xml = simplexml_load_string($wire);
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        self::assertSame('calendarPage', $xml->getName());
        self::assertSame($body, (string) $xml->items->item->publication->body);
        self::assertSame('', (string) $xml->items->item->publication->title);
        self::assertSame(
            '',
            (string) $xml->items->item->publication->title->attributes('http://www.w3.org/2001/XMLSchema-instance')->nil,
        );
        self::assertSame(
            'true',
            (string) $xml->calendar->summary->attributes('http://www.w3.org/2001/XMLSchema-instance')->nil,
        );
        self::assertSame(
            (string) $page->items[0]->target->publication,
            (string) $xml->items->item->target->publicationId,
        );
        self::assertSame((string) $page->items[0]->target->series, (string) $xml->items->item->target->seriesId);
        self::assertSame('unit', (string) $xml->items->item->target->originalKey);
        self::assertSame(
            'true',
            (string) $xml->items->item->target->runId->attributes('http://www.w3.org/2001/XMLSchema-instance')->nil,
        );
        foreach ($time->columns() as $key => $value) {
            $node = $xml->items->item->time->{$key};
            if (null === $value) {
                self::assertSame('true', (string) $node->attributes('http://www.w3.org/2001/XMLSchema-instance')->nil);
            } else {
                self::assertSame($value, (string) $node);
            }
        }
        self::assertSame('en', (string) $xml->items->item->publication->textLocales->body);
        self::assertSame('Invented publisher', (string) $xml->items->item->publication->publisher->name);
        self::assertSame('true', (string) $xml->items->item->publication->capabilities->media);
        self::assertSame('true', (string) $xml->items->item->publication->capabilities->facets);
        self::assertSame(
            'true',
            (string) $xml->nextCursor->attributes('http://www.w3.org/2001/XMLSchema-instance')->nil,
        );
    }

    private function page(string $body, ?OccurrenceTime $time = null): CollectionOccurrencePage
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
        );
        $item = new OccurrenceItem(
            SelectionTarget::occurrence($content->id, Identity::create(), 'unit'),
            $time ?? OccurrenceTime::utc('2026-11-01 01:02:03.000001', null),
            $content,
        );

        return new CollectionOccurrencePage($root, [$item], null, '2026-11-01', '2026-11-08', 'UTC', 'de-CH');
    }

    public function testXmlForbiddenCharactersUseExplicitLosslessBase64AcrossChunkBoundaries(): void
    {
        $body = str_repeat("\x00\x01\x0Bé😀\u{FFFE}", 2000);
        $xml = simplexml_load_string((new CalendarPageEncoder())->encode($this->page($body)));
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        $node = $xml->items->item->publication->body;
        self::assertSame('base64', (string) $node['encoding']);
        self::assertSame($body, base64_decode((string) $node, true));
    }

    public function testEmptyPageAndCursorHaveExplicitDocumentedShapes(): void
    {
        $base = $this->page('');
        $page = new CollectionOccurrencePage(
            $base->collection,
            [],
            'invented.cursor.value',
            $base->dateFrom,
            $base->dateUntil,
            'UTC',
            'en',
        );
        $xml = simplexml_load_string((new CalendarPageEncoder())->encode($page));
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        self::assertCount(0, $xml->items->children());
        self::assertCount(0, $xml->calendar->textLocales->children());
        self::assertSame('invented.cursor.value', (string) $xml->nextCursor);
        self::assertSame('2026-11-01', (string) $xml->window->dateFrom);
        self::assertSame('UTC', (string) $xml->window->timezone);
    }

    public function testPersonalPageSharesValuesWithoutAnEditorialHeader(): void
    {
        $base = $this->page('Invented private body');
        $page = new PersonalStreamPage($base->items, null, $base->dateFrom, $base->dateUntil, 'UTC', 'en');
        $xml = simplexml_load_string((new CalendarPageEncoder())->encode($page));
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        self::assertSame('personalStreamPage', $xml->getName());
        $headers = $xml->xpath('/personalStreamPage/calendar');
        self::assertIsArray($headers);
        self::assertCount(0, $headers);
        self::assertSame('Invented private body', (string) $xml->items->item->publication->body);
    }

    public function testFilterChoiceIdentitiesRemainValuesInBothXmlAndJson(): void
    {
        $base = $this->page('');
        $id = '12345678-1234-4234-8234-123456789012';
        $options = [
            'tracks' => ['Cloud, AI', '日本'],
            'formats' => ['Talk'],
            'rooms' => [['id' => $id, 'label' => 'Hall <A>']],
            'languages' => ['en'],
        ];
        $page = new CollectionOccurrencePage(
            $base->collection,
            [],
            null,
            $base->dateFrom,
            $base->dateUntil,
            'UTC',
            'en',
            filterOptions: $options,
        );
        $xml = simplexml_load_string((new CalendarPageEncoder())->encode($page));
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        self::assertSame($id, (string) $xml->filterOptions->rooms->item->id);
        self::assertSame('Hall <A>', (string) $xml->filterOptions->rooms->item->label);
        self::assertSame('日本', (string) $xml->filterOptions->tracks->item[1]);
        $json = json_decode((new JsonOccurrencePageEncoder())->encode($page), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($options, $json['filterOptions']);
    }
}
