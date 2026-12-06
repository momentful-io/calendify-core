<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use Calendify\Core\Module\Accounts\Social\OAuth\LeagueSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\OAuthHttp;
use Calendify\Core\Shared\ProductMetadata;
use DomainException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SocialProviderTest extends TestCase
{
    private const STATE = 'sssssssssssssssssssssssssssssssssssssssssss';
    private const CLIENT = 'synthetic-social-client';
    private const SECRET = 'synthetic-social-secret';
    private const SUBJECT = '123456789012345678901';
    private const CALLBACK = 'https://calendify.example.invalid/account/social/callback';
    private MockClock $clock;

    /** @return iterable<string, array{SocialProviderType, string, string}> */
    public static function providers(): iterable
    {
        yield 'Google' => [SocialProviderType::Google, 'accounts.google.com', 'openid'];
        yield 'Facebook' => [SocialProviderType::Facebook, 'www.facebook.com', 'public_profile'];
        yield 'GitHub' => [SocialProviderType::GitHub, 'github.com', ''];
    }

    /** @return iterable<array{SocialProviderType}> */
    public static function providerTypes(): iterable
    {
        foreach (SocialProviderType::cases() as $type) {
            yield [$type];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidGoogleTokens(): iterable
    {
        foreach (
            [
                'signature',
                'algorithm',
                'issuer',
                'audience',
                'expired',
                'future',
                'nonce',
                'missing-nonce',
                'missing-iat',
                'missing-exp',
                'unknown-key',
                'invalid-key',
                'wrong-party',
                'multiple-audience',
                'userinfo-substitution',
            ] as $mutation
        ) {
            yield $mutation => [$mutation];
        }
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function invalidConfiguration(): iterable
    {
        yield 'namespace' => ['Older Facebook', self::CALLBACK, 'v24.0'];
        yield 'http' => ['facebook', 'http://calendify.example.invalid/callback', 'v24.0'];
        yield 'credentials' => ['facebook', 'https://user:password@calendify.example.invalid/callback', 'v24.0'];
        yield 'query' => ['facebook', self::CALLBACK . '?continue=evil', 'v24.0'];
        yield 'fragment' => ['facebook', self::CALLBACK . '#token', 'v24.0'];
        yield 'backslash' => ['facebook', 'https://calendify.example.invalid/\\evil', 'v24.0'];
        yield 'missing graph version' => ['facebook', self::CALLBACK, null];
        yield 'invalid graph version' => ['facebook', self::CALLBACK, '../v24.0'];
    }

    /** @return iterable<string, array{mixed, bool, ?bool}> */
    public static function emailClaims(): iterable
    {
        yield 'verified' => [true, true, true];
        yield 'unverified' => [false, true, false];
        yield 'missing verification' => [null, true, null];
        yield 'string is not boolean' => ['true', true, null];
        yield 'missing address' => [true, false, null];
    }

    /** @return iterable<array{int, string, ?bool}> */
    public static function missingGithubEmail(): iterable
    {
        yield [200, '[]', null];
        yield [200, '[{"email":"primary@example.invalid","verified":false,"primary":true}]', false];
        yield [200, '[{"email":"primary@example.invalid","verified":"true","primary":true}]', null];
        yield [403, '{"message":"synthetic scope unavailable"}', null];
        yield [429, '{"message":"synthetic optional email rate limit"}', null];
    }

    #[DataProvider('providers')]
    public function testNativeFactoryUsesExactCallbackCodeStatePkceAndMinimalScopes(
        SocialProviderType $type,
        string $host,
        string $scope,
    ): void {
        $configuration = $this->configuration($type);
        $provider = new LeagueSocialProvider($configuration, $this->clock);
        $authorization = $provider->authorization(self::STATE);
        self::assertSame('older-' . $type->value, $provider->key());
        self::assertSame($host, parse_url($authorization->url(), \PHP_URL_HOST));
        parse_str((string) parse_url($authorization->url(), \PHP_URL_QUERY), $query);
        self::assertSame(self::CALLBACK, $query['redirect_uri']);
        self::assertSame('code', $query['response_type']);
        self::assertSame(self::STATE, $query['state']);
        self::assertSame(self::CLIENT, $query['client_id']);
        self::assertSame($scope, $query['scope']);
        self::assertArrayNotHasKey('client_secret', $query);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $authorization->verifier(), true)), '+/', '-_'), '='),
            $query['code_challenge'],
        );
        self::assertNotSame($authorization->verifier(), $provider->authorization(self::STATE)->verifier());
        if (SocialProviderType::Google === $type) {
            self::assertSame($authorization->nonce(), $query['nonce']);
            self::assertNotSame($authorization->nonce(), $provider->authorization(self::STATE)->nonce());
        }
        $sensitive = $provider->authorization(self::STATE, true);
        parse_str((string) parse_url($sensitive->url(), \PHP_URL_QUERY), $reauthentication);
        if (SocialProviderType::Facebook === $type) {
            self::assertArrayNotHasKey('auth_type', $reauthentication);
        } else {
            self::assertSame('select_account', $reauthentication['prompt']);
        }
    }

    private function configuration(SocialProviderType $type, bool $requestEmail = false): SocialProviderConfiguration
    {
        return new SocialProviderConfiguration(
            'older-' . $type->value, $type, self::CLIENT, self::SECRET,
            self::CALLBACK, SocialProviderType::Facebook === $type ? 'v24.0' : null, $requestEmail,
        );
    }

    #[DataProvider('providerTypes')]
    public function testRealClientExchangeReturnsOnlyTheStableSubjectAndNeverEmailAuthority(SocialProviderType $type,
    ): void {
        $history = [];
        $handler = new MockHandler();
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $provider = new LeagueSocialProvider($this->configuration($type), $this->clock, OAuthHttp::client($stack));
        $authorization = $provider->authorization(self::STATE);
        $token = ['access_token' => 'invented-access-token', 'token_type' => 'Bearer', 'expires_in' => 300];
        $public = '';
        if (SocialProviderType::Google === $type) {
            [$token['id_token'], $public] = $this->idToken($authorization->nonce());
        }
        $handler->append($this->json($token), $this->json([
            'id' => self::SUBJECT,
            'sub' => self::SUBJECT,
            'login' => 'UnrelatedName',
            'email' => 'existing-account@example.invalid',
            'email_verified' => true,
            'roles' => ['administrator'],
            'picture' => 'https://never-fetch.example.invalid/avatar',
        ]));
        if (SocialProviderType::Google === $type) {
            $handler->append($this->json(['synthetic-key' => $public]));
        }
        $identity = $provider->identity('invented-auth-code', $authorization);
        self::assertSame('older-' . $type->value, $identity->provider);
        self::assertSame(self::SUBJECT, $identity->subject());
        self::assertSame(['provider'], array_keys(get_object_vars($identity)));
        self::assertIsArray($history);
        self::assertCount(SocialProviderType::Google === $type ? 3 : 2, $history);
        self::assertArrayHasKey(0, $history);
        self::assertArrayHasKey(1, $history);
        $exchange = $history[0]['request'];
        self::assertSame('https', $exchange->getUri()->getScheme());
        self::assertSame('POST', $exchange->getMethod());
        parse_str((string) $exchange->getBody(), $body);
        self::assertSame('authorization_code', $body['grant_type']);
        self::assertSame('invented-auth-code', $body['code']);
        self::assertSame(self::CALLBACK, $body['redirect_uri']);
        self::assertSame($authorization->verifier(), $body['code_verifier']);
        self::assertSame(self::SECRET, $body['client_secret']);
        foreach ($history as $request) {
            self::assertSame(ProductMetadata::userAgent(), $request['request']->getHeaderLine('User-Agent'));
            self::assertFalse($request['options']['allow_redirects']);
            self::assertTrue($request['options']['verify']);
            self::assertSame(5.0, $request['options']['timeout']);
            self::assertSame('', $request['options']['proxy']);
        }
        if (SocialProviderType::Facebook === $type) {
            parse_str($history[1]['request']->getUri()->getQuery(), $profile);
            self::assertSame('id', $profile['fields']);
            self::assertSame(hash_hmac('sha256', 'invented-access-token', self::SECRET), $profile['appsecret_proof']);
        }
        if (SocialProviderType::Google === $type) {
            self::assertArrayHasKey(2, $history);
            self::assertSame('https://www.googleapis.com/oauth2/v1/certs', (string) $history[2]['request']->getUri());
        }
    }

    /** @param non-empty-string $subject
     * @param array<non-empty-string, mixed> $claims
     *
     * @return array{string, string}
     */
    private function idToken(
        string $nonce,
        string $mutation = '',
        string $subject = self::SUBJECT,
        array $claims = [],
    ): array {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $public = $details['key'];
        $configuration = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText($private),
            InMemory::plainText($public),
        );
        $builder = $configuration
            ->builder()->withHeader(
                'kid',
                match ($mutation) {
                    'unknown-key' => 'other-key',
                    'invalid-key' => '../../untrusted',
                    default => 'synthetic-key',
                },
            )
            ->issuedBy('issuer' === $mutation ? 'https://other.example.invalid' : 'https://accounts.google.com')
            ->permittedFor('audience' === $mutation ? 'other-client' : self::CLIENT)->relatedTo($subject);
        if ('multiple-audience' === $mutation) {
            $builder = $builder->permittedFor('other-client');
        }
        if ('missing-iat' !== $mutation) {
            $builder = $builder->issuedAt(
                $this->clock
                    ->now()->modify('future' === $mutation ? '+5 minutes' : '-10 minutes'),
            );
        }
        if ('missing-exp' !== $mutation) {
            $builder = $builder->expiresAt(
                $this->clock
                    ->now()->modify('expired' === $mutation ? '-1 minute' : '+1 hour'),
            );
        }
        if ('missing-nonce' !== $mutation) {
            $builder = $builder->withClaim('nonce', 'nonce' === $mutation ? str_repeat('x', 43) : $nonce);
        }
        if ('wrong-party' === $mutation) {
            $builder = $builder->withClaim('azp', 'other-client');
        }
        foreach ($claims as $name => $value) {
            $builder = $builder->withClaim($name, $value);
        }
        $wire = $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();
        if ('signature' === $mutation) {
            $parts = explode('.', $wire);
            $parts[2] = substr_replace($parts[2], 'A' === $parts[2][0] ? 'B' : 'A', 0, 1);
            $wire = implode('.', $parts);
        }
        if ('algorithm' === $mutation) {
            $parts = explode('.', $wire);
            $parts[0] = rtrim(strtr(base64_encode('{"alg":"HS256","kid":"synthetic-key"}'), '+/', '-_'), '=');
            $wire = implode('.', $parts);
        }

        if ('certificate' === $mutation) {
            $request = openssl_csr_new(['commonName' => 'Synthetic Calendify OAuth test'], $key);
            self::assertInstanceOf(OpenSSLCertificateSigningRequest::class, $request);
            $certificate = openssl_csr_sign($request, null, $key, 1);
            self::assertNotFalse($certificate);
            self::assertTrue(openssl_x509_export($certificate, $public));
        }

        return [$wire, $public];
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidGoogleTokens')]
    public function testGoogleRejectsInvalidSignaturesClaimsNonceKeysAndUserinfoSubstitution(string $mutation): void
    {
        $handler = new MockHandler();
        $provider = new LeagueSocialProvider(
            $this->configuration(SocialProviderType::Google), $this->clock,
            OAuthHttp::client(HandlerStack::create($handler)),
        );
        $authorization = $provider->authorization(self::STATE);
        [$wire, $public] = $this->idToken($authorization->nonce(), $mutation);
        $handler->append(
            $this->json(
                [
                    'access_token' => 'invented-access-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 300,
                    'id_token' => $wire,
                ],
            ),
            $this->json(['sub' => 'userinfo-substitution' === $mutation ? '99999999' : self::SUBJECT]),
            $this->json(['synthetic-key' => $public]),
        );
        $this->refused(fn() => $provider->identity('invented-auth-code', $authorization));
    }

    private function refused(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected an opaque provider refusal.');
        } catch (DomainException $error) {
            self::assertSame('social.provider_failed', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    public function testGooglePreservesCaseSensitiveNonNumericSubjectAndVerifiesAnX509Certificate(): void
    {
        $subject = 'Stable.Subject-Alpha_123';
        $handler = new MockHandler();
        $provider = new LeagueSocialProvider(
            $this->configuration(SocialProviderType::Google), $this->clock,
            OAuthHttp::client(HandlerStack::create($handler)),
        );
        $authorization = $provider->authorization(self::STATE);
        [$wire, $certificate] = $this->idToken($authorization->nonce(), 'certificate', $subject);
        self::assertStringContainsString('BEGIN CERTIFICATE', $certificate);
        $handler->append(
            $this->json(
                [
                    'access_token' => 'invented-access-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 300,
                    'id_token' => $wire,
                ],
            ),
            $this->json(['sub' => $subject]),
            $this->json(['synthetic-key' => $certificate]),
        );
        self::assertSame($subject, $provider->identity('invented-auth-code', $authorization)->subject());
    }

    public function testGitHubWithHiddenEmailNeedsNoPrivateEmailRequestOrPermission(): void
    {
        $handler = new MockHandler(
            [
                $this->json(['access_token' => 'invented-access-token']),
                $this->json(['id' => self::SUBJECT, 'email' => null]),
            ],
        );
        $provider = new LeagueSocialProvider(
            $this->configuration(SocialProviderType::GitHub), $this->clock,
            OAuthHttp::client(HandlerStack::create($handler)),
        );
        $authorization = $provider->authorization(self::STATE);
        self::assertSame(self::SUBJECT, $provider->identity('invented-auth-code', $authorization)->subject());
        self::assertSame(0, $handler->count());
    }

    public function testUnknownProviderErrorsOversizedBodiesAndRedirectsDoNotExposeSecretsOrFollowLocations(): void
    {
        foreach (
            [
                new Response(400, ['Content-Type' => 'application/json'], '{"error":"invented-secret-error"}'),
                new Response(302, ['Location' => 'https://never-fetch.example.invalid/secret']),
                new Response(200, ['Content-Type' => 'application/json'], str_repeat('x', 65537)),
            ] as $response
        ) {
            $history = [];
            $stack = HandlerStack::create(new MockHandler([$response]));
            $stack->push(Middleware::history($history));
            $provider = new LeagueSocialProvider(
                $this->configuration(SocialProviderType::GitHub),
                $this->clock,
                OAuthHttp::client($stack),
            );
            $authorization = $provider->authorization(self::STATE);
            $this->refused(fn() => $provider->identity('invented-auth-code', $authorization));
            self::assertIsArray($history);
            self::assertLessThanOrEqual(1, \count($history));
        }
    }

    public function testPrivateConfigurationAndExchangeValuesDoNotRevealInDebugOrJson(): void
    {
        $configuration = $this->configuration(SocialProviderType::Google);
        $authorization = (new LeagueSocialProvider($configuration, $this->clock))->authorization(self::STATE);
        $identity = new ProviderIdentity('older-google', self::SUBJECT);
        ob_start();
        var_dump($configuration, $authorization, $identity);
        $debug = (string) ob_get_clean();
        foreach (
            [
                self::SECRET,
                self::CLIENT,
                self::STATE,
                $authorization->nonce(),
                $authorization->verifier(),
                self::SUBJECT,
            ] as $secret
        ) {
            self::assertStringNotContainsString($secret, $debug);
        }
        self::assertSame('{}', json_encode($authorization, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::SECRET, json_encode($configuration, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::SUBJECT, json_encode($identity, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidConfiguration')]
    public function testUntrustedOrAmbiguousConfigurationIsRejected(string $key, string $callback, ?string $graph): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SocialProviderConfiguration(
            $key,
            SocialProviderType::Facebook,
            self::CLIENT,
            self::SECRET,
            $callback,
            $graph,
        );
    }

    #[DataProvider('emailClaims')]
    public function testGoogleEmailComesOnlyFromValidatedSignedClaims(
        mixed $verified,
        bool $hasAddress,
        ?bool $expected,
    ): void {
        $handler = new MockHandler();
        $provider = new LeagueSocialProvider(
            $this->configuration(SocialProviderType::Google, true),
            $this->clock,
            OAuthHttp::client(HandlerStack::create($handler)),
        );
        $authorization = $provider->authorization(self::STATE);
        parse_str((string) parse_url($authorization->url(), \PHP_URL_QUERY), $parameters);
        self::assertSame('openid email', $parameters['scope']);
        $claims = $hasAddress ? ['email' => 'signed-contact@example.invalid'] : [];
        if (null !== $verified) {
            $claims['email_verified'] = $verified;
        }
        [$token, $key] = $this->idToken($authorization->nonce(), claims: $claims);
        $handler->append($this->json(['access_token' => 'invented-access-token', 'id_token' => $token]),
            $this->json(
                ['sub' => self::SUBJECT, 'email' => 'untrusted-userinfo@example.invalid', 'email_verified' => true],
            ),
            $this->json(['synthetic-key' => $key]));
        $identity = $provider->identity('invented-auth-code', $authorization);
        self::assertSame(self::SUBJECT, $identity->subject());
        self::assertSame($expected, $identity->emailEvidence()?->verified());
        self::assertSame($hasAddress ? 'signed-contact@example.invalid' : null, $identity->emailEvidence()?->address());
        self::assertSame('google_id_token', $identity->emailEvidence()?->source());
        self::assertSame('{"provider":"older-google"}', json_encode($identity, \JSON_THROW_ON_ERROR));
    }

    public function testGithubEmailPermissionUsesVerifiedPrimaryApiEvidenceRatherThanPublicProfile(): void
    {
        $history = [];
        $handler = new MockHandler([
            $this->json(['access_token' => 'invented-access-token']),
            $this->json(['id' => self::SUBJECT, 'email' => 'untrusted-public@example.invalid', 'email_verified' => true],
            ),
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                '[{"email":"secondary@example.invalid","verified":true,"primary":false},{"email":"primary@example.invalid","verified":true,"primary":true}]',
            ),
        ]);
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $provider = new LeagueSocialProvider(
            $this->configuration(SocialProviderType::GitHub, true),
            $this->clock,
            OAuthHttp::client($stack),
        );
        $authorization = $provider->authorization(self::STATE);
        parse_str((string) parse_url($authorization->url(), \PHP_URL_QUERY), $parameters);
        self::assertSame('user:email', $parameters['scope']);
        $identity = $provider->identity('invented-auth-code', $authorization);
        $evidence = $identity->emailEvidence();
        self::assertNotNull($evidence);
        self::assertSame('primary@example.invalid', $evidence->address());
        self::assertTrue($evidence->verified());
        self::assertSame('github_email_api', $evidence->source());
        self::assertIsArray($history);
        self::assertCount(3, $history);
        self::assertArrayHasKey(2, $history);
        self::assertSame('https://api.github.com/user/emails?per_page=100', (string) $history[2]['request']->getUri());
        self::assertSame('Bearer invented-access-token', $history[2]['request']->getHeaderLine('Authorization'));
    }

    #[DataProvider('missingGithubEmail')]
    public function testGithubAbsentPermissionOrUnverifiedPrimaryNeverManufacturesVerification(
        int $status,
        string $response,
        ?bool $expected,
    ): void {
        $handler = new MockHandler([
            $this->json(['access_token' => 'invented-access-token']),
            $this->json(['id' => self::SUBJECT]),
            new Response($status, ['Content-Type' => 'application/json'], $response),
        ]);
        $provider = new LeagueSocialProvider(
            $this->configuration(SocialProviderType::GitHub, true),
            $this->clock,
            OAuthHttp::client(HandlerStack::create($handler)),
        );
        $identity = $provider->identity('invented-auth-code', $provider->authorization(self::STATE));
        self::assertSame(self::SUBJECT, $identity->subject());
        self::assertSame($expected, $identity->emailEvidence()?->verified());
    }

    public function testFacebookEmailCollectionRemainsUnavailableUntilItsVerificationContractIsQualified(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('social.email_evidence_unavailable');
        $this->configuration(SocialProviderType::Facebook, true);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-01 12:00:00 UTC');
    }
}
