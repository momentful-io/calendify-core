<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Module\Publishing\Http\Resource\EntryPatchInput as AuthoredPatchInput;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class TypeDataInputTest extends TestCase
{
    /** @return iterable<string,array{string,string,bool,?string}> */
    public static function inputs(): iterable
    {
        $payload = ['schema' => 'urn:calendify:payload:content-session:1', 'data' => new stdClass()];
        yield 'json absent' => ['json', json_encode(['payload' => $payload], \JSON_THROW_ON_ERROR), false, null];
        foreach (['de', null] as $locale) {
            yield 'json ' . ($locale ?? 'clear') => [
                'json',
                json_encode(
                    ['payload' => $payload, 'details' => ['eventStatus' => 'tentative', 'spokenLocale' => $locale]],
                    \JSON_THROW_ON_ERROR,
                ),
                true,
                $locale,
            ];
        }
        $xml = '<request xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><payload>{"schema":"urn:calendify:payload:content-session:1","data":{}}</payload>';
        yield 'xml absent' => ['xml', $xml . '</request>', false, null];
        yield 'xml value' => [
            'xml',
            $xml . '<details><eventStatus>tentative</eventStatus><spokenLocale>de</spokenLocale></details></request>',
            true,
            'de',
        ];
        yield 'xml clear' => [
            'xml',
            $xml . '<details><eventStatus>tentative</eventStatus><spokenLocale xsi:nil="true"/></details></request>',
            true,
            null,
        ];
    }

    #[DataProvider('inputs')]
    public function testOptionalTypedDetailsKeepAbsentDifferentFromExplicitLanguageClearing(
        string $format,
        string $body,
        bool $present,
        ?string $locale,
    ): void {
        $serializer = new Serializer(
            [new AuthoredXmlNormalizer(), new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())],
            [new XmlEncoder(), new JsonEncoder()],
        );
        $input = $serializer->deserialize($body, AuthoredPatchInput::class, $format);
        self::assertInstanceOf(AuthoredPatchInput::class, $input);
        if (!$present) {
            self::assertFalse((new ReflectionProperty(AuthoredPatchInput::class, 'details'))->isInitialized($input));

            return;
        }
        self::assertInstanceOf(ContentDetails::class, $input->details);
        self::assertSame('tentative', $input->details->eventStatus);
        self::assertSame($locale, $input->details->spokenLocale);
    }
}
