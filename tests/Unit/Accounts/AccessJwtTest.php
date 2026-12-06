<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Authentication\AccessJwt;
use Calendify\Core\Module\Accounts\Authentication\ClientJwt;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Eddsa;
use Lcobucci\JWT\Signer\Key\InMemory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class AccessJwtTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, mixed}> */
    public static function wrongBindings(): iterable
    {
        $id = '00000000-0000-4000-8000-000000000001';
        yield 'human missing' => ['human_access', 'absent', 'absent'];
        yield 'human integer' => ['human_access', 123, 'absent'];
        yield 'human invalid' => ['human_access', 'not-an-identity', 'absent'];
        yield 'human null' => ['human_access', null, 'absent'];
        yield 'human both' => ['human_access', $id, $id];
        yield 'human opposite null' => ['human_access', $id, null];
        yield 'client both' => ['client_access', $id, $id];
        yield 'client opposite null' => ['client_access', null, $id];
        yield 'client wrong binding' => ['client_access', $id, 'absent'];
        yield 'human wrong binding' => ['human_access', 'absent', $id];
        yield 'other purpose' => ['refresh', $id, 'absent'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function clockInstants(): iterable
    {
        yield 'Berlin before fall back' => ['Europe/Berlin', '2026-10-25T02:55:00+02:00'];
        yield 'Berlin repeated hour' => ['Europe/Berlin', '2026-10-25T02:55:00+01:00'];
        yield 'Berlin spring' => ['Europe/Berlin', '2026-03-29T01:55:00+01:00'];
        yield 'Kiritimati' => ['Pacific/Kiritimati', '2026-10-25T02:55:00+14:00'];
    }

    public function testHumanRoundTripRetainsFamilyWithoutAnyMachineBindingAndCapsBothDeadlines(): void
    {
        $clock = new MockClock('2026-10-27T12:00:00Z');
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $jwt = new AccessJwt($clock, 'https://issuer.example.invalid', 'api', 'one', $secret, ['one' => $public]);
        $actor = new AuthenticatedAccount(
            Identity::create(), '18446744073709551614', sessionFamily: Identity::create(),
        );
        $token = $jwt->issue($actor, $clock->now()->modify('+30 days'));
        $decoded = $jwt->decode($token->reveal());
        self::assertSame((string) $actor->id, (string) $decoded->id);
        self::assertSame($actor->securityVersion, $decoded->securityVersion);
        self::assertSame((string) $actor->sessionFamily, (string) $decoded->sessionFamily);
        self::assertNull($decoded->clientCredential);
        self::assertSame(600, $token->expiresAt->getTimestamp() - $clock->now()->getTimestamp());
        $short = $jwt->issue($actor, $clock->now()->modify('+30 seconds'));
        self::assertSame(30, $short->expiresAt->getTimestamp() - $clock->now()->getTimestamp());
        $machineOnly = new ClientJwt($clock, 'https://issuer.example.invalid', 'api', 'one', $secret, ['one' => $public],
        );
        $this->invalid(fn() => $machineOnly->decode($token->reveal()));
        $clock->sleep(30);
        $this->invalid(fn() => $jwt->decode($short->reveal()));
        $clock->sleep(570);
        $this->invalid(fn() => $jwt->decode($token->reveal()));
        $this->invalid(fn() => $jwt->issue(new AuthenticatedAccount($actor->id, '2'), $clock->now()->modify('+1 day')));
    }

    private function invalid(callable $work): void
    {
        try {
            $work();
            self::fail('The installed JWT policy must reject this assertion.');
        } catch (DomainException $failure) {
            self::assertSame('authentication.invalid', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    #[DataProvider('wrongBindings')]
    public function testCorrectSignatureCannotMixCredentialPurposesOrClaimTypes(
        string $purpose,
        mixed $family,
        mixed $credential,
    ): void {
        $clock = new MockClock('2026-10-27T12:00:00Z');
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $jwt = new AccessJwt($clock, 'https://issuer.example.invalid', 'api', 'one', $secret, ['one' => $public]);
        $config = Configuration::forAsymmetricSigner(
            new Eddsa(),
            InMemory::plainText($secret),
            InMemory::plainText($public),
        );
        $builder = $config
            ->builder()->withHeader('typ', 'at+jwt')->withHeader('kid', 'one')
            ->issuedBy('https://issuer.example.invalid')->permittedFor('api')->relatedTo((string) Identity::create())
            ->issuedAt($clock->now())->canOnlyBeUsedAfter($clock->now())->expiresAt(
                $clock
                    ->now()->modify('+10 minutes'),
            )
            ->withClaim('token_use', $purpose)->withClaim('security_version', '2');
        if ('absent' !== $family) {
            $builder = $builder->withClaim('session_family', $family);
        }
        if ('absent' !== $credential) {
            $builder = $builder->withClaim('client_credential', $credential);
        }
        $wire = $builder->getToken($config->signer(), $config->signingKey())->toString();
        $this->invalid(fn() => $jwt->decode($wire));
    }

    #[DataProvider('clockInstants')]
    public function testTenMinuteExpiryUsesElapsedSecondsAcrossLocalDstClocks(string $zone, string $instant): void
    {
        $now = (new DateTimeImmutable($instant))->setTimezone(new DateTimeZone($zone));
        $clock = new MockClock($now);
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $jwt = new AccessJwt($clock, 'https://issuer.example.invalid', 'api', 'one', $secret, ['one' => $public]);
        $actor = new AuthenticatedAccount(Identity::create(), '2', sessionFamily: Identity::create());
        $token = $jwt->issue($actor, $now->setTimestamp($now->getTimestamp() + 2592000));
        self::assertSame(600, $token->expiresAt->getTimestamp() - $now->getTimestamp());
        $before = new AccessJwt(
            new MockClock($now->setTimestamp($now->getTimestamp() + 599)),
            'https://issuer.example.invalid',
            'api',
            'one',
            $secret,
            ['one' => $public],
        );
        self::assertSame((string) $actor->id, (string) $before->decode($token->reveal())->id);
        $atExpiry = new AccessJwt(
            new MockClock($now->setTimestamp($now->getTimestamp() + 600)),
            'https://issuer.example.invalid',
            'api',
            'one',
            $secret,
            ['one' => $public],
        );
        $this->invalid(fn() => $atExpiry->decode($token->reveal()));
    }
}
