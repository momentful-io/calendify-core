<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Catalogue;

use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueItem;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use DateTimeImmutable;
use DOMDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class CatalogueQueryInputTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalidPersonalQueries(): iterable
    {
        foreach (
            [
                'personal=',
                'personal=other',
                'personal[]=owned',
                'personal=owned&personal=favorites',
                'personal=owned&kind=publisher',
                'personal=subscriptions&kind=content',
            ] as $query
        ) {
            yield $query => [$query];
        }
    }

    /** @return iterable<string,array{string}> */
    public static function invalidQueries(): iterable
    {
        foreach (
            [
                'unknown=1',
                'q=one&q=two',
                'q[]=one',
                'limit=0',
                'limit=101',
                'limit=01',
                'cursor=',
                'kind=occurrence',
                'sort=random',
                'sort=random&seed=short',
                'sort=random&seed[]=example-seed-0001',
                'sort=random&seed=example-seed-0001&seed=example-seed-0002',
                'sort=random&seed=example%20seed%200001',
                'sort=random&seed=' . str_repeat('a', 65),
                'sort=trending',
                'dateThrough=2026-11-01',
                'dateBefore=2026-11-05&dateFrom=2026-11-01',
                'dateBefore=2026-11-05&dateThrough=2026-11-06',
                'date=2026-11-05&dateBefore=2026-11-06',
                'dateBefore=',
                'date=2026-02-30',
                'date=2026-11-01&dateFrom=2026-11-01',
                'dateFrom=2026-11-02&dateThrough=2026-11-01',
                'date=2026-11-01&dateMode=before',
                'date=2026-11-01&timezone=Invented%2FUnknown',
                'timezone=UTC',
                'date=2026-11-01&kind=publisher',
                'date=2026-11-01&date=2026-11-02',
                'date[]=2026-11-01',
                'type=calendify.event&kind=publisher',
                'category=wrong',
                'location=',
                'schedules=',
                'schedules=invalid',
                'schedules[]=invalid',
                'attributes={}',
                'attributes=[]',
                'type=example.lesson&attributes={"example.lesson.difficulty":null}',
                'type=example.lesson&attributes={"example.lesson.difficulty":{"op":"ne"}}',
                'type=example.lesson&attributes={"other.type.difficulty":"advanced"}',
                'type=example.lesson&attributes={"example.lesson.difficulty":"advanced","example.lesson.difficulty":"beginner"}',
                'country=',
                'country=ZZ',
                'country[]=GB',
                'country=GB&kind=publisher',
                'postalCode=01234',
                'country=GB&postalCode=',
                'country=GB&postalCode=é',
                'country=GB&postalCode[]=SW1A',
                'schedules=00000000-0000-4000-8000-000000000001&kind=collection',
                'schedules=00000000-0000-4000-8000-000000000001&kind=publisher',
                'kind=publisher&category=00000000-0000-4000-8000-000000000001',
                'locale=../en',
                'q=' . str_repeat('x', 201),
            ] as $query
        ) {
            yield $query => [$query];
        }
    }

    public function testMainCollectionQueryIsSharedTypedAndBoundToContinuationContext(): void
    {
        $id = Identity::create();
        $query = CatalogueQueryInput::resource(
            Request::create('/api/v1/entries?mainCollection=' . $id . '&personal=owned'),
            'content',
        );
        self::assertSame((string) $id, (string) $query->mainCollection);
        self::assertSame('owned', $query->personal);
        self::assertSame(['publication'], $query->kinds());
        self::assertSame((string) $id, (string) $query->forKind('collection')->mainCollection);
        self::assertNotSame((new CatalogueQuery(kind: 'content', personal: 'owned'))->context(), $query->context());
        foreach (
            [
                'mainCollection=invalid',
                'mainCollection[]=invalid',
                'mainCollection=' . $id . '&mainCollection=' . $id,
                'mainCollection=' . $id . '&kind=publisher',
            ] as $invalid
        ) {
            try {
                CatalogueQueryInput::from(Request::create('/api/v1/catalogue?' . $invalid));
                self::fail('Main selector must retain the closed identity/query grammar.');
            } catch (InvalidArgumentException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
    }

    public function testPublisherScopeIsIndependentClosedAndBoundToContinuation(): void
    {
        $publisher = Identity::create();
        $query = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?publisher=' . $publisher));
        self::assertSame((string) $publisher, (string) $query->publisher);
        self::assertSame(['publication'], $query->kinds());
        self::assertSame([...(new CatalogueQuery())->context(), 'publisher/1', (string) $publisher], $query->context());
        [$selection, $window] = CatalogueQueryInput::occurrences(
            Request::create(
                '/api/v1/catalogue/occurrences?publisher=' . $publisher
                . '&windowFrom=2026-11-01&windowUntil=2026-11-02',
            ),
        );
        self::assertSame((string) $publisher, (string) $selection->publisher);
        self::assertSame('2026-11-01', $window->dateFrom);
        foreach (
            [
                'publisher=',
                'publisher=invalid',
                'publisher[]=value',
                'publisher=' . $publisher . '&publisher=' . $publisher,
                'publisher=' . $publisher . '&kind=publisher',
            ] as $invalid
        ) {
            try {
                CatalogueQueryInput::from(Request::create('/api/v1/catalogue?' . $invalid));
                self::fail('Invalid publisher scope must not widen the query.');
            } catch (InvalidArgumentException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
    }

    public function testFeaturedSelectionIsClosedIndependentAndBoundToContinuationContext(): void
    {
        $q = CatalogueQueryInput::from(Request::create('/?featured=1&kind=content&timeState=upcoming'));
        self::assertTrue($q->featured);
        self::assertSame('upcoming', $q->timeState);
        self::assertNotSame((new CatalogueQuery())->context(), (new CatalogueQuery(featured: true))->context());
        self::assertSame(['publication'], (new CatalogueQuery(featured: true))->kinds());
        $this->expectException(InvalidArgumentException::class);
        CatalogueQueryInput::from(Request::create('/?featured=true'));
    }

    public function testCurrentAndFutureCriteriaKeepExactClockDateAndIndependentWindowSemantics(): void
    {
        $current = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?timeState=current&timezone=America%2FNew_York'),
        );
        self::assertNull($current->dates);
        $now = new DateTimeImmutable('2026-11-01T00:30:00Z');
        self::assertTrue($current->matchesTime(OccurrenceTime::date('2026-10-31', '2026-11-01'), $now));
        self::assertFalse($current->matchesTime(OccurrenceTime::date('2026-11-01', '2026-11-02'), $now));
        self::assertTrue(
            $current->matchesTime(OccurrenceTime::utc('2026-11-01 00:30:00', '2026-11-01 01:00:00'), $now),
        );
        self::assertFalse(
            $current->matchesTime(OccurrenceTime::utc('2026-11-01 00:00:00', '2026-11-01 00:30:00'), $now),
        );
        self::assertFalse($current->matchesTime(OccurrenceTime::utc('2026-11-01 00:00:00', null), $now));
        $future = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?timeState=future&timezone=America%2FNew_York'),
        );
        self::assertTrue($future->matchesTime(OccurrenceTime::date('2026-11-01', '2026-11-02'), $now));
        self::assertFalse(
            $future->matchesTime(OccurrenceTime::utc('2026-11-01 00:30:00', '2026-11-01 01:00:00'), $now),
        );
        $upcoming = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?timeState=upcoming&timezone=America%2FNew_York'),
        );
        self::assertTrue($upcoming->matchesTime(OccurrenceTime::date('2026-10-31', '2026-11-01'), $now));
        self::assertTrue($upcoming->matchesTime(OccurrenceTime::date('2026-11-01', '2026-11-02'), $now));
        self::assertTrue(
            $upcoming->matchesTime(OccurrenceTime::utc('2026-11-01 00:30:00', '2026-11-01 01:00:00'), $now),
        );
        self::assertFalse(
            $upcoming->matchesTime(OccurrenceTime::utc('2026-11-01 00:00:00', '2026-11-01 00:30:00'), $now),
        );
        self::assertFalse($upcoming->matchesTime(OccurrenceTime::utc('2026-11-01 00:00:00', null), $now));
        self::assertNotSame($current->context(), $future->context());
        [$identity, $window] = CatalogueQueryInput::occurrences(
            Request::create(
                '/api/v1/catalogue/calendar?timeState=future&temporal=live&timezone=America%2FNew_York&windowFrom=2026-11-01&windowUntil=2026-11-02',
            ),
        );
        self::assertSame('future', $identity->timeState);
        self::assertSame('America/New_York', $identity->timezone);
        self::assertSame('live', $window->filters->temporal);
        foreach (
            [
                'timeState=',
                'timeState=past',
                'timeState[]=current',
                'timeState=current&timeState=future',
                'timeState=current&kind=publisher',
            ] as $invalid
        ) {
            try {
                CatalogueQueryInput::from(Request::create('/api/v1/catalogue?' . $invalid));
                self::fail('Expected closed time-state grammar.');
            } catch (InvalidArgumentException $failure) {
                self::assertContains(
                    $failure->getMessage(),
                    ['catalogue.invalid_time_state', 'catalogue.invalid_query', 'request.invalid'],
                );
            }
        }
    }

    public function testNativePresentationChoicesDoNotBecomeApiQueryCapabilities(): void
    {
        $request = Request::create('/search?q=+100%25_literal++tree+&kind=collection&view=grid&limit=1');
        $query = CatalogueQueryInput::from($request, 'de', presentation: true);
        self::assertSame(['100', '_literal', 'tree'], $query->terms());
        self::assertSame(
            [
                '100%_literal tree',
                'collection',
                'relevance',
                'de',
                1,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
            ],
            $query->context(),
        );
        $this->expectException(InvalidArgumentException::class);
        CatalogueQueryInput::from($request);
    }

    public function testWordPrefixesCompilePunctuationWithoutNativeOperatorsAndKeepTermLimit(): void
    {
        self::assertSame(['prog', 'sched'], (new CatalogueQuery('+prog -sched prog'))->terms());
        self::assertSame(['École', '12', '日本語'], (new CatalogueQuery('École/12,日本語'))->terms());
        self::assertSame([], (new CatalogueQuery('+*%'))->terms());
        self::assertCount(16, (new CatalogueQuery(implode('-', range('a', 'p'))))->terms());
        $this->expectException(InvalidArgumentException::class);
        new CatalogueQuery(implode('-', range('a', 'q')));
    }

    public function testSimilarityAnchorIsAnIndependentIdentityPredicate(): void
    {
        $id = Identity::create();
        $query = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?similarTo=' . $id));
        self::assertSame((string) $id, (string) $query->similarTo);
        self::assertSame(['publication'], $query->kinds());
        self::assertNotSame((new CatalogueQuery())->context(), $query->context());
        foreach (
            [
                'similarTo=',
                'similarTo=invalid',
                'similarTo[]=anything',
                'similarTo=' . $id . '&similarTo=' . $id,
                'similarTo=' . $id . '&kind=publisher',
            ] as $invalid
        ) {
            try {
                CatalogueQueryInput::from(Request::create('/api/v1/catalogue?' . $invalid));
                self::fail('Invalid similarity must refuse, never widen the query.');
            } catch (InvalidArgumentException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
    }

    public function testCalendarSelectionAndWindowHaveIndependentClosedDateAndCursorFields(): void
    {
        $request = Request::create(
            '/api/v1/catalogue/occurrences?q=Calendar&dateFrom=2026-11-01&dateThrough=2026-11-04&windowFrom=2026-10-01&windowUntil=2026-12-01&timezone=Pacific%2FHonolulu&pageSize=2&track[]=A&track[]=B',
        );
        [$selection, $window] = CatalogueQueryInput::occurrences($request);
        self::assertNotNull($selection->dates);
        self::assertSame('2026-11-01', $selection->dates->from);
        self::assertSame('2026-11-04', $selection->dates->through);
        self::assertSame('2026-10-01', $window->dateFrom);
        self::assertSame('2026-12-01', $window->dateUntil);
        self::assertSame('Pacific/Honolulu', $window->timezone);
        self::assertSame(['A', 'B'], $window->filters->tracks);
        self::assertSame(2, $window->pageSize);
        self::assertNull($selection->cursor);
        [$withoutDates] = CatalogueQueryInput::occurrences(
            Request::create(
                '/api/v1/catalogue/occurrences?windowFrom=2026-11-01&windowUntil=2026-12-01&timezone=Pacific%2FHonolulu',
            ),
        );
        self::assertNull($withoutDates->dates, 'Window timezone alone is not an identity date criterion.');
        foreach (
            [
                'q=a&q=b',
                'windowFrom=2026-11-01',
                'cursor=identity-cursor',
                'limit=10',
                'view=month',
                'calendarDate=2026-11-01',
                'q[]=private',
                'track[A]=B',
                'owner=anything',
            ] as $invalid
        ) {
            try {
                CatalogueQueryInput::occurrences(Request::create('/api/v1/catalogue/occurrences?' . $invalid));
                self::fail('Invalid combined query must refuse.');
            } catch (InvalidArgumentException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
    }

    public function testIdentityAndOccurrenceReferencesCannotShadowEachOther(): void
    {
        $category = '12345678-1234-4234-8234-123456789012';
        $place = '12345678-1234-4234-8234-123456789013';
        [$selection, $window] = CatalogueQueryInput::occurrences(
            Request::create(
                '/catalogue/occurrences?q=identity&sort=popular&category=' . $category . '&location=' . $place
                . '&eventCategory[]=' . $place . '&eventLocation[]=' . $category
                . '&eventQuery=Workshop&eventSort=relevance&eventDateMode=starts&dayCounts=1',
            ),
            new OccurrenceQuery('2026-11-01', '2026-11-08'),
        );
        self::assertSame($category, (string) $selection->category);
        self::assertSame($place, (string) $selection->location);
        self::assertSame([$place], $window->filters->categories);
        self::assertSame([$category], $window->filters->locations);
        self::assertSame('identity', $selection->text);
        self::assertSame('popular', $selection->sort);
        self::assertSame('Workshop', $window->text);
        self::assertSame('starts', $window->filters->dateMode);
        self::assertTrue($window->filters->dayCounts);
        self::assertSame('relevance', $window->sort);
    }

    #[DataProvider('invalidPersonalQueries')]
    public function testInvalidPersonalScopeCannotBecomeAnUnscopedQuery(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        CatalogueQueryInput::from(Request::create('/api/v1/catalogue?' . $query));
    }

    public function testPersonalScopesAreDomainCapabilitiesWithoutAClientSelectedAccount(): void
    {
        foreach (['owned', 'subscriptions', 'favorites'] as $scope) {
            $query = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?kind=collection&personal=' . $scope));
            self::assertSame($scope, $query->personal);
            self::assertSame(['publication'], $query->kinds());
        }
        $this->expectException(InvalidArgumentException::class);
        CatalogueQueryInput::from(Request::create('/api/v1/catalogue?personal=owned&account=anything'));
    }

    public function testRandomOrderHasAnExplicitStableSeedWhileNativeFormsCanChooseOne(): void
    {
        $query = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?sort=random&seed=example-seed-0001'));
        self::assertSame('random', $query->sort);
        self::assertSame('example-seed-0001', $query->seed);
        $native = CatalogueQueryInput::from(Request::create('/search?sort=random'), presentation: true);
        self::assertNotNull($native->seed);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $native->seed);
        self::assertSame(
            $native->context(),
            CatalogueQueryInput::from(Request::create('/api/v1/catalogue?sort=random&seed=' . $native->seed))->context(),
        );
        self::assertNull(
            CatalogueQueryInput::from(Request::create('/api/v1/catalogue?sort=popular&seed=example-seed-0001'))->seed,
        );
    }

    public function testDateOrderHasAnIndependentViewerTimezoneWithoutInventingAFilter(): void
    {
        $query = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?sort=date&timezone=Pacific%2FHonolulu'));
        self::assertSame('date', $query->sort);
        self::assertSame('Pacific/Honolulu', $query->timezone);
        self::assertNull($query->dates);
        $native = CatalogueQueryInput::from(
            Request::create('/search?sort=date&dateFrom=&dateThrough=&timezone=Pacific%2FHonolulu'),
            presentation: true,
        );
        self::assertSame($query->context(), $native->context());
        self::assertNotSame(
            $query->context(),
            CatalogueQueryInput::from(Request::create('/api/v1/catalogue?sort=date&timezone=UTC'))->context(),
        );
        $this->expectException(InvalidArgumentException::class);
        CatalogueQueryInput::from(Request::create('/api/v1/catalogue?sort=date&timezone=Invented%2FUnknown'));
    }

    #[DataProvider('invalidQueries')]
    public function testMalformedOrUnsupportedQueriesRefuseBeforeCoreRead(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        CatalogueQueryInput::from(Request::create('/api/v1/catalogue?' . $query));
    }

    public function testScheduleScopeIsANonemptyTypedCanonicalSetIndependentOfInputOrder(): void
    {
        $one = Identity::create();
        $two = Identity::create();
        $left = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?' . http_build_query(['schedules' => $one . ',' . $two . ',' . $one])),
        );
        $right = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?' . http_build_query(['schedules' => $two . ',' . $one])),
        );
        self::assertEquals($left, $right);
        self::assertCount(2, $left->schedules ?? []);
        self::assertSame(['publication'], $left->kinds());
        self::assertNotSame((new CatalogueQuery())->context(), $left->context());
        $this->expectExceptionMessage('catalogue.invalid_schedule_scope');
        new CatalogueQuery(schedules: []);
    }

    public function testCountryPostalCriteriaNormalizeOnlyTheirDeclaredEquivalence(): void
    {
        $left = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?country=gb&postalCode=sw1a%201aa'));
        $right = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?country=GB&postalCode=SW1A1AA'));
        self::assertEquals($left, $right);
        self::assertSame('SW1A1AA', $left->postalCode);
        self::assertSame(['publication'], $left->kinds());
        self::assertNotSame(
            $left->context(),
            CatalogueQueryInput::from(Request::create('/api/v1/catalogue?country=GB'))->context(),
        );
        $native = CatalogueQueryInput::from(Request::create('/search?country=&postalCode='), presentation: true);
        self::assertNull($native->country);
        self::assertNull($native->postalCode);
    }

    public function testDeclaredAttributeRequestKeysNormalizeWithoutAcceptingPathsOrOperators(): void
    {
        $one = ['example.lesson.difficulty' => 'advanced', 'example.lesson.format' => 'guided'];
        $two = array_reverse($one, true);
        $left = CatalogueQueryInput::from(
            Request::create(
                '/api/v1/catalogue?' . http_build_query(
                    ['type' => 'example.lesson', 'attributes' => json_encode($one, JSON_THROW_ON_ERROR)],
                ),
            ),
        );
        $right = CatalogueQueryInput::from(
            Request::create(
                '/api/v1/catalogue?' . http_build_query(
                    ['type' => 'example.lesson', 'attributes' => json_encode($two, JSON_THROW_ON_ERROR)],
                ),
            ),
        );
        self::assertSame($one, $left->attributes);
        self::assertSame($left->context(), $right->context());
        self::assertSame(['publication'], $left->kinds());
        $this->expectExceptionMessage('catalogue.invalid_attributes');
        new CatalogueQuery(attributes: ['example.lesson.difficulty' => 'advanced']);
    }

    public function testReferenceFiltersStayTypedAndBoundToTheResultContext(): void
    {
        $category = Identity::create();
        $location = Identity::create();
        $query = CatalogueQueryInput::from(
            Request::create(
                '/api/v1/catalogue?' . http_build_query(
                    ['category' => (string) $category, 'location' => (string) $location],
                ),
            ),
        );
        self::assertEquals($category, $query->category);
        self::assertEquals($location, $query->location);
        self::assertSame([(string) $category, (string) $location], \array_slice($query->context(), 6, 2));
        self::assertSame(['publication'], $query->kinds());
    }

    public function testDayAndInclusiveRangeUseTheSameTypedFilterWithoutPresentationOptions(): void
    {
        $day = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?date=2026-11-05&timezone=Europe%2FLisbon'));
        $range = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?dateFrom=2026-11-05&dateThrough=2026-11-05&timezone=Europe%2FLisbon'),
        );
        self::assertEquals($day->dates, $range->dates);
        self::assertSame(['publication'], $day->kinds());
        self::assertSame(['2026-11-05', '2026-11-05', 'Europe/Lisbon', 'overlap', null], $day->dates?->context());
        $starts = CatalogueQueryInput::from(
            Request::create('/api/v1/catalogue?dateFrom=2026-11-01&dateThrough=2026-11-05&dateMode=starts'),
        );
        self::assertEquals(new CatalogueDateFilter('2026-11-01', '2026-11-05', mode: 'starts'), $starts->dates);
        self::assertNotSame($day->context(), $starts->context());
        $native = CatalogueQueryInput::from(
            Request::create('/search?dateFrom=2026-11-05&dateThrough=&timezone=UTC'),
            presentation: true,
        );
        self::assertEquals(new CatalogueDateFilter('2026-11-05', '2026-11-05'), $native->dates);
        self::assertNull(
            CatalogueQueryInput::from(
                Request::create('/search?dateFrom=&dateThrough=&timezone=UTC'),
                presentation: true,
            )->dates,
        );
    }

    public function testOpenCriteriaHaveExplicitSemanticsIndependentlyOfTheReferenceForm(): void
    {
        $from = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?dateFrom=2026-11-05'))->dates;
        self::assertEquals(new CatalogueDateFilter('2026-11-05'), $from);
        $before = CatalogueQueryInput::from(Request::create('/api/v1/catalogue?dateBefore=2026-11-05'))->dates;
        self::assertEquals(new CatalogueDateFilter(before: '2026-11-05'), $before);
        self::assertNotNull($from);
        self::assertNotNull($before);
        $ongoing = OccurrenceTime::date('2026-11-01', '2026-11-06');
        self::assertTrue($from->matches($ongoing, $from->boundaryWindow()));
        $starts = new CatalogueDateFilter('2026-11-05', mode: 'starts');
        self::assertFalse($starts->matches($ongoing, $starts->boundaryWindow()));
        self::assertTrue($before->matches($ongoing, $before->boundaryWindow()));
        self::assertFalse(
            $before->matches(OccurrenceTime::date('2026-11-05', '2026-11-06'), $before->boundaryWindow()),
        );
        $last = new CatalogueDateFilter('9999-12-31');
        self::assertTrue($last->matches(OccurrenceTime::date('9999-12-31', null, true), $last->boundaryWindow()));
        self::assertEquals(
            $from,
            CatalogueQueryInput::from(Request::create('/search?dateFrom=2026-11-05'), presentation: true)->dates,
        );
        self::assertEquals(
            new CatalogueDateFilter(timezone: 'Europe/Lisbon', before: '2026-11-05'),
            CatalogueQueryInput::from(
                Request::create('/search?dateBefore=2026-11-05&dateFrom=&dateThrough=&timezone=Europe%2FLisbon'),
                presentation: true,
            )->dates,
        );
        $this->expectExceptionMessage('catalogue.open_criterion_has_no_finite_window');
        $from->window();
    }

    public function testOverlapAndStartComparisonsKeepDateTruthAndExactViewerBoundaries(): void
    {
        $overlap = new CatalogueDateFilter('2026-11-05', '2026-11-05', 'America/New_York');
        $starts = new CatalogueDateFilter('2026-11-05', '2026-11-05', 'America/New_York', 'starts');
        $window = $overlap->window();
        $time = OccurrenceTime::date('2026-11-01', '2026-11-06');
        self::assertTrue($overlap->matches($time, $window));
        self::assertFalse($starts->matches($time, $window));
        self::assertTrue($starts->matches(OccurrenceTime::utc('2026-11-06 04:59:59.999999', null), $window));
        self::assertFalse($starts->matches(OccurrenceTime::utc('2026-11-06 05:00:00', null), $window));
        $skipped = new CatalogueDateFilter('2011-12-30', '2011-12-30', 'Pacific/Apia');
        $gap = $skipped->window();
        self::assertTrue($skipped->matches(OccurrenceTime::date('2011-12-30', '2011-12-31'), $gap));
        self::assertFalse($skipped->matches(OccurrenceTime::utc('2011-12-30 10:00:00', null), $gap));
    }

    public function testCatalogueXmlUsesTheExistingLosslessAuthoredTextCodec(): void
    {
        $title = "Literal <tag> 演者\r\n\u{FFFE}";
        $resource = CataloguePageResource::from(
            new CataloguePage(
                [new CatalogueItem(Identity::create(), 'content', 'calendify.event', $title, '', 'de', '2')],
                1,
                null,
                'de',
            ),
        );
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        $xml = $serializer->serialize($resource, 'xml');
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        self::assertStringContainsString('base64', $xml);
        $normalized = (new AuthoredXmlNormalizer())->normalize($resource, 'xml');
        self::assertSame('', $normalized['items'][0]['summary']);
        self::assertSame(['@xsi:nil' => 'true'], $normalized['nextCursor']);
        self::assertSame(base64_encode($title), $normalized['items'][0]['title']['#']);
    }
}
