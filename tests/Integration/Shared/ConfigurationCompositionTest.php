<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Tests\Fixtures\Shared\HostClockConsumer;
use Calendify\Core\Tests\Fixtures\Shared\PolicyKernel;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Dotenv\Dotenv;

#[Group('local-integration')]
final class ConfigurationCompositionTest extends TestCase
{
    /** @return iterable<string,array{bool,bool}> */
    public static function accountModes(): iterable
    {
        yield 'accounts disabled' => [false, false];
        yield 'account and provider services configured but unrequested' => [true, false];
        yield 'registration identity changes and exports enabled together' => [true, true];
    }

    #[DataProvider('accountModes')]
    public function testNativeCoreBundleReadsTypedEnvironmentPolicyWithoutSqlAccountsOrAnyPrivateEnvironmentValues(
        bool $accountsEnabled,
        bool $interactiveAccountFeatures,
    ): void {
        $root = sys_get_temp_dir() . '/calendify-policy-kernel-' . bin2hex(random_bytes(12));
        mkdir($root . '/project/config/packages', 0700, true);
        file_put_contents(
            $root . '/project/config/packages/calendify_core.yaml',
            "parameters:\n    env(CALENDIFY_SYNTHETIC_FRESHNESS): controlled_writes\n    env(CALENDIFY_SYNTHETIC_CACHE): on_write\n\ncalendify_core:\n    classification_cache: '%env(CALENDIFY_SYNTHETIC_CACHE)%'\n    read_policy:\n        freshness: '%env(CALENDIFY_SYNTHETIC_FRESHNESS)%'\n        pagination: strict_restart\n        checks: null\n",
        );
        $previousFreshness = getenv('CALENDIFY_SYNTHETIC_FRESHNESS');
        $previousCache = getenv('CALENDIFY_SYNTHETIC_CACHE');
        $previousDotenv = [];
        foreach (['CALENDIFY_SYNTHETIC_FRESHNESS', 'CALENDIFY_SYNTHETIC_CACHE', 'SYMFONY_DOTENV_VARS'] as $key) {
            $previousDotenv[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            unset($_ENV[$key], $_SERVER[$key]);
        }
        putenv('CALENDIFY_SYNTHETIC_FRESHNESS');
        putenv('CALENDIFY_SYNTHETIC_CACHE');
        file_put_contents(
            $root . '/project/.env',
            "CALENDIFY_SYNTHETIC_FRESHNESS=verify_on_read\nCALENDIFY_SYNTHETIC_CACHE=rebuild_only\n",
        );
        (new Dotenv())->load($root . '/project/.env');
        $previous = getenv('CALENDIFY_SYNTHETIC_POLICY_RATE');
        putenv('CALENDIFY_SYNTHETIC_POLICY_RATE=17');
        $kernel = new PolicyKernel($root, $accountsEnabled, $interactiveAccountFeatures);
        try {
            $kernel->boot();
            $hostClock = $kernel->getContainer()->get(HostClockConsumer::class);
            self::assertInstanceOf(HostClockConsumer::class, $hostClock);
            self::assertInstanceOf(Clock::class, $hostClock->clock);
            $tester = new CommandTester((new Application($kernel))->find('calendify:configuration'));
            self::assertSame(0, $tester->execute([]));
            $policy = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($accountsEnabled, $policy['accounts']['enabled']);
            self::assertNull($policy['api']);
            self::assertSame('verify_on_read', $policy['read_policy']['freshness']);
            self::assertSame('rebuild_only', $policy['classification_cache']);
            self::assertSame('strict_restart', $policy['read_policy']['pagination']);
            self::assertTrue($policy['read_policy']['external_source_verification']);
            self::assertTrue($policy['read_policy']['derived_state_verification']);
            if ($interactiveAccountFeatures) {
                self::assertTrue($policy['exports']['enabled']);
            } else {
                self::assertSame(['enabled' => false], $policy['exports']);
            }
            self::assertSame(
                [
                    [
                        'key' => 'configured',
                        'provider' => 'calendify.recent',
                        'enabled' => true,
                        'page_size' => 20,
                        'filter_count' => 1,
                    ],
                ],
                $policy['discovery_sections'],
            );
            self::assertSame(['enabled' => true, 'reminder_minutes' => 7, 'system_message_count' => 1],
                $policy['foreground_notifications']);
            self::assertSame(
                $accountsEnabled ? ['configured-google'] : [],
                array_keys($policy['accounts']['social']['providers']),
            );
            self::assertStringNotContainsString('ABSENT_', json_encode($policy, \JSON_THROW_ON_ERROR));
            self::assertSame(['audit_days' => 0, 'backup_days' => 30], $policy['retention']);
            self::assertSame(['max_collections_per_publisher' => 17, 'max_members_per_collection' => 23],
                $policy['quotas']);
            self::assertSame(['collections' => 17, 'publication_members' => 23, 'membership_members' => 23],
                $kernel
                    ->getContainer()->getParameter('synthetic.quota_arguments'));
            self::assertSame(['limit' => 17, 'interval' => '1 minute'], $policy['accounts']['rates']['api-address']);
            self::assertSame(0, $tester->execute(['operation' => 'validate']));
            self::assertDirectoryDoesNotExist($root . '/security');
        } finally {
            $kernel->shutdown();
            putenv(
                false === $previousFreshness ? 'CALENDIFY_SYNTHETIC_FRESHNESS'
                    : 'CALENDIFY_SYNTHETIC_FRESHNESS='
                    . $previousFreshness,
            );
            putenv(
                false === $previousCache ? 'CALENDIFY_SYNTHETIC_CACHE' : 'CALENDIFY_SYNTHETIC_CACHE=' . $previousCache,
            );
            foreach ($previousDotenv as $key => [$environment, $server]) {
                unset($_ENV[$key], $_SERVER[$key]);
                if (null !== $environment) {
                    $_ENV[$key] = $environment;
                }
                if (null !== $server) {
                    $_SERVER[$key] = $server;
                }
            }
            putenv(
                false === $previous ? 'CALENDIFY_SYNTHETIC_POLICY_RATE' : 'CALENDIFY_SYNTHETIC_POLICY_RATE=' . $previous,
            );
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}
