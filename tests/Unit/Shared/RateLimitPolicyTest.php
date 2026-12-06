<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Shared\Security\RateLimitPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RateLimitPolicyTest extends TestCase
{
    /** @return iterable<string,array{array<array-key,mixed>}> */
    public static function invalidOverrides(): iterable
    {
        yield 'unknown bucket' => [['api-adress' => 3]];
        yield 'zero' => [['api-address' => 0]];
        yield 'negative' => [['api-address' => -1]];
        yield 'unbounded' => [['api-address' => 10000001]];
        yield 'numeric text' => [['api-address' => '3']];
        yield 'fraction' => [['api-address' => 3.5]];
        yield 'boolean' => [['api-address' => true]];
        yield 'numeric name' => [[3 => 20]];
    }

    public function testExistingWindowsDefaultsAndIndependentOverridesRemainPublicPolicy(): void
    {
        $policy = new RateLimitPolicy(['api-address' => 17, 'login-account' => 2]);
        self::assertSame(['limit' => 17, 'interval' => '1 minute'], $policy->entry('api-address'));
        self::assertSame(['limit' => 2, 'interval' => '15 minutes'], $policy->entry('login-account'));
        self::assertSame(['limit' => 30, 'interval' => '15 minutes'], $policy->entry('login-address'));
        self::assertSame(['limit' => 1000, 'interval' => '1 day'], $policy->entry('registration-global'));
        self::assertSame(['limit' => 3, 'interval' => '1 hour'], $policy->entry('reset-target'));
        self::assertSame(['limit' => 5, 'interval' => '15 minutes'], $policy->entry('sensitive-owner'));
        self::assertCount(21, $policy->entries());
        self::assertSame(['limit' => 300, 'interval' => '1 minute'], (new RateLimitPolicy())->entry('api-address'));
    }

    /** @param array<array-key,mixed> $overrides */
    #[DataProvider('invalidOverrides')]
    public function testInvalidPolicyIsRejectedBeforeAnyStateIsOpened(array $overrides): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('security.invalid_limit');
        new RateLimitPolicy($overrides);
    }

    public function testUnknownConsumerBucketCannotAcquireAnUnconfiguredDefault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('security.invalid_limit');
        (new RateLimitPolicy())->entry('unknown-purpose');
    }
}
