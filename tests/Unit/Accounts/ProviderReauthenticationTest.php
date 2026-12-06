<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderReauthenticationTest extends TestCase
{
    /** @return iterable<array{string}> */
    public static function invalidBindings(): iterable
    {
        foreach (
            [
                'extra',
                'wrong-purpose',
                'wrong-version',
                'wrong-family',
                'wrong-ready',
                'missing',
                'schema',
                'duplicate',
            ] as $change
        ) {
            yield [$change];
        }
    }

    public function testProofUsesExistingTokenSyntaxButCannotBecomeConfirmationOrRefreshAuthority(): void
    {
        $token = ProviderReauthenticationToken::issue();
        $wire = $token->reveal();
        self::assertSame($token->digest(), ProviderReauthenticationToken::parse($wire)->digest());
        self::assertNotSame(ConfirmationToken::parse($wire)->digest(), $token->digest());
        self::assertNotSame(RefreshToken::parse($wire)->digest(), $token->digest());
        self::assertNotSame(RefreshToken::parse($wire)->digest('api'), $token->digest());
        self::assertSame(['sensitive' => true], $token->__debugInfo());
        self::assertStringNotContainsString($wire, json_encode($token, \JSON_THROW_ON_ERROR));
        $this->expectException(LogicException::class);
        serialize($token);
    }

    public function testMinimalBindingPreservesUnsignedVersionNullFamilyAndClosedPurpose(): void
    {
        $binding = new ProviderProofBinding(
            SensitiveAccountAction::Email,
            'stable-google',
            Identity::create(),
            hash('sha256', 'invented-subject'),
            null,
            '18446744073709551615',
            true,
        );
        $bytes = ProviderProofPayload::encode($binding);
        $decoded = ProviderProofPayload::decode($bytes);
        self::assertEquals($binding, $decoded);
        self::assertSame('18446744073709551615', $decoded->accountVersion);
        self::assertNull($decoded->family);
        self::assertTrue($decoded->ready);
        self::assertStringNotContainsString('invented-subject', $bytes);
        self::assertSame(['sensitive' => true], $decoded->__debugInfo());
    }

    #[DataProvider('invalidBindings')]
    public function testMalformedOrAmbiguousStoredBindingIsRejected(string $change): void
    {
        $binding = new ProviderProofBinding(
            SensitiveAccountAction::Password,
            'stable-github',
            Identity::create(),
            hash('sha256', 'invented-subject'),
            Identity::create(),
            '1',
            true,
        );
        $bytes = ProviderProofPayload::encode($binding);
        $root = json_decode($bytes, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($root);
        self::assertIsArray($root['data']);
        switch ($change) {
            case 'extra':
                $root['data']['actor'] = 'invented';
                break;
            case 'wrong-purpose':
                $root['data']['purpose'] = 'signin';
                break;
            case 'wrong-version':
                $root['data']['account_version'] = 1;
                break;
            case 'wrong-family':
                $root['data']['family'] = false;
                break;
            case 'wrong-ready':
                $root['data']['ready'] = 'true';
                break;
            case 'missing':
                unset($root['data']['subject_hash']);
                break;
            case 'schema':
                $root['schema'] = 'urn:foreign:1';
                break;
        }
        $bytes = json_encode($root, \JSON_THROW_ON_ERROR);
        if ('duplicate' === $change) {
            $bytes = str_replace('"ready":true', '"ready":true,"ready":false', $bytes);
        }
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('account.reauthentication_failed');
        ProviderProofPayload::decode($bytes);
    }
}
