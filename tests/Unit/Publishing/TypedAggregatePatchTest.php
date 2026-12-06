<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Publishing\CategoryApiInterface;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Publishing\LocationApiInterface;
use Calendify\Core\Api\Publishing\PeopleApiInterface;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Publishing\Value\Publication\PublishingState;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Module\Accounts\Http\Resource\AccountPatchInput;
use Calendify\Core\Module\Media\Http\Resource\MediaPatchInput;
use Calendify\Core\Module\Media\Http\Resource\MediaTextInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

final class TypedAggregatePatchTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalidCollectionSlugs(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Uppercase'];
        yield 'underscore' => ['under_score'];
        yield 'path traversal' => ['../path'];
        yield 'too long' => [str_repeat('a', 161)];
    }

    public function testEmptyPatchesPreserveOmissionAndTypedCopiesDoNotMutateTheirSource(): void
    {
        foreach (
            [
                EntryPatch::in('en'),
                CollectionPatch::in('de'),
                AccountPatch::empty(),
                MediaPatch::empty(),
            ] as $patch
        ) {
            self::assertSame([], $patch->values());
            self::assertTrue((new ReflectionClass($patch))->getConstructor()?->isPrivate());
        }
        $original = EntryPatch::in('en');
        $value = $original->withTitle('New title')->withSummary('')->withoutBody();
        self::assertSame([], $original->values());
        self::assertSame(['title' => 'New title', 'summary' => '', 'body' => null], $value->values());
        $cleared = $value->withoutSummary();
        self::assertNull($cleared->values()['summary']);
        self::assertSame('', $value->values()['summary']);
    }

    public function testBothAuthoredPatchesKeepMainCollectionOmissionSelectionAndClearDistinct(): void
    {
        $id = Identity::create();
        foreach ([EntryPatch::in('en'), CollectionPatch::in('en')] as $empty) {
            $selected = $empty->withMainCollection($id);
            self::assertSame([], $empty->values());
            self::assertSame(['mainCollection' => $id], $selected->values());
            self::assertSame(['mainCollection' => null], $selected->withoutMainCollection()->values());
            self::assertSame(['mainCollection' => $id], $selected->values());
        }
    }

    public function testCoupledTimeReplacementDiscardsAnEarlierSeriesAndTimezone(): void
    {
        $id = Identity::create();
        $first = FixedTimeDefinition::date('2026-11-20');
        $second = FixedTimeDefinition::date('2026-11-21');
        $original = EntryPatch::in('en')->withFixedTime($first, series: $id, contextTimezone: 'Europe/Berlin');
        $next = $original->withFixedTime($second);
        self::assertSame(['time' => $second], $next->values());
        self::assertNull($next->contextTimezone());
        self::assertSame($id, $original->values()['timeSeries']);
        self::assertSame('Europe/Berlin', $original->contextTimezone());
    }

    public function testLocationAlternativesAndClearNeverRetainAnAmbiguousSecondChoice(): void
    {
        $id = Identity::create();
        $place = new LocationDetails('Invented hall');
        $existing = EntryPatch::in('en')->withExistingLocation($id);
        $inline = $existing->withLocation($place);
        self::assertSame(['location' => $place], $inline->values());
        self::assertSame(['locationId' => $id], $inline->withExistingLocation($id)->values());
        self::assertSame(['location' => null], $existing->withoutLocation()->values());
        self::assertSame(['locationId' => $id], $existing->values());
    }

    public function testOptionalFieldsHaveExplicitClearAndRequiredValuesStayTyped(): void
    {
        $account = AccountPatch::empty()->withDisplayName('Owner')->withBiography('')->withoutWebsite()->withPublicSlug(
            'alice',
        );
        self::assertSame(['displayName' => 'Owner', 'biography' => '', 'website' => null, 'publicSlug' => 'alice'],
            $account->values());
        self::assertSame(['publicSlug' => null], AccountPatch::empty()->withoutPublicSlug()->values());
        self::assertNull(MediaPatch::empty()->withoutText('en')->values()['text']->caption);
        self::assertSame(['slug' => 'new-address', 'propagateVisibility' => true],
            CollectionPatch::in('en')->withSlug('new-address')->withPropagateVisibility(true)->values());
        self::assertFalse((new ReflectionClass(EntryPatch::class))->hasMethod('withSlug'));
        self::assertFalse((new ReflectionClass(CollectionPatch::class))->hasMethod('withFixedTime'));
        self::assertFalse((new ReflectionClass(EntryPatch::class))->hasMethod('withoutTitle'));
    }

    #[DataProvider('invalidCollectionSlugs')]
    public function testCollectionPatchRejectsNoncanonicalAddresses(string $slug): void
    {
        $this->expectExceptionMessage('publication.invalid_patch');
        CollectionPatch::in('en')->withSlug($slug);
    }

    public function testVisibilityAndStateAcceptTheirEnumsOrTheirValues(): void
    {
        foreach ([EntryPatch::in('en'), CollectionPatch::in('en')] as $empty) {
            $fromEnums = $empty->withVisibility(Visibility::Registered)->withState(PublishingState::Archived);
            self::assertSame(['visibility' => 'registered', 'state' => 'archived'], $fromEnums->values());
            self::assertSame($empty->withVisibility('registered')->withState('archived')->values(), $fromEnums->values());
        }
        self::assertSame(
            ['profileVisibility' => 'public'],
            AccountPatch::empty()->withProfileVisibility(Visibility::Public)->values(),
        );
    }

    public function testEachAggregateUpdateRequiresItsOwnTypedValueAndExpectedVersion(): void
    {
        $contracts = [
            EntryApiInterface::class => EntryPatch::class,
            CollectionApiInterface::class => CollectionPatch::class,
            AccountApiInterface::class => AccountPatch::class,
            MediaApiInterface::class => MediaPatch::class,
            CategoryApiInterface::class => CategoryDetails::class,
            LocationApiInterface::class => LocationDetails::class,
            PeopleApiInterface::class => PersonDetails::class,
        ];
        foreach ($contracts as $contract => $patchClass) {
            $method = new ReflectionMethod($contract, 'update');
            self::assertSame(['actor', 'id', 'expectedVersion', 'patch'],
                array_map(static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                    $method->getParameters()));
            self::assertSame($patchClass, (string) $method->getParameters()[3]->getType());
            foreach (
                [
                    'rename',
                    'setText',
                    'setCategories',
                    'setTypeData',
                    'setLocation',
                    'setPeople',
                    'setWebsite',
                    'setContentDetails',
                    'setFixedTime',
                    'setRelativeTime',
                    'setMainCollection',
                    'updateProfile',
                    'updateSettings',
                    'setProfilePublisher',
                ] as $retired
            ) {
                self::assertFalse((new ReflectionClass($contract))->hasMethod($retired), $contract . '::' . $retired);
            }
        }
    }

    public function testRestInputsPreserveOmissionAndTranslateExplicitNullToClear(): void
    {
        $account = new AccountPatchInput();
        self::assertSame([], $account->definition()->values());
        $account->biography = null;
        $account->website = '';
        $account->publicSlug = null;
        self::assertSame(['biography' => null, 'website' => '', 'publicSlug' => null],
            $account
                ->definition()->values());
        $media = new MediaPatchInput();
        self::assertSame([], $media->definition()->values());
        $media->text = new MediaTextInput('de');
        self::assertEquals(MediaPatch::empty()->withoutText('de')->values(), $media->definition()->values());
        $media->text = null;
        self::assertEquals(MediaPatch::empty()->withoutText('de')->values(), $media->definition('de')->values());
    }
}
