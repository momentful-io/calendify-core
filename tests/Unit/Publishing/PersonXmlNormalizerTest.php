<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Api\Publishing\Dto\PersonProfile;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\SessionResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonProfileResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Module\Publishing\Http\Serializer\PersonNormalizer;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class PersonXmlNormalizerTest extends TestCase
{
    /** @return iterable<string,array{PersonDetails}> */
    public static function details(): iterable
    {
        yield 'nil and empty map' => [new PersonDetails('001')];
        yield 'empty biography and names' => [new PersonDetails('Invented', '', null, ['de' => '', 'fr' => '0'])];
        yield 'all admitted Unicode' => [
            new PersonDetails(
                'Invented 演者',
                "Literal <b>biography</b>\r\n\u{FFFE}",
                'https://example.invalid/',
                ['de' => 'Erfundene Person'],
            ),
        ];
    }

    #[DataProvider('details')]
    public function testDeclaredPersonFieldsRoundTripWithoutCollapsingEmptyNamesMapsNullOrUnicode(PersonDetails $details,
    ): void {
        $serializer = new Serializer(
            [new AuthoredXmlNormalizer(), new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())],
            [new XmlEncoder()],
        );
        $resource = PersonResource::from(new Person(Identity::create(), Identity::create(), '1', $details));
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($serializer->serialize($resource, 'xml'), LIBXML_NONET));
        $input = new DOMDocument();
        $root = $input->createElement('response');
        $root->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $input->appendChild($root);
        $node = $document->getElementsByTagName('details')->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        $root->appendChild($input->importNode($node, true));
        $decoded = $serializer->deserialize((string) $input->saveXML(), PersonInput::class, 'xml');
        self::assertInstanceOf(PersonInput::class, $decoded);
        self::assertEquals($details, $decoded->details->definition());
    }

    public function testJsonPreservesTheDeclaredEmptyDictionaryInsteadOfEmittingAList(): void
    {
        $serializer = new Serializer([new PersonNormalizer(), new ObjectNormalizer()], [new JsonEncoder()]);
        $resource = PersonResource::from(
            new Person(Identity::create(), Identity::create(), '1', new PersonDetails('Invented')),
        );
        $decoded = json_decode($serializer->serialize($resource, 'json'), false, flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded->details->labels);
        self::assertNull($decoded->details->biography);
    }

    #[DataProvider('details')]
    public function testPublicProfileUsesTheSameLosslessJsonAndXmlCodecsWithoutManagementMetadata(PersonDetails $details,
    ): void {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new PersonNormalizer(), new ObjectNormalizer()],
            [new XmlEncoder(), new JsonEncoder()]);
        $profile = PersonProfileResource::from(new PersonProfile(Identity::create(), $details, [], null));
        $json = json_decode($serializer->serialize($profile, 'json'), false, flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $json->details->labels);
        self::assertSame($details->biography, $json->details->biography);
        self::assertSame(['id', 'details', 'entries', 'nextAfter'], array_keys(get_object_vars($json)));
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($serializer->serialize($profile, 'xml'), LIBXML_NONET));
        $node = $document->getElementsByTagName('biography')->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        if (null === $details->biography) {
            self::assertSame('true', $node->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'));
        } else {
            self::assertSame(
                $details->biography,
                'base64' === $node->getAttribute('encoding') ? base64_decode($node->textContent, true)
                    : $node->textContent,
            );
        }
        self::assertSame(0, $document->getElementsByTagName('publisher')->length);
    }

    public function testClosedCodecDoesNotClaimAccountOrCredentialResources(): void
    {
        $codec = new AuthoredXmlNormalizer();
        self::assertFalse($codec->supportsNormalization(new stdClass(), 'xml'));
        self::assertFalse($codec->supportsDenormalization([], SessionResource::class, 'xml'));
        self::assertFalse($codec->supportsDenormalization([], PersonInput::class, 'json'));
    }
}
