<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\SessionResource;
use Calendify\Core\Module\Publishing\Http\Resource\PeopleInput;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class PeopleInputTest extends TestCase
{
    /** @return iterable<string,array{array<array-key,mixed>}> */
    public static function closedEntries(): iterable
    {
        $id = '00000000-0000-4000-8000-000000000001';
        yield 'owner selector' => [['personId' => $id, 'owner' => $id]];
        yield 'publication selector' => [['personId' => $id, 'publication' => $id]];
        yield 'explicit null role' => [['personId' => $id, 'role' => null]];
        yield 'array reference' => [['personId' => [$id]]];
    }

    /** @return iterable<string,array{string,int}> */
    public static function xmlLists(): iterable
    {
        $one = '<entries><personId>00000000-0000-4000-8000-000000000001</personId><role>speaker</role></entries>';
        $two = '<entries><personId>00000000-0000-4000-8000-000000000002</personId><role>example.host</role></entries>';
        yield 'empty' => ['<request><entries/></request>', 0];
        yield 'single' => ['<request>' . $one . '</request>', 1];
        yield 'multiple' => ['<request>' . $one . $two . '</request>', 2];
    }

    public function testClosedReferencesRetainOrderAndDefaultRoleWithoutSelectingAuthority(): void
    {
        $first = Identity::create();
        $second = Identity::create();
        $selection = (new PeopleInput(
            [['personId' => (string) $second, 'role' => 'example.host'], ['personId' => (string) $first]],
        ))->selection();
        self::assertEquals([$second, $first], array_column($selection->entries, 'person'));
        self::assertSame(['example.host', 'speaker'], array_column($selection->entries, 'role'));
    }

    /** @param array<array-key,mixed> $entry */
    #[DataProvider('closedEntries')]
    public function testEntryCannotInjectAuthorityOrTurnAnExplicitNullIntoADefault(array $entry): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PeopleInput([$entry]))->selection();
    }

    #[DataProvider('xmlLists')]
    public function testXmlEmptySingleAndMultipleEntriesUseOneClosedListShape(string $xml, int $expected): void
    {
        $serializer = new Serializer(
            [new AuthoredXmlNormalizer(), new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())],
            [new XmlEncoder()],
        );
        $input = $serializer->deserialize($xml, PeopleInput::class, 'xml');
        self::assertInstanceOf(PeopleInput::class, $input);
        self::assertCount($expected, $input->selection()->entries);
        self::assertFalse((new AuthoredXmlNormalizer())->supportsDenormalization([], SessionResource::class, 'xml'));
    }
}
