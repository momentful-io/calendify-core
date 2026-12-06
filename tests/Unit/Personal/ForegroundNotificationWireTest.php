<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Personal;

use Calendify\Core\Api\PersonalUse\Dto\ForegroundNotification;
use Calendify\Core\Api\PersonalUse\Dto\ForegroundNotificationPage;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationInput;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationResource;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer as AuthoredXmlNormalizer;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class ForegroundNotificationWireTest extends TestCase
{
    public function testActualBundleConfigurationRetainsLocalizedMessagesAndLeadWithoutRequiringStorage(): void
    {
        self::assertFalse(PolicyConfiguration::core()['foreground_notifications']['enabled']);
        $config = PolicyConfiguration::core([
            'foreground_notifications' => [
                'enabled' => true,
                'reminder_minutes' => 7,
                'system_messages' => ['maintenance' => ['en' => 'Invented update', 'de' => 'Erfundener Hinweis']],
            ],
        ]);
        self::assertSame(
            [
                'enabled' => true,
                'reminder_minutes' => 7,
                'system_messages' => ['maintenance' => ['en' => 'Invented update', 'de' => 'Erfundener Hinweis']],
            ],
            $config['foreground_notifications'],
        );
    }

    public function testXmlPreservesEmptyAndSingletonBaselineAndAuthorizedTextBytes(): void
    {
        $serializer = new Serializer([new AuthoredXmlNormalizer(), new ObjectNormalizer()],
            [new XmlEncoder(), new JsonEncoder()]);
        $title = "Invented\rnotice \u{FFFF}";
        $key = str_repeat('a', 64);
        $resource = ForegroundNotificationResource::from(
            new ForegroundNotificationPage([new ForegroundNotification($key, 'system', $title)], [$key]),
        );
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($serializer->serialize($resource, 'xml')));
        $node = $document->getElementsByTagName('title')->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        self::assertSame($title, base64_decode($node->textContent, true));
        $json = json_decode($serializer->serialize($resource, 'json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($json['items'][0]['publication']);
        self::assertSame([$key], $json['known']);
        $empty = $serializer->deserialize(
            '<request><known></known></request>',
            ForegroundNotificationInput::class,
            'xml',
        );
        self::assertInstanceOf(ForegroundNotificationInput::class, $empty);
        self::assertSame([], $empty->known);
        $single = $serializer->deserialize(
            '<request><known>' . $key . '</known></request>',
            ForegroundNotificationInput::class,
            'xml',
        );
        self::assertInstanceOf(ForegroundNotificationInput::class, $single);
        self::assertSame([$key], $single->known);
    }
}
