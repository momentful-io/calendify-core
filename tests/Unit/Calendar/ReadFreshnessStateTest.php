<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadFreshnessStateTest extends TestCase
{
    /** @return iterable<string, array{int, int}> */
    public static function lengths(): iterable
    {
        yield 'short epoch' => [15, 32];
        yield 'long epoch' => [17, 32];
        yield 'short key' => [16, 31];
        yield 'long key' => [16, 33];
    }

    public function testSealBindsTheCompleteHeaderAndBodyWithoutExposingAKey(): void
    {
        $key = str_repeat('k', 32);
        $state = new ReadFreshnessState(FreshnessPolicy::ControlledWrites, str_repeat('e', 16), $key);
        self::assertSame(hash_hmac('sha256', "header\0payload", $key, true), $state->seal("header\0", 'payload'));
        self::assertNotSame($state->seal('header', 'payload'), $state->seal('header', 'different'));
    }

    #[DataProvider('lengths')]
    public function testInvalidStateIsExplicitlyUnavailable(int $epoch, int $key): void
    {
        $this->expectExceptionMessage('installation.read_freshness_unavailable');
        new ReadFreshnessState(FreshnessPolicy::ControlledWrites, str_repeat('e', $epoch), str_repeat('k', $key));
    }
}
