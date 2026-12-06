<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\ContextCollection;
use Calendify\Core\Api\Publishing\Dto\ContextCollectionPage;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\ContextCollectionsResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationContextResource;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class PublicationContextWireTest extends TestCase
{
    public function testActualContextCollectionProjectionPreservesNestedTitleBytesAndNullPeriod(): void
    {
        $id = Identity::fromString('00000000-0000-4000-8000-000000000001');
        $title = "Invented\rtitle \u{FFFF}";
        $resource = ContextCollectionsResource::from(new ContextCollectionPage($id, [
            new ContextCollection(
                new PublicationLink($id, PublicationKind::Collection, 'calendify.schedule', $title, 'en'),
                new PublicationLink($id, PublicationKind::Entry, 'calendify.event', null, null), null,
            ),
        ], null, 'en'));
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()],
            [new XmlEncoder(), new JsonEncoder()]);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($serializer->serialize($resource, 'xml')));
        $xmlTitle = $document->getElementsByTagName('title')->item(0);
        self::assertInstanceOf(DOMElement::class, $xmlTitle);
        self::assertSame('base64', $xmlTitle->getAttribute('encoding'));
        self::assertSame($title, base64_decode($xmlTitle->textContent, true));
        $period = $document->getElementsByTagName('period')->item(0);
        self::assertInstanceOf(DOMElement::class, $period);
        self::assertSame('true', $period->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'));
        $json = json_decode($serializer->serialize($resource, 'json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($title, $json['items'][0]['collection']['title']);
        self::assertNull($json['items'][0]['context']['title']);
        self::assertNull($json['items'][0]['period']);
    }

    public function testActualContextResourceRetainsXmlNullAndEveryAdmittedTitleByteWithoutChangingJson(): void
    {
        $title = "Invented\rtitle \u{FFFF}";
        $resource = new PublicationContextResource(
            '00000000-0000-4000-8000-000000000001', null,
            [
                [
                    'id' => '00000000-0000-4000-8000-000000000002',
                    'kind' => 'content',
                    'type' => 'calendify.event',
                    'title' => $title,
                    'titleLocale' => 'en',
                ],
            ], [], null, 'en',
        );
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()],
            [new XmlEncoder(), new JsonEncoder()]);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($serializer->serialize($resource, 'xml')));
        $xmlTitle = $document->getElementsByTagName('title')->item(0);
        self::assertInstanceOf(DOMElement::class, $xmlTitle);
        self::assertSame('base64', $xmlTitle->getAttribute('encoding'));
        self::assertSame($title, base64_decode($xmlTitle->textContent, true));
        $publisher = $document->getElementsByTagName('publisher')->item(0);
        self::assertInstanceOf(DOMElement::class, $publisher);
        self::assertSame('true', $publisher->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'));
        $json = json_decode($serializer->serialize($resource, 'json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($title, $json['parents'][0]['title']);
        self::assertNull($json['publisher']);
        self::assertNull($json['nextAfter']);
    }
}
