<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Media\Value\RequiredAttribution;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\CatalogueItem;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection as CalendarPublication;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CalendarPageContractTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function shapes(): iterable
    {
        foreach (['date', 'unknown', 'zoned'] as $shape) {
            yield $shape => [$shape];
        }
    }

    #[DataProvider('shapes')]
    public function testPublishedResponseSchemaAcceptsActualEncodedCoreTimeShapes(string $shape): void
    {
        self::assertTrue(
            $this
                ->validator()->validate($this->document($shape), 'urn:calendify:response:calendar-page:1')->isValid(),
        );
    }

    private function validator(): Validator
    {
        $source = file_get_contents(__DIR__ . '/../../../resources/openapi/calendar-page-1.schema.json');
        self::assertIsString($source);
        $schema = json_decode($source, false, flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $schema);
        $resolver = new SchemaResolver();
        $resolver->registerRaw($schema, 'urn:calendify:response:calendar-page:1');

        return (new Validator())->setResolver($resolver);
    }

    private function document(string $shape, bool $room = false, bool $cover = false): stdClass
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
        $location = $room ? new Location(
            Identity::create(),
            Identity::create(),
            '1',
            new LocationDetails('Invented Hall'),
        ) : null;
        $image = $cover ? new MediaView(
            Identity::create(),
            'cover',
            'en',
            'Invented <b>alt</b>',
            '',
            'Invented credit',
            'LicenseRef-Permission',
            'Invented holder',
            800,
            400,
            new RequiredAttribution('Invented creator', 'https://example.invalid/source'),
        ) : null;
        $content = new CalendarPublication(
            Identity::create(),
            'calendify.event',
            '1',
            true,
            '',
            null,
            'Invented body',
            ['title' => 'en', 'body' => 'en'],
            'scheduled',
            null,
            null,
            $location,
            $room ? 'https://stream.example.invalid/hall' : null,
            $image,
            [],
            'public',
        );
        $time = match ($shape) {
            'date' => OccurrenceTime::date('2026-11-01', '2026-11-04'),
            'unknown' => OccurrenceTime::date('2026-11-01', null, true),
            default => OccurrenceTime::utc('2026-11-01 00:00:00.000001', null),
        };
        $page = new CollectionOccurrencePage(
            $root,
            [
                new OccurrenceItem(
                    SelectionTarget::occurrence($content->id, Identity::create(), 'unit'), $time, $content,
                ),
            ],
            null,
            '2026-11-01',
            '2026-11-08',
            'UTC',
            'en',
        );
        $value = json_decode((new CalendarPageEncoder())->encode($page), false, flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $value);

        return $value;
    }

    public function testRequiredNullableFieldCannotSilentlyBecomeOmitted(): void
    {
        $document = $this->document('date');
        unset($document->items[0]->publication->body);
        self::assertFalse($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
    }

    public function testOptionalTemporalSelectionAndCurrentStateHaveAClosedPublishedShape(): void
    {
        $document = $this->document('zoned');
        $document->temporalFilter = 'not_past';
        $document->items[0]->temporalState = 'live';
        self::assertTrue($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
        $document->items[0]->temporalState = 'active_forever';
        self::assertFalse($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
    }

    public function testDateCannotBecomeAnInventedUtcInstantUnderTheSameShape(): void
    {
        $document = $this->document('date');
        $document->items[0]->time->start_utc = '2026-11-01 00:00:00.000000';
        self::assertFalse($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
    }

    public function testActualAssignedRoomAndStreamEncodingUsesThePublishedCompactShape(): void
    {
        $document = $this->document('zoned', room: true);
        self::assertSame('Invented Hall', $document->items[0]->publication->location->label);
        self::assertSame('https://stream.example.invalid/hall', $document->items[0]->publication->liveStreamUrl);
        self::assertTrue($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
        $document->items[0]->publication->location->privateCatalogue = 'unexpected';
        self::assertFalse($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
    }

    public function testActualCoverAndMetadataConformWithoutAllowingPrivateImageFields(): void
    {
        $document = $this->document('date', room: true, cover: true);
        self::assertSame('Invented <b>alt</b>', $document->items[0]->publication->cover->alt);
        self::assertSame('', $document->items[0]->publication->cover->caption);
        self::assertSame('Invented creator', $document->items[0]->publication->cover->requiredAttribution->creator);
        self::assertTrue($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
        $document->items[0]->publication->cover->assetId = (string) Identity::create();
        self::assertFalse($this->validator()->validate($document, 'urn:calendify:response:calendar-page:1')->isValid());
    }

    public function testAuthoredListPageContractAcceptsActualProjectionAndRejectsPrivateOrMissingFields(): void
    {
        $item = new CatalogueItem(
            Identity::create(), 'content', 'calendify.event', 'Listed event', null, 'en', '1',
            firstAppointment: OccurrenceTime::date('2026-11-01', '2026-11-02'), mainCollection: new PublicationLink(
                Identity::create(), PublicationKind::Collection, 'calendify.calendar', 'Readable calendar', 'en',
            ), visibility: 'public',
        );
        $resource = CataloguePageResource::from(new CataloguePage([$item], 1, null, 'en'));
        $document = json_decode(json_encode($resource, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
        $schema = 'urn:calendify:response:calendar-page:1#/$defs/CataloguePage';
        self::assertTrue($this->validator()->validate($document, $schema)->isValid());
        $document->items[0]->mainCollection->owner = (string) Identity::create();
        self::assertFalse($this->validator()->validate($document, $schema)->isValid());
        $document->items[0]->mainCollection = null;
        self::assertTrue($this->validator()->validate($document, $schema)->isValid());
        $document->items[0]->owner = (string) Identity::create();
        self::assertFalse($this->validator()->validate($document, $schema)->isValid());
        unset($document->items[0]->owner, $document->items[0]->summary);
        self::assertFalse($this->validator()->validate($document, $schema)->isValid());
        $document->items[0]->summary = null;
        $document->total = '1';
        self::assertFalse($this->validator()->validate($document, $schema)->isValid());
    }

    public function testCappedCountMetadataDoesNotRestrictTheNumberedPositionAndHasAClosedTypedShape(): void
    {
        $resource = CataloguePageResource::from(
            new CataloguePage([], 3, 'opaque-continuation', 'en', true, 4, 3),
        );
        $document = json_decode(json_encode($resource, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $document);
        $schema = 'urn:calendify:response:calendar-page:1#/$defs/CataloguePage';
        self::assertTrue($this->validator()->validate($document, $schema)->isValid());
        foreach (['totalIsLowerBound' => 'true', 'page' => 0, 'totalCap' => 0] as $field => $invalid) {
            $changed = clone $document;
            $changed->{$field} = $invalid;
            self::assertFalse($this->validator()->validate($changed, $schema)->isValid());
            unset($changed->{$field});
            self::assertFalse($this->validator()->validate($changed, $schema)->isValid());
        }
        $document->page = null;
        self::assertTrue($this->validator()->validate($document, $schema)->isValid());
    }
}
