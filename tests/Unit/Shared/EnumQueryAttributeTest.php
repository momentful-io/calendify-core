<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Extension\Contract\Type\EnumQueryAttribute;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EnumQueryAttributeTest extends TestCase
{
    public function testOwnedEnumUsesExactValuesAndCanonicalDeclarationOrder(): void
    {
        $first = new EnumQueryAttribute('example.lesson.difficulty', 'difficulty', ['beginner', 'advanced', 'beginner'],
        );
        $second = new EnumQueryAttribute('example.lesson.difficulty', 'difficulty', ['advanced', 'beginner']);
        self::assertSame($first->context(), $second->context());
        self::assertTrue($first->accepts('advanced'));
        self::assertFalse($first->accepts('Advanced'));
        self::assertFalse($first->accepts(''));
        self::assertFalse($first->accepts('expert'));
    }

    public function testDescriptorsCannotSupplySqlJsonPathsNullsOrUnboundedEnums(): void
    {
        foreach (
            [
                ['key' => 'example.lesson.difficulty', 'property' => '$.data.difficulty'],
                ['key' => 'example.lesson.difficulty', 'property' => "difficulty' OR 1=1"],
                ['key' => 'wrong/key'],
                ['values' => []],
                ['values' => [null]],
                ['values' => ['']],
                ['values' => ['a' => 'advanced']],
                ['values' => [str_repeat('x', 65)]],
                ['values' => array_fill(0, 65, 'beginner')],
            ] as $invalid
        ) {
            try {
                new EnumQueryAttribute(
                    ...
                    array_replace(
                        ['key' => 'example.lesson.difficulty', 'property' => 'difficulty', 'values' => ['beginner']],
                        $invalid,
                    ),
                );
                self::fail('A malformed query declaration cannot become an executable predicate.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('type.invalid_query_attribute', $failure->getMessage());
            }
        }
    }
}
