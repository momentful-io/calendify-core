<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Shared\Persistence\Connection\CompactReadRow;
use PHPUnit\Framework\TestCase;

final class CompactReadRowTest extends TestCase
{
    public function testEveryColumnLayoutValueTypeAndDependencyRemainsBound(): void
    {
        $guard = new CompactReadRow();
        $row = [
            'id' => '123',
            'uuid' => "\x00\xff",
            'date' => null,
            'parameters' => '{"schema":"urn:example:1","data":{}}',
        ];
        $deps = [str_repeat("\x00", 32), 'time-data/1'];
        $before = $guard->hash($row, $deps);
        self::assertSame($before, $guard->hash($row, $deps));
        foreach (
            [
                'id' => '124',
                'uuid' => "\x00\xfe",
                'date' => '',
                'parameters' => '{"data":{},"schema":"urn:example:1"}',
            ] as $key => $value
        ) {
            self::assertNotSame($before, $guard->hash(array_replace($row, [$key => $value]), $deps));
        }
        self::assertNotSame($before, $guard->hash(['identifier' => '123'] + array_slice($row, 1), $deps));
        self::assertNotSame($before, $guard->hash(array_reverse($row, true), $deps));
        self::assertNotSame($before, $guard->hash(array_replace($row, ['id' => 123]), $deps));
        self::assertNotSame($before, $guard->hash($row + ['new-column' => null], $deps));
        self::assertNotSame($before, $guard->hash($row, [str_repeat("\x00", 32), 'time-data/2']));
        self::assertNotSame($before, $guard->hash($row, ['time-data/1', str_repeat("\x00", 32)]));
    }

    public function testLengthAndTypeFramingPreventAmbiguousConcatenation(): void
    {
        $guard = new CompactReadRow();
        $hashes = [];
        foreach (
            [
                ['ab', 'c'],
                ['a', 'bc'],
                [null, ''],
                ['', null],
                [false, ''],
                ['', false],
                [0, '0'],
                ['0', 0],
                [1.0, '1'],
                ['1', 1.0],
            ] as $values
        ) {
            $hashes[] = $guard->hash(['a' => $values[0], 'b' => $values[1]], []);
        }
        self::assertCount(10, array_unique($hashes));
    }

    public function testUnexpectedNonScalarStateIsExplicitlyRefused(): void
    {
        $this->expectExceptionMessage('reader.non_scalar_row');
        (new CompactReadRow())->hash(['value' => ['invented']], []);
    }
}
