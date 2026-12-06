<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Media;

use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\MediaPayloads;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class MediaConfirmationPrivacyTest extends TestCase
{
    public function testOnlyMatchingPersonalConfirmerIsRemovedWithoutChangingNecessaryUsageRightsCreditsOrTime(): void
    {
        $account = Identity::create();
        $payloads = new MediaPayloads();
        $rights = new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Required credit', 'Required usage terms');
        $raw = $payloads->encodeRights($rights, $account, new DateTimeImmutable('2026-11-01T12:00:00Z'));
        $after = $payloads->eraseConfirmer($raw, $account);
        $expected = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        unset($expected['data']['confirmedBy']);
        self::assertSame($expected, json_decode($after, true, flags: \JSON_THROW_ON_ERROR));
        self::assertEquals($rights, $payloads->rights($after));
        self::assertStringNotContainsString((string) $account, $after);
        self::assertSame($after, $payloads->eraseConfirmer($after, $account));
    }

    public function testAnotherConfirmersPayloadRemainsByteIdentical(): void
    {
        $payloads = new MediaPayloads();
        $raw = $payloads->encodeRights(
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Credit'),
            Identity::create(),
            new DateTimeImmutable('2026-11-01T12:00:00Z'),
        );
        $formatted = json_encode(
            json_decode($raw, flags: \JSON_THROW_ON_ERROR),
            \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT,
        );
        self::assertSame($formatted, $payloads->eraseConfirmer($formatted, Identity::create()));
    }

    public function testUnknownStoredRightsAreNotRewrittenAsKnownRights(): void
    {
        $this->expectExceptionMessage('media.unsupported_payload');
        (new MediaPayloads())->eraseConfirmer(
            '{"schema":"urn:calendify:payload:media-rights:99","data":{"status":"cleared"}}',
            Identity::create(),
        );
    }

    public function testInvalidClearedDeclarationDoesNotBecomeAValidMinimizedPayload(): void
    {
        $account = Identity::create();
        $raw = json_encode(
            [
                'schema' => 'urn:calendify:payload:media-rights:1',
                'data' => ['status' => 'cleared', 'confirmedBy' => (string) $account],
            ],
            \JSON_THROW_ON_ERROR,
        );
        $this->expectExceptionMessage('media.unsupported_payload');
        (new MediaPayloads())->eraseConfirmer($raw, $account);
    }
}
