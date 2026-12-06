<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\ClientAuthentication;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Authentication\ClientJwt;
use DomainException;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Eddsa;
use Lcobucci\JWT\Signer\Key\InMemory;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ClientJwtTest extends TestCase
{
    private MockClock $clock;
    /** @var non-empty-string */
    private string $secret;
    /** @var non-empty-string */
    private string $public;
    private ClientJwt $jwt;
    private ClientAuthentication $client;

    /** @return iterable<string, array{string}> */
    public static function invalidClaims(): iterable
    {
        foreach (
            [
                'missing issued',
                'missing minimum',
                'missing expiry',
                'issuer',
                'audience',
                'future issued',
                'future use',
                'expired',
                'overlong',
                'wrong use',
                'integer revision',
                'zero revision',
                'missing binding',
                'bad identity',
                'wrong type',
                'unknown key',
            ] as $value
        ) {
            yield $value => [$value];
        }
    }

    public function testRealSignedRoundTripPreservesFullRevisionsBindingAndExpiryAndRedactsDelivery(): void
    {
        $issued = $this->jwt->issue($this->client);
        $actor = $this->jwt->decode($issued->reveal());
        self::assertSame((string) $this->client->actor->id, (string) $actor->id);
        self::assertSame((string) $this->client->actor->clientCredential, (string) $actor->clientCredential);
        self::assertSame('18446744073709551614', $actor->securityVersion);
        self::assertSame('2026-10-25T12:10:00+00:00', $issued->expiresAt->format(DATE_ATOM));
        ob_start();
        var_dump($issued, $this->jwt);
        $debug = (string) ob_get_clean();
        self::assertStringNotContainsString($issued->reveal(), $debug);
        self::assertStringNotContainsString($this->secret, $debug);
        self::assertStringNotContainsString($issued->reveal(), (string) json_encode($issued));
        $this->expectException(LogicException::class);
        serialize($issued);
    }

    public function testTokensCannotOutliveTheCredentialAndAreRejectedAtTheirExpiry(): void
    {
        $client = new ClientAuthentication($this->client->actor, $this->clock->now()->modify('+30 seconds'));
        $issued = $this->jwt->issue($client);
        self::assertSame('2026-10-25T12:00:30+00:00', $issued->expiresAt->format(DATE_ATOM));
        $this->clock->sleep(30);
        $this->invalid(fn() => $this->jwt->decode($issued->reveal()));
        $this->invalid(fn() => $this->jwt->issue($client));
    }

    private function invalid(callable $work): void
    {
        try {
            $work();
            self::fail('Real JWT policy validation must reject this input.');
        } catch (DomainException $failure) {
            self::assertSame('authentication.invalid', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function testSigningKeyOverlapAndExplicitRetirementUseOnlyTheConfiguredKeyMap(): void
    {
        $old = $this->jwt->issue($this->client);
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $overlap = new ClientJwt(
            $this->clock,
            'https://issuer.example.invalid',
            'test-api',
            'two',
            $secret,
            ['one' => $this->public, 'two' => $public],
        );
        self::assertSame((string) $this->client->actor->id, (string) $overlap->decode($old->reveal())->id);
        $new = $overlap->issue($this->client);
        $this->invalid(fn() => $this->jwt->decode($new->reveal()));
        $retired = new ClientJwt(
            $this->clock,
            'https://issuer.example.invalid',
            'test-api',
            'two',
            $secret,
            ['two' => $public],
        );
        $this->invalid(fn() => $retired->decode($old->reveal()));
        self::assertSame((string) $this->client->actor->id, (string) $retired->decode($new->reveal())->id);
    }

    #[DataProvider('invalidClaims')]
    public function testValidSignaturesDoNotExcuseWrongTrustTimeOrClaimTypes(string $mutation): void
    {
        $config = Configuration::forAsymmetricSigner(
            new Eddsa(),
            InMemory::plainText($this->secret),
            InMemory::plainText($this->public),
        );
        $now = $this->clock->now();
        $builder = $config
            ->builder()->withHeader('typ', 'at+jwt')->withHeader('kid', 'one')->issuedBy(
                'https://issuer.example.invalid',
            )->permittedFor('audience' === $mutation ? 'other-api' : 'test-api')
            ->relatedTo((string) $this->client->actor->id)
            ->withClaim('token_use', 'client_access')->withClaim(
                'security_version',
                $this->client->actor->securityVersion,
            )
            ->withClaim('client_credential', (string) $this->client->actor->clientCredential);
        if ('missing issued' !== $mutation) {
            $builder = $builder->issuedAt($now);
        }
        if ('missing minimum' !== $mutation) {
            $builder = $builder->canOnlyBeUsedAfter($now);
        }
        if ('missing expiry' !== $mutation) {
            $builder = $builder->expiresAt($now->modify('+5 minutes'));
        }
        $builder = match ($mutation) {
            'issuer' => $builder->issuedBy('https://other.example.invalid'),
            'audience', 'missing issued', 'missing minimum', 'missing expiry' => $builder,
            'future issued' => $builder->issuedAt($now->modify('+1 second')),
            'future use' => $builder->canOnlyBeUsedAfter($now->modify('+1 second')),
            'expired' => $builder->expiresAt($now),
            'overlong' => $builder->expiresAt($now->modify('+601 seconds')),
            'wrong use' => $builder->withClaim('token_use', 'interactive_access'),
            'integer revision' => $builder->withClaim('security_version', 2),
            'zero revision' => $builder->withClaim('security_version', '0'),
            'missing binding' => $builder->withClaim('client_credential', null),
            'bad identity' => $builder->relatedTo('not-an-identity'),
            'wrong type' => $builder->withHeader('typ', 'JWT'),
            'unknown key' => $builder->withHeader('kid', '../../private-file'),
            default => throw new LogicException('test.unknown_mutation'),
        };
        $wire = $builder->getToken($config->signer(), $config->signingKey())->toString();
        $this->invalid(fn() => $this->jwt->decode($wire));
    }

    public function testTamperedPayloadSignatureAndAlgorithmNoneAreAllRejectedWithoutParserDiagnostics(): void
    {
        $wire = $this->jwt->issue($this->client)->reveal();
        $parts = explode('.', $wire);
        $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        foreach (
            [
                '',
                str_repeat('x', 4097),
                'not.a.jwt',
                $parts[0] . '.' . $encode('{"sub":"forged"}') . '.' . $parts[2],
                $parts[0] . '.' . $parts[1] . '.' . $encode(str_repeat('x', 64)),
                $encode('{"typ":"at+jwt","kid":"one","alg":"none"}') . '.' . $parts[1] . '.' . $parts[2],
            ] as $invalid
        ) {
            $this->invalid(fn() => $this->jwt->decode($invalid));
        }
    }

    public function testCorrectSignaturesCannotAuthorizeWrongAlgorithmsOrHeaderSuppliedKeySources(): void
    {
        $parts = explode('.', $this->jwt->issue($this->client)->reveal());
        $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        foreach (
            [
                ['alg' => 'none'],
                ['alg' => 'HS256'],
                ['jku' => 'http://127.0.0.1:1/untrusted'],
                ['x5u' => 'http://127.0.0.1:1/untrusted'],
                ['jwk' => ['kty' => 'OKP', 'x' => 'untrusted']],
                ['x5c' => ['untrusted']],
                ['crit' => ['b64'], 'b64' => false],
                ['unexpected' => 'header'],
            ] as $extra
        ) {
            $header = $extra + ['typ' => 'at+jwt', 'kid' => 'one', 'alg' => 'EdDSA'];
            $message = $encode(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . $parts[1];
            $signature = (new Eddsa())->sign($message, InMemory::plainText($this->secret));
            self::assertTrue((new Eddsa())->verify($signature, $message, InMemory::plainText($this->public)));
            $this->invalid(fn() => $this->jwt->decode($message . '.' . $encode($signature)));
        }
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-10-25T12:00:00+00:00');
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        self::assertNotSame('', $secret);
        self::assertNotSame('', $public);
        $this->secret = $secret;
        $this->public = $public;
        $this->jwt = new ClientJwt(
            $this->clock,
            'https://issuer.example.invalid',
            'test-api',
            'one',
            $this->secret,
            ['one' => $this->public],
        );
        $this->client = new ClientAuthentication(
            new AuthenticatedAccount(Identity::create(), '18446744073709551614', Identity::create()), $this->clock
            ->now()->modify('+1 hour'),
        );
    }
}
