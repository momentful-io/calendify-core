<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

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

final class CreatePublicationContextInputTest extends TestCase
{
    /** @return iterable<string,array{string,string,?string,?string}> */
    public static function inputs(): iterable
    {
        $id = '00000000-0000-4000-8000-000000000001';
        $version = '18446744073709551615';
        $base = [
            'publisher' => $id,
            'type' => 'calendify.schedule',
            'locale' => 'en',
            'title' => 'Invented schedule',
            'slug' => 'invented-schedule',
            'payload' => ['schema' => 'urn:calendify:payload:collection-schedule:1', 'data' => new stdClass()],
        ];
        yield 'json absent' => ['json', json_encode($base, \JSON_THROW_ON_ERROR), null, null];
        yield 'json context' => [
            'json',
            json_encode($base + ['context' => $id, 'contextVersion' => $version], \JSON_THROW_ON_ERROR),
            $id,
            $version,
        ];
        $xml = '<request><publisher>' . $id
            . '</publisher><type>calendify.schedule</type><locale>en</locale><title>Invented schedule</title><slug>invented-schedule</slug><payload>{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}</payload>';
        yield 'xml absent' => ['xml', $xml . '</request>', null, null];
        yield 'xml context' => [
            'xml',
            $xml . '<context>' . $id . '</context><contextVersion>' . $version . '</contextVersion></request>',
            $id,
            $version,
        ];
    }

    #[DataProvider('inputs')]
    public function testCanonicalContextAndLargeExpectedVersionSurviveJsonAndXml(
        string $format,
        string $body,
        ?string $context,
        ?string $version,
    ): void {
        $serializer = new Serializer(
            [new AuthoredXmlNormalizer(), new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())],
            [new XmlEncoder(), new JsonEncoder()],
        );
        $input = $serializer->deserialize($body, CreatePublicationInput::class, $format);
        self::assertInstanceOf(CreatePublicationInput::class, $input);
        self::assertSame($context, $input->context);
        self::assertSame($version, $input->contextVersion);
    }
}
