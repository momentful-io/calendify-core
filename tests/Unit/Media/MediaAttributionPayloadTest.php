<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Media;

use Calendify\Core\Api\Media\Value\RequiredAttribution;
use Calendify\Core\Module\Media\MediaPayloads;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaAttributionPayloadTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function unsafeSources(): iterable
    {
        yield 'script' => ['javascript:alert(1)'];
        yield 'embedded data' => ['data:text/html,invented'];
        yield 'userinfo' => ['https://invented:private@example.invalid/photo'];
        yield 'newline' => ["https://example.invalid/\nprivate"];
    }

    public function testExplicitReviewKeepsOriginAndLicenceWithoutPublishingUnreviewedProvenance(): void
    {
        $raw = json_encode([
            'schema' => 'urn:calendify:payload:media-provenance:1',
            'data' => [
                'sourceKind' => 'import',
                'creator' => 'Invented unrelated personal note',
                'sourceUrl' => 'https://example.invalid/private-link',
                'originalLicenseCode' => 'CC-BY-4.0',
            ],
        ], \JSON_THROW_ON_ERROR);
        $codec = new MediaPayloads();
        self::assertNull($codec->requiredAttribution($raw));
        self::assertFalse($codec->attributionReview($raw)['reviewed']);
        $reviewed = $codec->declareAttribution($raw, 'Required image author', 'https://example.invalid/public-source');
        self::assertStringNotContainsString('Invented unrelated personal note', $reviewed);
        self::assertStringNotContainsString('private-link', $reviewed);
        self::assertSame(
            [
                'sourceKind' => 'import',
                'creator' => 'Required image author',
                'sourceUrl' => 'https://example.invalid/public-source',
                'originalLicenseCode' => 'CC-BY-4.0',
                'reviewed' => true,
                'mayDeclare' => true,
            ],
            $codec->attributionReview($reviewed),
        );
        self::assertEquals(
            new RequiredAttribution('Required image author', 'https://example.invalid/public-source', 'CC-BY-4.0'),
            $codec->requiredAttribution($reviewed),
        );
        $codec->assertOriginalErasureProvenance($reviewed);
        self::assertSame(
            $reviewed,
            $codec->declareAttribution($reviewed, 'Required image author', 'https://example.invalid/public-source'),
        );
    }

    #[DataProvider('unsafeSources')]
    public function testRequiredSourceCannotBecomeScriptOrCredentialLink(string $source): void
    {
        $this->expectExceptionMessage('media.invalid_attribution');
        new RequiredAttribution('Required image author', $source);
    }

    public function testUnknownExtensionStateIsNotDroppedOrRelabelledRequired(): void
    {
        $raw = '{"schema":"urn:calendify:payload:media-provenance:1","data":{"sourceKind":"import","extensions":{"invented.provenance":{"schema":"urn:invented:provenance:1","data":{"private":"Invented opaque sentinel"}}}}}';
        $codec = new MediaPayloads();
        self::assertFalse($codec->attributionReview($raw)['mayDeclare']);
        self::assertStringNotContainsString(
            'Invented opaque sentinel',
            json_encode($codec->attributionReview($raw), \JSON_THROW_ON_ERROR),
        );
        $this->expectExceptionMessage('media.provenance_extension_reconciliation_required');
        $codec->declareAttribution($raw, 'A claimed necessary credit', '');
    }

    public function testStoredFalseReviewFlagIsNotAValidReviewedSchema(): void
    {
        $this->expectExceptionMessage('media.unsupported_payload');
        (new MediaPayloads())->requiredAttribution(
            '{"schema":"urn:calendify:payload:media-provenance:1","data":{"sourceKind":"upload","reviewedAttribution":false,"creator":"Invented private sentinel"}}',
        );
    }

    public function testBlankReviewRemovesUnnecessaryFieldsAndKeepsOriginalLicenceEvidence(): void
    {
        $codec = new MediaPayloads();
        $raw = '{"schema":"urn:calendify:payload:media-provenance:1","data":{"sourceKind":"import","creator":"Invented unrelated personal note","sourceUrl":"https://example.invalid/private-link","originalLicenseCode":"CC-BY-4.0"}}';
        $reviewed = $codec->declareAttribution($raw, '', '');
        $data = json_decode($reviewed, true, flags: \JSON_THROW_ON_ERROR)['data'];
        self::assertArrayNotHasKey('creator', $data);
        self::assertArrayNotHasKey('sourceUrl', $data);
        self::assertSame('CC-BY-4.0', $data['originalLicenseCode']);
        self::assertSame('import', $data['sourceKind']);
        $codec->assertOriginalErasureProvenance($reviewed);
    }

    public function testReviewedJsonKeyOrderAndWhitespaceDoNotCauseRewrites(): void
    {
        $raw = '{ "data": { "reviewedAttribution": true, "sourceUrl": "https://example.invalid/source", "creator": "Required credit", "sourceKind": "import", "originalLicenseCode": "CC-BY-4.0" }, "schema": "urn:calendify:payload:media-provenance:1" }';
        self::assertSame(
            $raw,
            (new MediaPayloads())->declareAttribution($raw, 'Required credit', 'https://example.invalid/source'),
        );
    }
}
