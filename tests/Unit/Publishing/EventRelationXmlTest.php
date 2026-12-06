<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Module\Publishing\Http\Resource\RelatedEntriesResource;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class EventRelationXmlTest extends TestCase
{
    public function testRelatedXmlPreservesNullableContinuationAndEveryAdmittedDisplayString(): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()], [new XmlEncoder()]);
        $text = "Literal <b>title</b>\r\n\u{FFFE}";
        $xml = $serializer->serialize(new RelatedEntriesResource([['title' => $text]], 1, null, 'en'), 'xml');
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml, \LIBXML_NONET));
        $title = $document->getElementsByTagName('title')->item(0);
        self::assertInstanceOf(DOMElement::class, $title);
        self::assertSame('base64', $title->getAttribute('encoding'));
        self::assertSame($text, base64_decode($title->textContent, true));
        $next = $document->getElementsByTagName('nextCursor')->item(0);
        self::assertInstanceOf(DOMElement::class, $next);
        self::assertSame('true', $next->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'));
    }
}
