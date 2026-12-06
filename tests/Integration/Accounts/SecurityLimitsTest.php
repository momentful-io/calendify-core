<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Shared\Security\LimiterStorage;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\RateLimiter\RateLimiterFactory;

#[Group('local-integration')]
final class SecurityLimitsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function overlappingDirectories(): iterable
    {
        yield 'same project' => ['/project', '/project'];
        yield 'below project' => ['/project/security', '/project'];
        yield 'below cache' => ['/cache/counters', '/cache'];
        yield 'below logs' => ['/logs/counters', '/logs'];
        yield 'contains cache' => ['/security', '/security/cache'];
    }

    /** @return iterable<string, array{string}> */
    public static function ambiguousDirectories(): iterable
    {
        yield 'parent segment' => ['/inside/../security'];
        yield 'current segment' => ['/./security'];
        yield 'double slash' => ['//security'];
        yield 'NUL' => ["/security\0private"];
    }

    public function testStorageSurvivesNewServiceAndContentCacheClear(): void
    {
        $root = $this->directory();
        $key = str_repeat('synthetic-key', 4);
        $address = new ClientAddress('192.0.2.10');
        $first = new SecurityLimits($root . '/durable', $key, ['login-account' => 2]);
        $first->login($address, 'account:invented');
        $first->login($address, 'account:invented');
        $cache = new FilesystemAdapter('content', 0, $root . '/disposable');
        $cache->get('invented', static fn(): string => 'content');
        $cache->clear();
        $this->expectException(LimitExceeded::class);
        (new SecurityLimits($root . '/durable', $key, ['login-account' => 2]))->login($address, 'account:invented');
    }

    private function directory(): string
    {
        return sys_get_temp_dir() . '/calendify-security-unit-' . bin2hex(random_bytes(12));
    }

    public function testRealProcessesShareLockedLimiterState(): void
    {
        $directory = $this->directory();
        $key = str_repeat('synthetic-key', 4);
        new SecurityLimits($directory, $key);
        $work = static function () use ($directory, $key): string {
            try {
                (new SecurityLimits($directory, $key, ['login-account' => 3]))->login(
                    new ClientAddress('192.0.2.11'),
                    'account:parallel',
                );

                return 'allowed';
            } catch (LimitExceeded) {
                return 'limited';
            }
        };
        $results = array_count_values(ParallelWorkers::run(array_fill(0, 8, $work)));
        self::assertSame(3, $results['allowed']);
        self::assertSame(5, $results['limited']);
    }

    public function testMappedIpv4CannotGetAnotherAddressBucket(): void
    {
        $key = str_repeat('synthetic-key', 4);
        self::assertSame(
            (new ClientAddress('192.0.2.12'))->digest($key),
            (new ClientAddress('::ffff:192.0.2.12'))->digest($key),
        );
    }

    public function testResetDoesNotResetTheIpLimit(): void
    {
        $limits = new SecurityLimits(
            $this->directory(),
            str_repeat('synthetic-key', 4),
            ['login-account' => 1, 'login-address' => 2],
        );
        $address = new ClientAddress('192.0.2.13');
        $limits->login($address, 'account:invented');
        $limits->loginSucceeded('account:invented');
        $limits->login($address, 'account:invented');
        $limits->loginSucceeded('account:invented');
        $this->expectException(LimitExceeded::class);
        $limits->login($address, 'account:invented');
    }

    public function testCounterWriteFailureCannotAuthorizeAnAttempt(): void
    {
        $pool = new class extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $limiter = (new RateLimiterFactory(
            ['id' => 'invented', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '1 minute'],
            new LimiterStorage($pool),
        ))->create('synthetic');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('security.state_write_failed');
        $limiter->consume();
    }

    #[DataProvider('overlappingDirectories')]
    public function testExcludedDeploymentTreesRejectBeforeCreatingSecurityState(
        string $requested,
        string $excluded,
    ): void {
        $base = $this->directory();
        mkdir($base, 0700);
        try {
            new SecurityLimits($base . $requested, str_repeat('synthetic-key', 4), [], [$base . $excluded]);
            self::fail('Security state must stay outside deployment/cache/log trees.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('security.storage_not_separate', $failure->getMessage());
        }
        self::assertDirectoryDoesNotExist($base . $requested);
    }

    public function testSeparateSiblingPrefixIsAllowedAndCountersRemainDurable(): void
    {
        $base = $this->directory();
        $address = new ClientAddress('192.0.2.91');
        $key = str_repeat('synthetic-key', 4);
        $first = new SecurityLimits($base . '/security-other/', $key, ['api-address' => 1], [$base . '/security']);
        $first->api($address);
        $this->expectException(LimitExceeded::class);
        (new SecurityLimits($base . '/security-other', $key, ['api-address' => 1], [$base . '/security']))->api(
            $address,
        );
    }

    public function testAliasAncestorCannotCreateSecurityFilesInsideDeployment(): void
    {
        $base = $this->directory();
        mkdir($base . '/project', 0700, true);
        symlink($base . '/project', $base . '/alias');
        try {
            new SecurityLimits($base . '/alias/security', str_repeat('synthetic-key', 4), [], [$base . '/project']);
            self::fail('A storage alias must not bypass canonical separation.');
        } catch (RuntimeException $failure) {
            self::assertSame('security.storage_not_private', $failure->getMessage());
        }
        self::assertDirectoryDoesNotExist($base . '/project/security');
    }

    public function testExcludedAliasStillProtectsItsCanonicalDeploymentTree(): void
    {
        $base = $this->directory();
        mkdir($base . '/project', 0700, true);
        symlink($base . '/project', $base . '/deployment');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('security.storage_not_separate');
        new SecurityLimits($base . '/project/security', str_repeat('synthetic-key', 4), [], [$base . '/deployment']);
    }

    #[DataProvider('ambiguousDirectories')]
    public function testAmbiguousStoragePathsFailBeforeFilesystemCreation(string $tail): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('security.invalid_storage_configuration');
        new SecurityLimits($this->directory() . $tail, str_repeat('synthetic-key', 4));
    }
}
