<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Calendify\Core\Integration\Http\ProgrammeOutlineQueryInput;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class CalendarQueryInputTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalidQueries(): iterable
    {
        yield 'unsupported country filter' => ['country=GB'];
        yield 'unsupported postal filter' => ['postalCode=SW1A+1AA'];
        yield 'unsupported sort' => ['sort=title'];
        yield 'nested title phrase' => ['q[]=hidden'];
        yield 'title phrase limit' => ['q=' . str_repeat('x', 201)];
        yield 'title phrase control' => ['q=%00hidden'];
        yield 'nested rank' => ['sort[]=popular'];
        yield 'offset pagination' => ['page=2'];
        yield 'untrusted owner' => ['owner=someone'];
        yield 'nested query' => ['dateFrom[value]=2026-11-01'];
        yield 'only start' => ['dateFrom=2026-11-01'];
        yield 'only end' => ['dateUntil=2026-11-08'];
        yield 'repeated dates' => ['dateFrom=2026-11-01&dateFrom=2026-11-02'];
        yield 'encoded duplicate' => ['dateFrom=2026-11-01&%64ateFrom=2026-11-02'];
        yield 'duplicate page size' => ['pageSize=30&pageSize=100'];
        yield 'empty key' => ['=value'];
        yield 'leading zero' => ['pageSize=01'];
        yield 'signed number' => ['pageSize=%2B1'];
        yield 'decimal number' => ['pageSize=1.0'];
        yield 'scientific number' => ['pageSize=1e2'];
        yield 'zero' => ['pageSize=0'];
        yield 'maximum page' => ['pageSize=101'];
        yield 'empty cursor' => ['after='];
        yield 'cursor limit' => ['after=' . str_repeat('x', 4097)];
        yield 'request limit' => ['after=' . str_repeat('x', 8193)];
        yield 'locale limit' => ['locale=' . str_repeat('x', 36)];
        yield 'timezone limit' => ['timezone=' . str_repeat('x', 65)];
        yield 'nested filter' => ['track[0][hidden]=secret'];
        yield 'scalar array collision' => ['track=A&track[]=B'];
        yield 'duplicate numeric index' => ['track[0]=A&track[0]=B'];
        yield 'indexed append collision' => ['track[0]=A&track[]=B'];
        yield 'associative filter' => ['track[hidden]=value'];
        yield 'too many filter values' => [implode('&', array_fill(0, 33, 'track[]=value'))];
        yield 'invalid room identity' => ['room=made-up'];
        yield 'invalid category identity' => ['category=made-up'];
        yield 'noncanonical uppercase identity' => ['category=12345678-1234-4234-8234-ABCDEFABCDEF'];
        yield 'nested category identity' => ['category[0][id]=hidden'];
        yield 'category scalar-array collision' => ['category=value&category[]=other'];
        yield 'invalid location identity' => ['location=made-up'];
        yield 'invalid spoken language' => ['language=en*'];
        yield 'invalid favorite boolean' => ['favorites=true'];
        yield 'empty track' => ['track='];
        yield 'filter controls' => ['track=%00hidden'];
        yield 'unknown temporal state' => ['temporal=ended_forever'];
        yield 'nested temporal state' => ['temporal[mode]=all'];
        yield 'untrusted reference time' => ['asOf=2026-11-01'];
        yield 'ambiguous collection default dates' => ['collectionWindow=1&dateFrom=2026-11-01&dateUntil=2026-11-03'];
        yield 'invalid collection default boolean' => ['collectionWindow=true'];
    }

    public function testDayCountsAreOptionalClosedPageMetadataAndSurviveFilterCopies(): void
    {
        $defaults = new OccurrenceQuery('2026-11-01', '2026-11-03');
        self::assertFalse(OccurrenceQueryInput::from(Request::create('/'), $defaults)->filters->dayCounts);
        $query = OccurrenceQueryInput::from(Request::create('/?dayCounts=1'), $defaults);
        self::assertTrue($query->requiresSelection());
        self::assertSame('1', $query->selectionValues()['dayCounts']);
        self::assertTrue($query->filters->withTemporal('all')->withFavorites()->withDateMode('starts')->dayCounts);
        self::assertArrayNotHasKey('dayCounts', $query->filters->withDayCounts(false)->valuesForQuery());
        foreach (['dayCounts=true', 'dayCounts[]=1', 'dayCounts=1&dayCounts=0'] as $invalid) {
            try {
                OccurrenceQueryInput::from(Request::create('/?' . $invalid), $defaults);
                self::fail('Invalid day-count flag accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringStartsWith('reader.', $failure->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        new OccurrenceHistoryQuery(filters: $query->filters);
    }

    public function testWindowDateModeDefaultsToOverlapAndExplicitChoicesSurviveCopiesAndExport(): void
    {
        $defaults = new OccurrenceQuery('2026-11-01', '2026-11-02');
        self::assertNull(OccurrenceQueryInput::from(Request::create('/'), $defaults)->filters->dateMode);
        foreach (['overlap', 'starts'] as $mode) {
            $query = OccurrenceQueryInput::from(Request::create('/?dateMode=' . $mode), $defaults);
            self::assertSame($mode, $query->filters->withTemporal('all')->withFavorites()->dateMode);
            self::assertSame($mode, $query->selectionValues()['dateMode']);
            self::assertSame(
                $mode,
                OccurrenceQueryInput::forExport(Request::create('/?dateMode=' . $mode), $defaults)->filters->dateMode,
            );
        }
        foreach (['dateMode=ends', 'dateMode=starts&dateMode=overlap', 'dateMode[]=starts'] as $invalid) {
            try {
                OccurrenceQueryInput::from(Request::create('/?' . $invalid), $defaults);
                self::fail('Invalid date mode accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringStartsWith('reader.', $failure->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        new OccurrenceHistoryQuery(filters: new OccurrenceFilters(dateMode: 'starts'));
    }

    public function testHistoryUsesClosedPointAndBidirectionalCursorGrammar(): void
    {
        $id = '00000000-0000-4000-8000-000000000001';
        $query = OccurrenceQueryInput::history(
            Request::create('/?pageSize=2&asOf=2020-01-01T00%3A00%3A00.000000Z&before=opaque&category[]=' . $id),
        );
        self::assertSame(2, $query->pageSize);
        self::assertSame('opaque', $query->before);
        self::assertSame([$id], $query->filters->categories);
        self::assertNull($query->after);
        $defaults = OccurrenceQueryInput::history(Request::create('/'), 'Europe/Berlin', 'de');
        self::assertSame('Europe/Berlin', $defaults->timezone);
        self::assertSame('de', $defaults->locale);
        foreach (
            [
                'dateFrom=2020-01-01',
                'pageSize=101',
                'pageSize=1.5',
                'after=x',
                'before=x',
                'asOf=2020-01-01',
                'asOf=2020-02-30T00%3A00%3A00.000000Z',
                'asOf=2020-01-01T00%3A00%3A00.000000Z&after=x&before=y',
                'timezone[]=UTC',
                'pageSize=1&pageSize=2',
                'favorites=2',
                'temporal=live',
                'sort=popular',
                'q=term',
                'category[bad]=x',
            ] as $invalid
        ) {
            try {
                OccurrenceQueryInput::history(Request::create('/?' . $invalid));
                self::fail('History accepted ' . $invalid);
            } catch (InvalidArgumentException $failure) {
                self::assertStringStartsWith('reader.', $failure->getMessage());
            }
        }
        self::assertSame(
            '2026-11-01T10:00:00.000000Z',
            $defaults->at(new DateTimeImmutable('2026-11-01T10:00:00Z'))->asOf,
        );
        $this->expectException(InvalidArgumentException::class);
        (new OccurrenceHistoryQuery(asOf: '2030-01-01T00:00:00.000000Z'))->at(
            new DateTimeImmutable('2026-11-01T10:00:00Z'),
        );
    }

    public function testUndatedProgrammeCriteriaHaveClosedIndependentGrammar(): void
    {
        $id = '00000000-0000-4000-8000-000000000001';
        $query = ProgrammeOutlineQueryInput::from(
            Request::create(
                '/?category[]=' . $id . '&category[]=' . $id . '&location=' . $id
                . '&q=%20Workshop++Workshop%20&sort=popular&filterOptions=1&limit=1',
            ),
        );
        self::assertSame([$id], $query->filters->categories);
        self::assertSame([$id], $query->filters->locations);
        self::assertSame('Workshop Workshop', $query->text);
        self::assertSame(
            [
                'category' => [$id],
                'location' => [$id],
                'filterOptions' => '1',
                'q' => 'Workshop Workshop',
                'sort' => 'popular',
            ],
            $query->selectionValues(),
        );
        self::assertSame([], ProgrammeOutlineQueryInput::from(Request::create('/'))->selectionValues());
        self::assertTrue(
            ProgrammeOutlineQueryInput::from(Request::create('/?view=weeks'), ['view'], true)->filters->options,
        );
        foreach (
            [
                'dateFrom=2026-11-01',
                'view=weeks',
                'q=a&q=b',
                'q[]=workshop',
                'sort=fuzzy',
                'filterOptions=2',
                'limit=1.5',
                'category[bad]=no',
                'location=unknown',
            ] as $invalid
        ) {
            try {
                ProgrammeOutlineQueryInput::from(Request::create('/?' . $invalid));
                self::fail('Undated programme accepted ' . $invalid);
            } catch (InvalidArgumentException $failure) {
                self::assertMatchesRegularExpression('/\\A(?:reader|programme|identity)\\./', $failure->getMessage());
            }
        }
    }

    public function testAcceptedDefaultIsNinetyUtcDaysAcrossLeapMonthBoundaries(): void
    {
        $query = OccurrenceQuery::upcoming(new DateTimeImmutable('2028-02-01T00:30:00+14:00'));
        self::assertSame('2028-01-31', $query->dateFrom);
        self::assertSame('2028-04-30', $query->dateUntil);
        self::assertSame('UTC', $query->timezone);
        self::assertSame('en', $query->locale);
        self::assertSame(30, $query->pageSize);
        self::assertNull($query->after);
    }

    public function testAnExplicitApiWindowUsesBoundedAncillaryDefaults(): void
    {
        $query = OccurrenceQueryInput::from(Request::create('/calendar?dateFrom=2026-11-01&dateUntil=2026-11-08'));
        self::assertSame('UTC', $query->timezone);
        self::assertSame('en', $query->locale);
        self::assertSame(30, $query->pageSize);
        self::assertNull($query->after);
    }

    public function testExplicitClosedQueryMapsOnlyTheExistingCoreFields(): void
    {
        $request = Request::create(
            '/calendar?dateFrom=2026-11-01&dateUntil=2026-12-01&timezone=Europe%2FBerlin&locale=de-CH&pageSize=100&after=invented.cursor',
        );
        $query = OccurrenceQueryInput::from($request);
        self::assertSame('2026-11-01', $query->dateFrom);
        self::assertSame('2026-12-01', $query->dateUntil);
        self::assertSame('Europe/Berlin', $query->timezone);
        self::assertSame('de-CH', $query->locale);
        self::assertSame(100, $query->pageSize);
        self::assertSame('invented.cursor', $query->after);
    }

    public function testTrustedViewDefaultsDoNotInheritAnOldContinuation(): void
    {
        $defaults = new OccurrenceQuery('2026-11-01', '2026-11-08', 'UTC', 'en', 30, 'old.cursor');
        $query = OccurrenceQueryInput::from(Request::create('/calendar?locale=de'), $defaults);
        self::assertSame('2026-11-01', $query->dateFrom);
        self::assertSame('2026-11-08', $query->dateUntil);
        self::assertSame('UTC', $query->timezone);
        self::assertSame('de', $query->locale);
        self::assertSame(30, $query->pageSize);
        self::assertNull($query->after);
    }

    public function testClosedMultiValueFiltersNormalizeWithoutLosingCommaOrUnicodeValues(): void
    {
        $query = OccurrenceQueryInput::from(
            Request::create(
                '/calendar?track[]=Cloud%2C+AI&track[]=%E6%97%A5%E6%9C%AC&track[]=Cloud%2C+AI&format[0]=Talk&language[]=EN-us&favorites=1&filterOptions=1',
            ),
            new OccurrenceQuery('2026-11-01', '2026-11-08'),
        );
        self::assertSame(['Cloud, AI', '日本'], $query->filters->tracks);
        self::assertSame(['Talk'], $query->filters->formats);
        self::assertSame(['en-us'], $query->filters->languages);
        self::assertTrue($query->filters->favoritesOnly);
        self::assertTrue($query->filters->options);
        self::assertTrue($query->filters->requiresSelection());
    }

    public function testTemporalAndCollectionDefaultsAreClosedOptionalCapabilities(): void
    {
        $defaults = OccurrenceQuery::upcoming(new DateTimeImmutable('2026-10-25T12:00:00Z'));
        $query = OccurrenceQueryInput::from(Request::create('/calendar?collectionWindow=1&temporal=auto'), $defaults);
        self::assertTrue($query->collectionWindow);
        self::assertSame('auto', $query->filters->temporal);
        self::assertFalse((new OccurrenceFilters(temporal: 'all'))->requiresSelection());
        self::assertTrue((new OccurrenceFilters(temporal: 'live'))->requiresSelection());
    }

    public function testCategoryAndLocationSetsStayCanonicalAcrossDerivedFiltersAndExports(): void
    {
        $category = '12345678-1234-4234-8234-abcdefabcdef';
        $place = '12345678-1234-4234-8234-123456789013';
        $request = Request::create(
            '/calendar?category[]=' . $category . '&category[]=' . $category . '&location=' . $place,
        );
        $query = OccurrenceQueryInput::from($request, new OccurrenceQuery('2026-11-01', '2026-11-08'));
        self::assertSame([$category], $query->filters->categories);
        self::assertSame([$place], $query->filters->locations);
        self::assertTrue($query->filters->requiresSelection());
        self::assertSame([$category], $query->filters->withFavorites()->withTemporal('live')->categories);
        self::assertSame([$place], $query->filters->withTemporal('all')->withFavorites()->locations);
        self::assertSame([$category], $query->filters->valuesForQuery()['category']);
        self::assertEquals($query->filters, OccurrenceQueryInput::forExport($request, $query)->filters);
    }

    public function testTitleAndRankSelectionSurviveDerivedFiltersAndWindows(): void
    {
        $query = OccurrenceQueryInput::from(
            Request::create('/calendar?q=%20Workshop%20%20100%25%20&sort=relevance'),
            new OccurrenceQuery('2026-11-01', '2026-11-03'),
        );
        self::assertSame('Workshop 100%', $query->text);
        self::assertTrue($query->requiresSelection());
        self::assertSame('relevance', $query->sort);
        self::assertSame(['q' => 'Workshop 100%', 'sort' => 'relevance'], $query->selectionValues());
        $derived = $query
            ->withFilters($query->filters->withFavorites())->withCollectionWindow()->resolveCollectionWindow(
                null,
                new DateTimeImmutable('2026-11-01T12:00:00Z'),
                366,
            );
        self::assertSame($query->text, $derived->text);
        self::assertSame($query->sort, $derived->sort);
        self::assertFalse((new OccurrenceQuery('2026-11-01', '2026-11-03', sort: 'relevance'))->requiresSelection());
    }

    #[DataProvider('invalidQueries')]
    public function testUnsupportedNestedDuplicateAndUnboundedWireInputIsRejected(string $wire): void
    {
        $this->expectException(InvalidArgumentException::class);
        OccurrenceQueryInput::from(
            Request::create('/calendar?' . $wire),
            new OccurrenceQuery('2026-11-01', '2026-11-08'),
        );
    }

    public function testConstructionWithoutTrustedDefaultsRequiresExplicitDates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OccurrenceQueryInput::from(Request::create('/calendar'));
    }

    public function testGetBodyCannotProvideHiddenQueryOrOwnerValues(): void
    {
        $request = Request::create('/calendar', 'GET', content: '{"owner":"someone"}');
        $this->expectException(InvalidArgumentException::class);
        OccurrenceQueryInput::from($request, new OccurrenceQuery('2026-11-01', '2026-11-08'));
    }
}
