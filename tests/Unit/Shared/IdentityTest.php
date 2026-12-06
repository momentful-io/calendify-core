<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdentityTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function invalidText(): iterable
    {
        yield 'uppercase' => ['8AFDE399-E365-50B3-B054-A734EBB356B4'];
        yield 'compact' => ['8afde399e36550b3b054a734ebb356b4'];
        yield 'whitespace' => [' 8afde399-e365-50b3-b054-a734ebb356b4'];
        yield 'trailing newline' => ["8afde399-e365-50b3-b054-a734ebb356b4\n"];
        yield 'wrong size' => ['8afde399-e365-50b3-b054-a734ebb356b'];
    }

    /** @return iterable<string,array{string,bool}> */
    public static function binaryVariants(): iterable
    {
        yield 'nil' => ['00000000-0000-0000-0000-000000000000', true];
        yield 'maximum' => ['ffffffff-ffff-ffff-ffff-ffffffffffff', true];
        yield 'ordinary' => ['8afde399-e365-50b3-b054-a734ebb356b4', true];
        yield 'non-RFC variant' => ['8afde399-e365-50b3-7054-a734ebb356b4', false];
    }

    public function testRfcNetworkByteOrderRoundTrip(): void
    {
        $text = '8afde399-e365-50b3-b054-a734ebb356b4';
        $identity = Identity::fromString($text);
        self::assertSame(hex2bin('8afde399e36550b3b054a734ebb356b4'), $identity->bytes());
        self::assertSame($text, (string) Identity::fromBytes($identity->bytes()));
    }

    public function testDeterministicSourceMatchesIndependentPythonStandardLibraryFixture(): void
    {
        $namespace = Identity::fromString('9b6449db-6934-553f-bc03-f50a238ace8c');
        $identity = Identity::forSource($namespace, ['synthetic-source', 'event', '42']);
        self::assertSame('8afde399-e365-50b3-b054-a734ebb356b4', (string) $identity);
        self::assertNotEquals($identity, Identity::forSource($namespace, ['synthetic-source', 'session', '42']));
        self::assertNotEquals(Identity::forSource($namespace, ['a:b', 'c']),
            Identity::forSource($namespace, ['a', 'b:c']));
    }

    public function testNewIdentitiesAreDistinctVersionSeven(): void
    {
        $first = (string) Identity::create();
        $second = (string) Identity::create();
        self::assertSame('7', $first[14]);
        self::assertNotSame($first, $second);
    }

    #[DataProvider('invalidText')]
    public function testRejectsNoncanonicalText(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Identity::fromString($value);
    }

    #[DataProvider('binaryVariants')]
    public function testBinaryAdmissionRetainsTheSameVariantAndSentinelValidation(string $text, bool $valid): void
    {
        $bytes = hex2bin(str_replace('-', '', $text));
        self::assertIsString($bytes);
        if (!$valid) {
            $this->expectExceptionMessage('identity.invalid');
        }
        self::assertSame($text, (string) Identity::fromBytes($bytes));
    }

    public function testRejectsWrongBinaryWidth(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Identity::fromBytes(str_repeat('x', 15));
    }
}
