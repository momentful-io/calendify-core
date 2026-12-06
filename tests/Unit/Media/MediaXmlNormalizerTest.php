<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Media;

use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Module\Media\Http\Resource\MediaAttributionInput;
use Calendify\Core\Module\Media\Http\Resource\MediaAttributionResource;
use Calendify\Core\Module\Media\Http\Resource\MediaTextInput;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class MediaXmlNormalizerTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalidMarkers(): iterable
    {
        yield 'nil with text' => ['<alt xsi:nil="true">not empty</alt>'];
        yield 'nil unknown attribute' => ['<alt xsi:nil="true" extra="unexpected"/>'];
        yield 'invalid base64' => ['<alt encoding="base64">not base64</alt>'];
        yield 'invalid UTF-8' => ['<alt encoding="base64">/w==</alt>'];
    }

    public function testAttributionXmlPreservesExplicitEmptyFieldsAndFalseConsent(): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        foreach (['false' => false, '0' => false, 'true' => true, '1' => true] as $literal => $expected) {
            $input = $serializer->deserialize(
                '<request><creator/><sourceUrl/><confirmed>' . $literal . '</confirmed></request>',
                MediaAttributionInput::class,
                'xml',
            );
            self::assertInstanceOf(MediaAttributionInput::class, $input);
            self::assertSame('', $input->creator);
            self::assertSame('', $input->sourceUrl);
            self::assertSame($expected, $input->confirmed);
        }
        $creator = "Required <b>credit</b> \u{FFFE}";
        $resource = new MediaAttributionResource(
            '00000000-0000-4000-8000-000000000011',
            '3',
            'import',
            $creator,
            '',
            'CC-BY-4.0',
            true,
            true,
        );
        $xml = $serializer->serialize($resource, 'xml');
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml, \LIBXML_NONET));
        $node = $document->getElementsByTagName('creator')->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        self::assertSame('base64', $node->getAttribute('encoding'));
        self::assertSame($creator, base64_decode($node->textContent, true));
    }

    public function testAttributionJsonDoesNotTreatTruthyValuesAsConsent(): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new JsonEncoder()]);
        foreach (['false', 'true', 1, ['invented'], null, false] as $value) {
            $input = $serializer->deserialize(
                json_encode(['creator' => '', 'sourceUrl' => '', 'confirmed' => $value], \JSON_THROW_ON_ERROR),
                MediaAttributionInput::class,
                'json',
            );
            self::assertInstanceOf(MediaAttributionInput::class, $input);
            self::assertFalse($input->confirmed);
        }
        $input = $serializer->deserialize(
            '{"creator":"","sourceUrl":"","confirmed":true}',
            MediaAttributionInput::class,
            'json',
        );
        self::assertInstanceOf(MediaAttributionInput::class, $input);
        self::assertTrue($input->confirmed);
    }

    public function testNullEmptyLiteralMarkupAndNonXmlTextRoundTripWithoutLoss(): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        $text = new MediaText('en', "Literal <b>alt</b>\r\n\u{FFFE}", null, '');
        $wire = $serializer->serialize($text, 'xml');
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($wire, LIBXML_NONET));
        $caption = $document->getElementsByTagName('caption')->item(0);
        $credit = $document->getElementsByTagName('credit')->item(0);
        $alt = $document->getElementsByTagName('alt')->item(0);
        self::assertInstanceOf(DOMElement::class, $caption);
        self::assertInstanceOf(DOMElement::class, $credit);
        self::assertInstanceOf(DOMElement::class, $alt);
        self::assertSame('true', $caption->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'));
        self::assertFalse($credit->hasAttributes());
        self::assertSame('base64', $alt->getAttribute('encoding'));
        $decoded = $serializer->deserialize($wire, MediaTextInput::class, 'xml');
        self::assertInstanceOf(MediaTextInput::class, $decoded);
        self::assertEquals($text, $decoded->value());
    }

    public function testOrdinaryXmlLiteralMarkupIsTextAndEmptyDoesNotMeanInherit(): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        $wire = '<response><locale>en</locale><alt><![CDATA[Literal <b>alt</b>]]></alt><caption/></response>';
        $decoded = $serializer->deserialize($wire, MediaTextInput::class, 'xml');
        self::assertInstanceOf(MediaTextInput::class, $decoded);
        self::assertSame('Literal <b>alt</b>', $decoded->alt);
        self::assertSame('', $decoded->caption);
        self::assertNull($decoded->credit);
    }

    #[DataProvider('invalidMarkers')]
    public function testAmbiguousOrInvalidMarkersAreRefused(string $marker): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        $this->expectException(InvalidArgumentException::class);
        $serializer->deserialize(
            '<response xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><locale>en</locale>' . $marker
            . '</response>',
            MediaTextInput::class,
            'xml',
        );
    }
}
