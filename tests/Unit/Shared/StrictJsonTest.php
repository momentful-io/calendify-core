<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Shared\Json\StrictJson;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StrictJsonTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'duplicate' => ['{"owner":1,"owner":2}'];
        yield 'escaped equivalent' => ['{"owner":1,"\\u006fwner":2}'];
        yield 'nested' => ['{"data":[{"x":1,"x":2}]}'];
        yield 'nested overflow' => ['{"data":[1e9999]}'];
        yield 'invalid UTF8' => ["{\"x\":\"\xff\"}"];
        yield 'trailing syntax' => ['{}false'];
    }

    #[DataProvider('invalidDocuments')]
    public function testRejectsAmbiguousOrInvalidDocuments(string $raw): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StrictJson())->decode($raw);
    }

    public function testObjectScopesAndStringEscapesRemainDistinct(): void
    {
        $raw = <<<'JSON'
            {"one":{"key":null},"two":{"key":[]},"a:b":"brace } and \" quote","array":[{"key":1},{"key":2}]}
            JSON;
        self::assertEquals(json_decode($raw, false, 64, \JSON_THROW_ON_ERROR), (new StrictJson())->decode($raw));
    }

    public function testRejectsInitialOversizedDocument(): void
    {
        $this->expectExceptionMessage('json.too_large');
        (new StrictJson(3))->decode('[1,2]');
    }

    public function testValueComparisonIgnoresObjectFormattingButPreservesTypesAndArrayOrder(): void
    {
        $json = new StrictJson();
        self::assertTrue(
            $json->equivalent('{"schema":"x","data":{"b":2,"a":1}}', '{ "data": {"a":1,"b":2}, "schema":"x" }'),
        );
        foreach (
            [
                ['{}', '[]'],
                ['{"v":1}', '{"v":"1"}'],
                ['{"v":false}', '{"v":0}'],
                ['{"v":null}', '{}'],
                ['[1,2]', '[2,1]'],
            ] as [$left, $right]
        ) {
            self::assertFalse($json->equivalent($left, $right));
        }
    }

    public function testRejectsInitialDepthOverflow(): void
    {
        $this->expectExceptionMessage('json.invalid');
        (new StrictJson(maxDepth: 3))->decode('[[[[]]]]');
    }
}
