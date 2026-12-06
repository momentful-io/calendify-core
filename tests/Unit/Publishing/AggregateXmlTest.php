<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Module\Publishing\Http\Resource\AuthoredPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\EntryPatchInput;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class AggregateXmlTest extends TestCase
{
    public function testSparseXmlPreservesOmissionNullEmptyListsAndBooleanFalse(): void
    {
        $input = $this->decode(
            '<request xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><summary xsi:nil="true"/><categories/><mainCollection xsi:nil="true"/><propagateVisibility>false</propagateVisibility></request>',
        );
        self::assertSame(
            ['summary' => null, 'categories' => [], 'mainCollection' => null, 'propagateVisibility' => false],
            get_object_vars($input),
        );
        self::assertFalse(isset($input->title));
    }

    /** @template T of AuthoredPatchInput
     * @param class-string<T> $type
     *
     * @return T
     */
    private function decode(string $xml, string $type = CollectionPatchInput::class): AuthoredPatchInput
    {
        $serializer = new Serializer(
            [new AuthoredXmlNormalizer(), new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())],
            [new XmlEncoder()],
        );
        $input = $serializer->deserialize($xml, $type, 'xml');
        self::assertInstanceOf($type, $input);

        return $input;
    }

    public function testSparseXmlSingletonReferencesUseTheSameClosedListsAsJson(): void
    {
        $id = '00000000-0000-4000-8000-000000000001';
        $input = $this->decode(
            '<request><categories>' . $id . '</categories><people><personId>' . $id
            . '</personId><role>speaker</role></people><relations><follow-up>' . $id
            . '</follow-up><substitute/></relations></request>',
            EntryPatchInput::class,
        );
        self::assertSame([$id], $input->categories);
        self::assertSame([['personId' => $id, 'role' => 'speaker']], $input->people);
        self::assertSame(['follow-up' => [$id], 'substitute' => []], $input->relations);
        self::assertCount(1, EntryPatchInput::relationsDefinition($input->relations)->targets['follow-up']);
    }
}
