<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientSecretTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        $base = '00000000-0000-4000-8000-000000000000.';
        yield 'empty' => [''];
        yield 'oversized' => [str_repeat('x', 5000)];
        yield 'truncated' => [$base . str_repeat('A', 42)];
        yield 'padding alias' => [$base . str_repeat('A', 42) . 'B'];
        yield 'explicit padding' => [$base . str_repeat('A', 43) . '='];
        yield 'uppercase selector' => ['AAAAAAAA-0000-4000-8000-000000000000.' . str_repeat('A', 43)];
        yield 'newline' => [$base . str_repeat('A', 43) . "\n"];
        yield 'second separator' => [$base . str_repeat('A', 43) . '.more'];
    }

    public function testWireRoundTripUsesARandomSelectorAndFullSecretWithSeparateHashDomain(): void
    {
        $secret = ClientSecret::issue();
        $wire = $secret->reveal();
        self::assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.[A-Za-z0-9_-]{43}\z/',
            $wire,
        );
        self::assertSame(32, \strlen((string) base64_decode(strtr(substr($wire, 37), '-_', '+/') . '=', true)));
        self::assertSame($secret->digest(), ClientSecret::parse($wire)->digest());
        self::assertNotSame($secret->digest(), ConfirmationToken::parse($wire)->digest());
        self::assertNotSame($wire, ClientSecret::issue()->reveal());
    }

    public function testOrdinaryDebugAndJsonOutputDoNotExposeTheSecretAndSerializationIsRefused(): void
    {
        $secret = ClientSecret::issue();
        ob_start();
        var_dump($secret);
        $debug = (string) ob_get_clean();
        self::assertStringNotContainsString(substr($secret->reveal(), 37), $debug);
        self::assertStringNotContainsString(substr($secret->reveal(), 37), (string) json_encode($secret));
        $this->expectException(LogicException::class);
        serialize($secret);
    }

    #[DataProvider('malformed')]
    public function testMalformedAndNoncanonicalSecretsAreRejected(string $wire): void
    {
        $this->expectException(InvalidArgumentException::class);
        ClientSecret::parse($wire);
    }
}
