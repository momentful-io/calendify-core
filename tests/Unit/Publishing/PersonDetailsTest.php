<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Shared\Json\PayloadValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PersonDetailsTest extends TestCase
{
    /** @return iterable<string,array{string,?string,?string,array<array-key,mixed>}> */
    public static function invalidDetails(): iterable
    {
        yield 'empty name' => [' ', null, null, []];
        yield 'long Unicode name' => [str_repeat('語', 256), null, null, []];
        yield 'single line name' => ["Name\nOther", null, null, []];
        yield 'long biography' => ['Name', str_repeat('a', 10001), null, []];
        yield 'biography NUL' => ['Name', "private\0data", null, []];
        yield 'invalid UTF8' => ["\xff", null, null, []];
        yield 'unsafe link' => ['Name', null, 'javascript:alert(1)', []];
        yield 'link credentials' => ['Name', null, 'https://invented:secret@example.invalid/', []];
        yield 'invalid locale' => ['Name', null, null, ['bad_locale' => 'Name']];
        yield 'nontext label' => ['Name', null, null, ['en' => 7]];
        yield 'label controls' => ['Name', null, null, ['en' => "Name\nOther"]];
        yield 'too many labels' => [
            'Name',
            null,
            null,
            array_fill_keys(
                array_map(static fn(int $i): string => 'en-' . str_pad((string) $i, 2, '0', \STR_PAD_LEFT),
                    range(1, 33),
                ),
                'Name',
            ),
        ];
    }

    public function testUnicodeOptionalEmptyAndLocalizedLabelsUseTheAcceptedSchema(): void
    {
        $details = new PersonDetails(
            'Invented 演者',
            '',
            'https://example.invalid/author',
            ['fr' => '', 'de' => 'Erfundene Person'],
        );
        self::assertSame(['de' => 'Erfundene Person', 'fr' => ''], $details->labels);
        $schema = (string) file_get_contents(__DIR__ . '/../../../resources/schema/person-details-1.schema.json');
        self::assertSame(
            $details->payload(),
            (new PayloadValidator([$schema]))->validate($details->payload(), 'urn:calendify:payload:person-details:1'),
        );
        $data = json_decode($details->payload(), false, flags: \JSON_THROW_ON_ERROR)->data;
        self::assertSame('', $data->biography);
        self::assertSame('', $data->labels->fr);
        $absent = json_decode((new PersonDetails('Invented'))->payload(), false, flags: \JSON_THROW_ON_ERROR)->data;
        self::assertObjectNotHasProperty('biography', $absent);
        self::assertObjectNotHasProperty('website', $absent);
        self::assertInstanceOf(stdClass::class, $absent->labels);
    }

    /** @param array<array-key,mixed> $labels */
    #[DataProvider('invalidDetails')]
    public function testInvalidAuthoredValuesAreRefused(
        string $name,
        ?string $biography,
        ?string $website,
        array $labels,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        new PersonDetails($name, $biography, $website, $labels);
    }
}
