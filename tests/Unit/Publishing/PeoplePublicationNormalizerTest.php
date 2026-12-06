<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Module\Publishing\Http\Resource\ParticipantResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Module\Publishing\Http\Serializer\PersonNormalizer;
use Calendify\Core\Module\Publishing\Http\Serializer\PublicationNormalizer;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class PeoplePublicationNormalizerTest extends TestCase
{
    public function testNestedAuthoredPersonUsesTheClosedCodecWhileOpaquePublicationPayloadKeepsItsShape(): void
    {
        $serializer = new Serializer(
            [new PublicationNormalizer(), new AuthoredXmlNormalizer(), new PersonNormalizer(), new ObjectNormalizer()],
            [new XmlEncoder(), new JsonEncoder()],
        );
        foreach ([EntryResource::class, CollectionResource::class] as $representation) {
            foreach ([null, '', "Literal <b>speaker</b>\r\n\u{FFFE}"] as $biography) {
                $person = PersonResource::from(
                    new Person(
                        Identity::create(),
                        Identity::create(),
                        '1',
                        new PersonDetails('Invented speaker', $biography),
                    ),
                );
                $payload = (object) [
                    'schema' => 'urn:example:future:9',
                    'data' => (object) ['emptyList' => [], 'emptyObject' => new stdClass()],
                ];
                $publication = new $representation(
                    (string) Identity::create(),
                    'content',
                    'calendify.event',
                    '2',
                    'Invented event',
                    null,
                    null,
                    $payload,
                    true,
                    [],
                    'scheduled',
                    null,
                    people: [new ParticipantResource($person, 'speaker', 0)],
                );
                $json = json_decode($serializer->serialize($publication, 'json'), false, flags: \JSON_THROW_ON_ERROR);
                self::assertSame($biography, $json->people[0]->person->details->biography);
                self::assertInstanceOf(stdClass::class, $json->people[0]->person->details->labels);
                self::assertSame([], $json->payload->data->emptyList);
                self::assertInstanceOf(stdClass::class, $json->payload->data->emptyObject);
                $document = new DOMDocument();
                self::assertTrue($document->loadXML($serializer->serialize($publication, 'xml'), LIBXML_NONET));
                $node = $document->getElementsByTagName('biography')->item(0);
                self::assertInstanceOf(DOMElement::class, $node);
                if (null === $biography) {
                    self::assertSame('true', $node->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'));
                } else {
                    self::assertSame(
                        $biography,
                        'base64' === $node->getAttribute('encoding') ? base64_decode($node->textContent, true)
                            : $node->textContent,
                    );
                }
                self::assertEquals(
                    $payload,
                    json_decode(
                        $document
                            ->getElementsByTagName('payload')->item(0)->textContent ?? '',
                        flags: \JSON_THROW_ON_ERROR,
                    ),
                );
            }
        }
    }
}
