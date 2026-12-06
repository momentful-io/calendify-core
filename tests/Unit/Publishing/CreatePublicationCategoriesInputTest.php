<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Module\Publishing\Http\Resource\CategoriesInput;
use Calendify\Core\Module\Publishing\Http\Resource\CreatePublicationInput;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class CreatePublicationCategoriesInputTest extends TestCase
{
    /** @return iterable<string,array{string,string,?int}> */
    public static function inputs(): iterable
    {
        $id = '00000000-0000-4000-8000-000000000001';
        $base = [
            'publisher' => $id,
            'type' => 'calendify.event',
            'locale' => 'en',
            'title' => 'Initial categories',
            'slug' => 'initial-categories',
            'payload' => ['schema' => 'urn:calendify:payload:content-event:1', 'data' => new stdClass()],
        ];
        yield 'json missing' => ['json', json_encode($base, \JSON_THROW_ON_ERROR), null];
        yield 'json null' => ['json', json_encode($base + ['categories' => null], \JSON_THROW_ON_ERROR), null];
        yield 'json empty' => [
            'json',
            json_encode($base + ['categories' => ['entries' => []]], \JSON_THROW_ON_ERROR),
            0,
        ];
        yield 'json one' => [
            'json',
            json_encode($base + ['categories' => ['entries' => [$id]]], \JSON_THROW_ON_ERROR),
            1,
        ];
        $xml = '<request xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><publisher>' . $id
            . '</publisher><type>calendify.event</type><locale>en</locale><title>Initial categories</title><slug>initial-categories</slug><payload>{"schema":"urn:calendify:payload:content-event:1","data":{}}</payload>';
        yield 'xml missing' => ['xml', $xml . '</request>', null];
        yield 'xml null' => ['xml', $xml . '<categories xsi:nil="true"/></request>', null];
        yield 'xml empty' => ['xml', $xml . '<categories><entries/></categories></request>', 0];
        yield 'xml one' => ['xml', $xml . '<categories><entries>' . $id . '</entries></categories></request>', 1];
        yield 'xml multiple' => [
            'xml',
            $xml . '<categories><entries>' . $id
            . '</entries><entries>00000000-0000-4000-8000-000000000002</entries></categories></request>',
            2,
        ];
    }

    #[DataProvider('inputs')]
    public function testNestedInitialCategoriesAreTypedWithoutChangingMissingNullOrOpaquePayload(
        string $format,
        string $body,
        ?int $count,
    ): void {
        $serializer = new Serializer(
            [new AuthoredXmlNormalizer(), new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())],
            [new XmlEncoder(), new JsonEncoder()],
        );
        $input = $serializer->deserialize($body, CreatePublicationInput::class, $format);
        self::assertInstanceOf(CreatePublicationInput::class, $input);
        self::assertSame('Initial categories', $input->title);
        if (null === $count) {
            self::assertNull($input->categories);
        } else {
            self::assertInstanceOf(CategoriesInput::class, $input->categories);
            self::assertCount($count, $input->categories->selection()->entries);
        }
        if ('xml' === $format) {
            self::assertSame('{"schema":"urn:calendify:payload:content-event:1","data":{}}', $input->payload);
        }
    }
}
