<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderLinkBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Payload\ProviderLinkPayload;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Shared\Json\PayloadValidator;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderLinkIntentTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function malformed(): iterable
    {
        foreach (['extra', 'root-extra', 'schema', 'provider', 'version', 'family', 'missing', 'duplicate'] as $name) {
            yield $name => [$name];
        }
    }

    public function testTargetIntentContainsOnlyNamespaceFamilyAndCurrentVersionAndIsNotOrdinaryProof(): void
    {
        $binding = new ProviderLinkBinding('stable-github', Identity::create(), '18446744073709551615');
        $bytes = ProviderLinkPayload::encode($binding);
        self::assertEquals($binding, ProviderLinkPayload::decode($bytes));
        self::assertSame(['schema', 'data'], array_keys(json_decode($bytes, true, flags: \JSON_THROW_ON_ERROR)));
        $this->expectException(DomainException::class);
        ProviderProofPayload::decode($bytes);
    }

    public function testStandaloneSchemasValidateActualBothCodecOutputsAndRejectPrivateExtraState(): void
    {
        $documents = [];
        foreach (['action-provider-proof', 'action-provider-link'] as $name) {
            $bytes = file_get_contents(__DIR__ . '/../../../resources/schema/' . $name . '-1.schema.json');
            self::assertIsString($bytes);
            $documents[] = $bytes;
        }
        $validator = new PayloadValidator($documents);
        $link = ProviderLinkPayload::encode(new ProviderLinkBinding('stable-github', null, '1'));
        $proof = ProviderProofPayload::encode(
            new ProviderProofBinding(
                SensitiveAccountAction::Link,
                'stable-github',
                Identity::create(),
                hash('sha256', 'invented'),
                null,
                '1',
                true,
            ),
        );
        self::assertSame($link, $validator->validate($link, ProviderLinkPayload::SCHEMA));
        self::assertSame($proof, $validator->validate($proof, ProviderProofPayload::SCHEMA));
        $this->expectExceptionMessage('payload.invalid');
        $validator->validate(
            str_replace('"ready":true', '"ready":true,"profile":"private-extra"', $proof),
            ProviderProofPayload::SCHEMA,
        );
    }

    #[DataProvider('malformed')]
    public function testUnrecognizedOrAmbiguousTargetStateFailsClosed(string $change): void
    {
        $root = [
            'schema' => ProviderLinkPayload::SCHEMA,
            'data' => ['provider' => 'stable-github', 'family' => null, 'account_version' => '1'],
        ];
        match ($change) {
            'extra' => $root['data']['actor'] = 'forged',
            'root-extra' => $root['actor'] = 'forged',
            'schema' => $root['schema'] = ProviderProofPayload::SCHEMA,
            'provider' => $root['data']['provider'] = 'invalid namespace',
            'version' => $root['data']['account_version'] = 1,
            'family' => $root['data']['family'] = false,
            'missing' => $root['data'] = [],
            default => null,
        };
        $bytes = json_encode($root, \JSON_THROW_ON_ERROR);
        if ('duplicate' === $change) {
            $bytes = str_replace('"family":null', '"family":null,"family":null', $bytes);
        }
        $this->expectException(DomainException::class);
        ProviderLinkPayload::decode($bytes);
    }
}
