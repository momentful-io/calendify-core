<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderEmailEvidence;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SocialSignupPolicyTest extends TestCase
{
    public function testDefaultDefersContactAndExplicitProviderPoliciesKeepTheirPersistentNamespace(): void
    {
        $default = new SocialSignupConfiguration(true);
        self::assertSame(SocialEmailPolicy::Defer, $default->emailPolicyFor('stable-github'));
        $strict = new SocialSignupConfiguration(
            true,
            SocialEmailPolicy::RequireVerified,
            ['stable-github' => SocialEmailPolicy::Defer],
        );
        self::assertSame(SocialEmailPolicy::Defer, $strict->emailPolicyFor('stable-github'));
        self::assertSame(SocialEmailPolicy::RequireVerified, $strict->emailPolicyFor('stable-google'));
        $this->expectException(InvalidArgumentException::class);
        new SocialSignupConfiguration(true, providerEmailPolicies: ['Renamed-Key' => SocialEmailPolicy::RequireVerified],
        );
    }

    public function testPrivateEmailEvidencePreservesFalseAndUnavailableWithoutSerializingContactInIdentity(): void
    {
        foreach ([true, false, null] as $verified) {
            $evidence = new ProviderEmailEvidence('private@example.invalid', $verified, 'google_id_token');
            $identity = new ProviderIdentity('stable-google', 'private-subject', $evidence);
            self::assertSame($verified, $identity->emailEvidence()?->verified());
            self::assertSame('{}', json_encode($evidence, \JSON_THROW_ON_ERROR));
            self::assertSame('{"provider":"stable-google"}', json_encode($identity, \JSON_THROW_ON_ERROR));
            self::assertSame(['sensitive' => true], $evidence->__debugInfo());
        }
        $this->expectException(InvalidArgumentException::class);
        new ProviderEmailEvidence('private@example.invalid', true, 'unavailable');
    }
}
