<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicationTextTest extends TestCase
{
    /** @return iterable<string,array{string,string,?string,?string}> */
    public static function invalid(): iterable
    {
        yield 'invalid language' => ['not_a_tag', 'Title', null, null];
        yield 'blank title' => ['en', '  ', null, null];
        yield 'Unicode title bound' => ['en', str_repeat('ž', 256), null, null];
        yield 'summary bound' => ['en', 'Title', str_repeat('x', 4001), null];
        yield 'body bound' => ['en', 'Title', null, str_repeat('x', 1000001)];
        yield 'invalid UTF8' => ['en', 'Title', null, "\xff"];
        yield 'nul' => ['en', 'Title', null, "A\0B"];
        yield 'control' => ['en', 'Title', "A\x7fB", null];
    }

    public function testUnicodeBoundariesAndNullEmptySemantics(): void
    {
        $text = new PublicationText('de-AT', str_repeat('ž', 255), '', null);
        self::assertSame('', $text->summary);
        self::assertNull($text->body);
        self::assertSame(510, \strlen($text->title));
        self::assertSame(
            4000,
            mb_strlen((string) (new PublicationText('en', 'Title', str_repeat('ž', 4000)))->summary),
        );
    }

    #[DataProvider('invalid')]
    public function testInvalidTextCannotReachAnSqlOrDeliveryAdapter(
        string $locale,
        string $title,
        ?string $summary,
        ?string $body,
    ): void {
        $this->expectExceptionMessage('publication.invalid_text');
        new PublicationText($locale, $title, $summary, $body);
    }
}
