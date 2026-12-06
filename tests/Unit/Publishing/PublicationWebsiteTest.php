<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicationWebsiteTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalid(): iterable
    {
        foreach (
            [
                '',
                'javascript:alert(1)',
                'data:text/html,example',
                'file:///tmp/example',
                '//example.invalid',
                'https://user:private@example.invalid/',
                'https://user@example.invalid/',
                "https://example.invalid/\nvalue",
                'https://example.invalid/a b',
                'https://example.invalid/' . str_repeat('x', 2048),
            ] as $number => $url
        ) {
            yield 'invalid ' . $number => [$url];
        }
    }

    public function testInformationalHttpUrlPreservesItsExactValue(): void
    {
        $url = 'HTTPS://example.invalid/path?language=de&view=list#information';
        self::assertSame($url, (new PublicationWebsite($url))->href);
        self::assertSame('http://example.invalid/', (new PublicationWebsite('http://example.invalid/'))->href);
    }

    #[DataProvider('invalid')]
    public function testUnsafeOrMalformedLinkIsRejected(string $url): void
    {
        $this->expectExceptionMessage('publication.invalid_website');
        new PublicationWebsite($url);
    }
}
