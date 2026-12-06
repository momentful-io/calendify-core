<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CategoryDomainTest extends TestCase
{
    /** @return iterable<string,array{string,string,array<array-key,mixed>}> */
    public static function invalidDetails(): iterable
    {
        yield 'empty key' => ['', 'Label', []];
        yield 'uppercase key' => ['Talks', 'Label', []];
        yield 'overlong key' => [str_repeat('x', 97), 'Label', []];
        yield 'empty default' => ['talk', '  ', []];
        yield 'multiline default' => ['talk', "Two\nlines", []];
        yield 'overlong default' => ['talk', str_repeat('x', 256), []];
        yield 'invalid UTF8' => ['talk', "\xff", []];
        yield 'non locale' => ['talk', 'Label', ['<script>' => 'X']];
        yield 'non string' => ['talk', 'Label', ['de' => 1]];
        yield 'overlong translation' => ['talk', 'Label', ['de' => str_repeat('x', 256)]];
        yield 'too many locales' => [
            'talk',
            'Label',
            array_fill_keys(
                array_map(static fn(int $i): string => 'en-x' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                    range(1, 33),
                ),
                '',
            ),
        ];
    }

    /** @param array<array-key,mixed> $labels */
    #[DataProvider('invalidDetails')]
    public function testInvalidVocabularyCannotReachStorage(string $key, string $label, array $labels): void
    {
        $this->expectExceptionMessage('category.invalid_details');
        new CategoryDetails($key, $label, $labels);
    }

    public function testSelectionIsBoundedCanonicalAndCannotDropDuplicateOrMalformedEntries(): void
    {
        $one = Identity::create();
        $two = Identity::create();
        self::assertEquals(new CategorySelection([$one, $two]), new CategorySelection([$two, $one]));
        self::assertSame([], (new CategorySelection())->entries);
        self::assertCount(
            32,
            (new CategorySelection(array_map(static fn(): Identity => Identity::create(), range(1, 32))))->entries,
        );
        foreach (
            [
                [$one, $one],
                ['invalid'],
                ['key' => $one],
                array_map(static fn(): Identity => Identity::create(), range(1, 33)),
            ] as $invalid
        ) {
            try {
                new CategorySelection($invalid);
                self::fail('A category set cannot silently normalize invalid input.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('category.invalid_selection', $failure->getMessage());
            }
        }
    }

    public function testCollectionCapabilityIsOptionalAndUsesTheExistingOpenActionContract(): void
    {
        $type = new TypeDefinition(
            'example.empty',
            PublicationKind::Collection,
            'urn:example:empty:1',
            'example.create',
            'example.manage',
            'example.publish',
            categoryAction: 'example.categories.edit',
        );
        self::assertSame('example.categories.edit', $type->categoryAction);
        self::assertNull(
            (new TypeDefinition(
                'example.none',
                PublicationKind::Entry,
                'urn:example:none:1',
                'example.create',
                'example.manage',
                'example.publish',
            ))->categoryAction,
        );
        $this->expectExceptionMessage('type.invalid_descriptor');
        new TypeDefinition(
            'example.bad',
            PublicationKind::Collection,
            'urn:example:bad:1',
            'example.create',
            'example.manage',
            'example.publish',
            categoryAction: 'invalid',
        );
    }
}
