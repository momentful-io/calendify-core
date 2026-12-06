<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\PersonalUse\Value\FeedSecret;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FeedSecretTest extends TestCase
{
    public function testFeedSecretsHaveTheirOwnCanonicalNamespaceAndCannotBeSerialized(): void
    {
        $secret = FeedSecret::issue();
        $wire = $secret->reveal();
        self::assertSame($secret->digest(), FeedSecret::parse($wire)->digest());
        self::assertSame(32, \strlen($secret->digest()));
        self::assertNotSame($secret->digest(), hash('sha256', $wire, true));
        self::assertStringNotContainsString($wire, print_r($secret, true));
        try {
            ClientSecret::parse($wire);
            self::fail('A feed became a client credential.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('authentication.invalid', $failure->getMessage());
        }
        $this->expectExceptionMessage('feed.serialization_forbidden');
        serialize($secret);
    }
}
