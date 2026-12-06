<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Patch;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/** Consumer-visible operation inputs must admit only the fields that each aggregate accepts. */
final class PatchMetadataContractTest extends TestCase
{
    /** @return iterable<string,array{class-string,string,string}> */
    public static function foreignFields(): iterable
    {
        foreach (['json', 'xml'] as $format) {
            foreach (['slug', 'propagateVisibility'] as $field) {
                yield 'entry ' . $field . ' ' . $format => [EntryResource::class, $field, $format];
            }
            foreach (
                [
                    'time',
                    'timeSeries',
                    'location',
                    'locationId',
                    'people',
                    'website',
                    'details',
                    'relations',
                ] as $field
            ) {
                yield 'collection ' . $field . ' ' . $format => [CollectionResource::class, $field, $format];
            }
        }
    }

    /** @param class-string $resource */
    #[DataProvider('foreignFields')]
    public function testOperationMetadataRejectsTheOtherResourceFields(
        string $resource,
        string $field,
        string $format,
    ): void {
        $metadata = (new ReflectionClass($resource))->getAttributes(ApiResource::class)[0]->newInstance();
        $patches = array_values(
            array_filter(
                iterator_to_array($metadata->getOperations() ?? []),
                static fn($operation): bool => $operation instanceof Patch,
            ),
        );
        self::assertCount(1, $patches);
        $type = $patches[0]->getInput();
        self::assertSame(
            EntryResource::class === $resource ? EntryPatchInput::class : CollectionPatchInput::class,
            $type,
        );
        self::assertFalse((new ReflectionClass($type))->hasProperty($field));
        $serializer = new Serializer(
            [
                new AuthoredXmlNormalizer(),
                new ObjectNormalizer(
                    new ClassMetadataFactory(new AttributeLoader()),
                    propertyTypeExtractor: new ReflectionExtractor(),
                ),
            ], [new JsonEncoder(), new XmlEncoder()],
        );
        $body = 'json' === $format
            ? json_encode([$field => null], \JSON_THROW_ON_ERROR)
            : '<request xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><' . $field
            . ' xsi:nil="true"/></request>';
        $this->expectException(ExtraAttributesException::class);
        $serializer->deserialize($body, $type, $format, ['allow_extra_attributes' => false]);
    }
}
