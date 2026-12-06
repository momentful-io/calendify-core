<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationDeletionInput;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class PublicationDeletionWireTest extends TestCase
{
    /** @return iterable<string,array{int}> */
    public static function xmlSizes(): iterable
    {
        yield 'single' => [1];
        yield 'multiple' => [2];
    }

    /** @return iterable<string,array{array<array-key,mixed>}> */
    public static function malformedEntries(): iterable
    {
        $id = '01234567-89ab-4cde-8fab-0123456789ab';
        $entry = ['id' => $id, 'version' => '1'];
        yield 'empty targets' => [[]];
        yield 'map in place of list' => [['id' => $id, 'version' => '1']];
        yield 'missing version' => [[['id' => $id]]];
        yield 'numeric version' => [[['id' => $id, 'version' => 1]]];
        yield 'unknown permission field' => [[['id' => $id, 'version' => '1', 'permission' => 'publication.delete']]];
        yield 'duplicate identity' => [[$entry, $entry]];
        yield 'too many targets' => [array_fill(0, 1001, $entry)];
    }

    #[DataProvider('xmlSizes')]
    public function testXmlSingleAndMultipleReferencesPreserveExactVersionStrings(int $size): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        $xml = '<request>';
        $expected = [];
        for ($index = 0; $index < $size; ++$index) {
            $id = (string) Identity::create();
            $expected[$id] = '18446744073709551615';
            $xml .= '<targets><id>' . $id . '</id><version>18446744073709551615</version></targets>';
        }
        $xml .= '</request>';
        $input = $serializer->deserialize($xml, PublicationDeletionInput::class, 'xml');
        self::assertInstanceOf(PublicationDeletionInput::class, $input);
        ksort($expected);
        self::assertSame($expected, $input->versions());
        self::assertSame(['targets'], array_keys(get_object_vars($input)));
    }

    /** @param array<array-key,mixed> $targets */
    #[DataProvider('malformedEntries')]
    public function testClosedReferencesRejectMalformedOrDuplicateEntries(array $targets): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DeletionPlan((new PublicationDeletionInput($targets))->versions());
    }
}
