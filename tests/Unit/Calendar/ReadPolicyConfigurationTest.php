<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class ReadPolicyConfigurationTest extends TestCase
{
    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidConfiguration(): iterable
    {
        yield 'unknown freshness' => [['freshness' => 'periodic']];
        yield 'unknown pagination' => [['pagination' => 'snapshot']];
        yield 'unknown check' => [['checks' => ['permissions']]];
        yield 'derived without source' => [['checks' => ['derived']]];
        yield 'duplicate check' => [['checks' => ['source', 'source']]];
    }

    public function testDefaultsAndExplicitEmptyChecksRemainDistinctWithoutDatabaseAccess(): void
    {
        $defaults = PolicyConfiguration::core()['read_policy'];
        self::assertSame(['freshness' => 'controlled_writes', 'pagination' => 'live_keyset', 'checks' => null],
            $defaults);
        self::assertSame('on_write', PolicyConfiguration::core()['classification_cache']);
        self::assertEquals($defaults, PolicyConfiguration::core(['read_policy' => ['checks' => null]])['read_policy']);
        self::assertSame([], PolicyConfiguration::core(['read_policy' => ['checks' => []]])['read_policy']['checks']);
        $preset = ReadPolicy::fromConfiguration(array_replace($defaults, ['freshness' => 'verify_on_read']));
        self::assertSame(['source', 'derived'], $preset->checks->selected);
        self::assertFalse($preset->checkOverride);
        $override = ReadPolicy::fromConfiguration(
            array_replace($defaults, ['freshness' => 'verify_on_read', 'checks' => []]),
        );
        self::assertSame([], $override->checks->selected);
        self::assertTrue($override->checkOverride);
        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true, 'calendify_read_policy' => $preset],
        );
        self::assertSame($preset, InjectedServices::make(ReadFreshness::class, [$connection])->configuration());
        self::assertFalse(
            $connection->isConnected(),
            'Resolving application configuration opens no database connection.',
        );
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('invalidConfiguration')]
    public function testInvalidPolicyRefusesBeforeAnyDatabaseAccess(array $changes): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $configuration = PolicyConfiguration::core(['read_policy' => $changes]);
        } catch (InvalidConfigurationException $failure) {
            throw new InvalidArgumentException('configuration.invalid_read_policy', previous: $failure);
        }
        ReadPolicy::fromConfiguration($configuration['read_policy']);
    }

    public function testCacheModesAreClosedAndValidatedByTheActualBundleDefinition(): void
    {
        foreach (ClassificationCacheMode::cases() as $mode) {
            self::assertSame(
                $mode->value,
                PolicyConfiguration::core(['classification_cache' => $mode->value])['classification_cache'],
            );
        }
        $this->expectException(InvalidConfigurationException::class);
        PolicyConfiguration::core(['classification_cache' => 'fill_on_read']);
    }
}
