<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Catalogue;

use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryDefinition;
use Calendify\Core\Integration\Http\DiscoveryQueryInput;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class DiscoverySectionTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalidRequests(): iterable
    {
        foreach (
            [
                'locale=en&locale=de',
                'locale[]=en',
                'locale=../en',
                'limit=0',
                'limit=01',
                'limit=101',
                'limit[]=1',
                'q=private',
                'type=calendify.event',
                'country=GB',
                'provider=recent',
                'filters[category]=anything',
            ] as $query
        ) {
            yield $query => [$query];
        }
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidDefinitions(): iterable
    {
        $valid = ['key' => 'topic', 'provider' => 'recent', 'titles' => ['en' => 'Topic']];
        foreach (
            [
                [],
                $valid + ['query' => 'SELECT *'],
                array_replace($valid, ['key' => '../topic']),
                array_replace($valid, ['titles' => []]),
                array_replace($valid, ['titles' => ['en' => '']]),
                array_replace($valid, ['page_size' => 101]),
                $valid + ['filters' => ['sort' => 'random']],
                $valid + ['filters' => ['cursor' => 'anything']],
                $valid + ['filters' => ['where' => 'anything']],
            ] as $index => $definition
        ) {
            yield (string) $index => [$definition];
        }
    }

    public function testExclusionsUseAClosedIdentityListWithoutReadingOrGrantingThoseResources(): void
    {
        $one = Identity::create();
        $two = Identity::create();
        $query = DiscoveryQueryInput::from(Request::create('/api/v1/discovery/random?exclude=' . $one . ',' . $two));
        self::assertSame([(string) $one, (string) $two], array_map(strval(...), $query['exclude'] ?? []));
        foreach (['exclude=', 'exclude=bad', 'exclude[]=' . $one, 'exclude=' . $one . '&exclude=' . $two] as $invalid) {
            try {
                DiscoveryQueryInput::from(Request::create('/api/v1/discovery/random?' . $invalid));
                self::fail('Malformed identity list must refuse.');
            } catch (InvalidArgumentException $failure) {
                self::assertContains($failure->getMessage(), ['request.invalid', 'identity.invalid']);
            }
        }
    }

    public function testRankingLanguageAndViewerTimezoneAreIndependentOfReturnedTextAndInstallationLanguage(): void
    {
        $query = DiscoveryQueryInput::from(
            Request::create('/api/v1/discovery/new?locale=en&language=de-DE&timezone=Europe%2FBerlin'),
        );
        self::assertSame('en', $query['locale']);
        self::assertSame('de-DE', $query['language'] ?? null);
        self::assertSame('Europe/Berlin', $query['timezone'] ?? null);
        self::assertSame('en', PolicyConfiguration::core()['default_locale']);
        self::assertSame('de', PolicyConfiguration::core(['default_locale' => 'de'])['default_locale']);
        $section = new DiscoverySection('chosen', 'recent', ['en' => 'Chosen'], filters: ['timezone' => 'Europe/Berlin'],
        );
        self::assertSame('Europe/Berlin', $section->query('en')->timezone);
        self::assertSame('Pacific/Honolulu', $section->query('en', timezone: 'Pacific/Honolulu')->timezone);
        foreach (
            [
                'language=',
                'language[]=de',
                'language=de&language=en',
                'timezone=Invented%2FUnknown',
                'timezone[]=UTC',
            ] as $invalid
        ) {
            try {
                DiscoveryQueryInput::from(Request::create('/api/v1/discovery/new?' . $invalid));
                self::fail('Malformed preference must not become a different selection.');
            } catch (InvalidArgumentException $failure) {
                self::assertContains(
                    $failure->getMessage(),
                    ['request.invalid', 'catalogue.invalid_query', 'time.invalid_timezone'],
                );
            }
        }
    }

    public function testDefaultsPreserveOlderOrderAndFixedFilterConfigurationIsCanonical(): void
    {
        $defaults = array_map(DiscoverySection::fromArray(...), DiscoverySection::defaults());
        self::assertSame(['popular', 'new', 'random', 'programmes', 'owned', 'subscriptions', 'favorites'],
            array_column($defaults, 'key'));
        self::assertSame(
            ['Beliebt', 'Neu', 'Zufällig', 'Programme', 'Meine Listen', 'Meine Abonnements', 'Meine Favoriten'],
            array_map(static fn($section): string => $section->label('de-AT'), $defaults),
        );
        self::assertNull(
            $defaults[3]->query('en')->type,
            'The programme provider selects installed personally-startable types through the shared Core scope.',
        );
        self::assertSame('calendify.random', $defaults[2]->providerKey);
        self::assertSame(
            $defaults[0]->fingerprint(),
            (new DiscoverySection('popular', 'calendify.popular', ['en' => 'Popular', 'de' => 'Beliebt'],
            ))->fingerprint(),
        );
        $local = new DiscoverySection('local', 'popular', ['en' => 'Local'], pageSize: 7, filters: [
            'country' => 'GB',
            'postalCode' => 'sw1a 1aa',
        ]);
        $query = $local->query('de', 1, sort: 'popular');
        self::assertSame('popular', $query->sort);
        self::assertSame(1, $query->pageSize);
        self::assertSame('SW1A1AA', $query->postalCode);
        self::assertSame('GB', $query->country?->value);
        self::assertNotSame(
            $local->fingerprint(),
            (new DiscoverySection('local', 'popular', ['en' => 'Changed'], pageSize: 7, filters: [
                'country' => 'GB',
                'postalCode' => 'SW1A1AA',
            ]))->fingerprint(),
        );
        self::assertSame('Seulement', (new DiscoverySection('topic', 'recent', ['fr' => 'Seulement']))->label('de'));
    }

    public function testSectionRequestsCannotOverrideSelectionOrRank(): void
    {
        $query = DiscoveryQueryInput::from(
            Request::create('/api/v1/discovery/random?locale=de&limit=1&seed=example-seed-0001'),
        );
        self::assertSame(['locale' => 'de', 'pageSize' => 1, 'cursor' => null, 'seed' => 'example-seed-0001'], $query);
        $this->expectException(InvalidArgumentException::class);
        DiscoveryQueryInput::from(Request::create('/api/v1/discovery/random?locale=de&sort=newest'));
    }

    public function testNumberedDiscoveryInputIsAnAlternativeToCursorWithoutChangingSectionScope(): void
    {
        $query = DiscoveryQueryInput::from(Request::create('/api/v1/discovery/new?page=4'));
        self::assertSame(4, $query['page'] ?? null);
        foreach (['page=0', 'page=1000001', 'page[]=2', 'page=2&cursor=opaque', 'page=-1', 'page=1.5'] as $input) {
            try {
                DiscoveryQueryInput::from(Request::create('/api/v1/discovery/new?' . $input));
                self::fail('Invalid or mixed pagination must be refused before reading a section.');
            } catch (InvalidArgumentException $failure) {
                self::assertContains($failure->getMessage(), ['catalogue.invalid_page', 'request.invalid']);
            }
        }
    }

    public function testSymfonyConfigurationKeepsExplicitEmptySubsetAndCategoryGroups(): void
    {
        $new = ['key' => 'new', 'provider' => 'recent', 'titles' => ['en' => 'Newest']];
        $popular = ['key' => 'popular', 'provider' => 'popular', 'titles' => ['en' => 'Popular']];
        $category = [
            'key' => 'learning',
            'provider' => 'recent',
            'titles' => ['en' => 'Learning'],
            'filters' => ['category' => '00000000-0000-4000-8000-000000000042'],
        ];
        foreach ([[], [$new, $popular], [$category]] as $sections) {
            $config = PolicyConfiguration::core(['discovery_sections' => $sections]);
            self::assertSame($sections, $config['discovery_sections']);
        }
        $topic = DiscoverySection::fromArray($category);
        self::assertSame('collection', $topic->query('en')->kind);
        self::assertSame($category['filters']['category'], (string) $topic->query('en')->category);
        self::assertSame(DiscoverySection::defaults(), PolicyConfiguration::core()['discovery_sections']);
    }

    public function testIncompatibleDiscoveryDescriptorCannotBeRegistered(): void
    {
        $this->expectExceptionMessage('discovery.incompatible_descriptor');
        new DiscoveryDefinition('example.rank', contractVersion: '0.2');
    }

    public function testDiscoveryDescriptorRequiresANamespacedStableKey(): void
    {
        $this->expectExceptionMessage('discovery.invalid_descriptor');
        new DiscoveryDefinition('anything');
    }

    public function testProviderPersonalScopeCannotNameAnUnknownOwnState(): void
    {
        $this->expectExceptionMessage('discovery.invalid_descriptor');
        new DiscoveryDefinition('example.rank', personal: 'other');
    }

    #[DataProvider('invalidRequests')]
    public function testClosedDiscoveryInputRejectsAmbiguousOrOutOfScopeRequests(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        DiscoveryQueryInput::from(Request::create('/api/v1/discovery/new?' . $query));
    }

    /** @param array<string,mixed> $definition */
    #[DataProvider('invalidDefinitions')]
    public function testMalformedSectionConfigurationCannotBecomeAQuery(array $definition): void
    {
        $this->expectException(InvalidArgumentException::class);
        DiscoverySection::fromArray($definition);
    }
}
