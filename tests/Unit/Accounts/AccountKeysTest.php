<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AccountKeysTest extends TestCase
{
    public function testNfkcAndFullCasefoldWithoutAccentInsensitiveEquality(): void
    {
        $keys = new AccountKeys();
        self::assertSame('strasse', $keys->username('Straße'));
        self::assertSame('alice', $keys->username('Ａｌｉｃｅ'));
        self::assertSame($keys->username("Cafe\u{0301}"), $keys->username('Café'));
        self::assertNotSame($keys->username('cafe'), $keys->username('café'));
    }

    public function testEmailUsesNfcLocalCasefoldAndIdnaDomain(): void
    {
        self::assertSame('strasse@xn--bcher-kva.invalid', (new AccountKeys())->email('Straße@BÜCHER.invalid'));
    }

    public function testExpansionIsRejectedWithoutTruncationOrCollisionMerging(): void
    {
        $this->expectExceptionMessage('account.username_unrepresentable');
        (new AccountKeys())->username(str_repeat('ﬃ', 180));
    }

    public function testInvalidEncodingFailsBeforeNormalization(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AccountKeys())->username("broken\xff");
    }
}
