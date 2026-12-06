<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class RefreshTokenTest extends TestCase
{
    public function testRoundTripEntropyPurposeAndExplicitSecretDelivery(): void
    {
        $token = RefreshToken::issue();
        self::assertSame(80, \strlen($token->reveal()));
        self::assertSame(32, \strlen($token->digest()));
        self::assertTrue(hash_equals($token->digest(), RefreshToken::parse($token->reveal())->digest()));
        self::assertFalse(hash_equals($token->digest(), ConfirmationToken::parse($token->reveal())->digest()));
        self::assertFalse(hash_equals($token->digest(), RefreshToken::issue()->digest()));
        ob_start();
        var_dump($token);
        $debug = ob_get_clean();
        self::assertIsString($debug);
        self::assertStringNotContainsString(substr($token->reveal(), 37), $debug);
    }

    public function testImplicitSerializationIsRefused(): void
    {
        $this->expectException(LogicException::class);
        serialize(RefreshToken::issue());
    }

    public function testNoncanonicalSecretPaddingIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RefreshToken::parse(Identity::create() . '.' . str_repeat('A', 42) . 'B');
    }

    public function testMachineAndSessionAuthorityCannotBeCombined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuthenticatedAccount(Identity::create(), '1', Identity::create(), Identity::create());
    }
}
