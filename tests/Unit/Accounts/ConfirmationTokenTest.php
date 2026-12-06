<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConfirmationTokenTest extends TestCase
{
    public function testRandomTokensRoundtripAndUsePurposeBoundDigests(): void
    {
        $first = ConfirmationToken::issue();
        $second = ConfirmationToken::issue();
        self::assertNotSame($first->reveal(), $second->reveal());
        self::assertSame($first->digest(), ConfirmationToken::parse($first->reveal())->digest());
        self::assertSame(32, \strlen($first->digest()));
        self::assertNotSame(hash('sha256', $first->reveal(), true), $first->digest());
        self::assertSame(['sensitive' => true], $first->__debugInfo());
        self::assertStringNotContainsString(substr($first->reveal(), 37), json_encode($first, \JSON_THROW_ON_ERROR));
    }

    public function testNonCanonicalTrailingBase64BitsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ConfirmationToken::parse('00000000-0000-4000-8000-000000000001.' . str_repeat('A', 42) . 'B');
    }
}
