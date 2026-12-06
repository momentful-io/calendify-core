<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderAuthorization;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use Calendify\Core\Module\Accounts\Social\OAuth\KnpSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\OAuthHttp;
use DomainException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use KnpU\OAuth2ClientBundle\Client\OAuth2Client;
use KnpU\OAuth2ClientBundle\Client\OAuth2PKCEClient;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SocialBrowserProviderTest extends TestCase
{
    private const STATE = 'sssssssssssssssssssssssssssssssssssssssssss';
    private const CODE = 'invented-code';
    private const SUBJECT = '123456789012345678901';
    private const CALLBACK = 'https://calendify.example.invalid/social/callback';
    private RequestStack $requests;
    private Session $session;
    private MockClock $clock;

    /** @return iterable<array{SocialProviderType}> */
    public static function providers(): iterable
    {
        foreach (SocialProviderType::cases() as $type) {
            yield [$type];
        }
    }

    #[DataProvider('providers')]
    public function testActualKnpPkceSurvivesNewRequestAndProviderInstanceAndReturnsTheSameStableIdentity(
        SocialProviderType $type,
    ): void {
        $handler = new MockHandler();
        $history = [];
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $http = OAuthHttp::client($stack);
        $configuration = $this->configuration($type);
        $start = new KnpSocialProvider($configuration, $this->requests, $this->clock);
        $authorization = $start->authorization(self::STATE);
        parse_str((string) parse_url($authorization->url(), \PHP_URL_QUERY), $query);
        self::assertSame(self::CALLBACK, $query['redirect_uri']);
        self::assertSame(self::STATE, $query['state']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $authorization->verifier(), true)), '+/', '-_'), '='),
            $query['code_challenge'],
        );
        self::assertSame(128, \strlen($authorization->verifier()));
        $this->request(['code' => self::CODE, 'state' => self::STATE, 'scope' => 'ignored-provider-response-field']);
        $callback = new KnpSocialProvider($configuration, $this->requests, $this->clock, http: $http);
        $pending = $callback->pendingAuthorization();
        self::assertSame($authorization->nonce(), $pending->nonce());
        self::assertSame($authorization->verifier(), $pending->verifier());
        $token = ['access_token' => 'invented-access-token', 'token_type' => 'Bearer', 'expires_in' => 300];
        $certificate = '';
        if (SocialProviderType::Google === $type) {
            [$token['id_token'], $certificate] = $this->googleToken($pending->nonce());
        }
        $handler->append($this->json($token), $this->json([
            'id' => self::SUBJECT,
            'sub' => self::SUBJECT,
            'email' => 'unrelated-account@example.invalid',
            'roles' => ['administrator'],
        ]));
        if (SocialProviderType::Google === $type) {
            $handler->append($this->json(['synthetic-key' => $certificate]));
        }
        $identity = $callback->identity(self::CODE, $pending);
        self::assertSame('stable-' . $type->value, $identity->provider);
        self::assertSame(self::SUBJECT, $identity->subject());
        self::assertIsArray($history);
        self::assertCount(SocialProviderType::Google === $type ? 3 : 2, $history);
        self::assertArrayHasKey(0, $history);
        parse_str((string) $history[0]['request']->getBody(), $body);
        self::assertSame($authorization->verifier(), $body['code_verifier']);
        self::assertSame(self::CODE, $body['code']);
        self::assertSame(self::CALLBACK, $body['redirect_uri']);
        $this->emptyState();
        $this->refused(fn() => $callback->identity(self::CODE, $pending));
        self::assertCount(SocialProviderType::Google === $type ? 3 : 2, $history);
        self::assertStringNotContainsString('invented-access-token', serialize($this->session->all()));
        self::assertStringNotContainsString('unrelated-account@example.invalid', serialize($this->session->all()));
    }

    private function configuration(
        SocialProviderType $type,
        ?string $key = null,
        bool $requestEmail = false,
    ): SocialProviderConfiguration {
        return new SocialProviderConfiguration(
            $key ?? 'stable-' . $type->value, $type, 'synthetic-client', 'synthetic-secret', self::CALLBACK,
            SocialProviderType::Facebook === $type ? 'v24.0' : null, $requestEmail,
        );
    }

    /** @return array{string, string} */
    private function googleToken(string $nonce): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $configuration = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText($private),
            InMemory::plainText($details['key']),
        );
        $token = $configuration
            ->builder()->withHeader('kid', 'synthetic-key')->issuedBy('https://accounts.google.com')->permittedFor(
                'synthetic-client',
            )
            ->relatedTo(self::SUBJECT)->issuedAt($this->clock->now())->expiresAt(
                $this->clock
                    ->now()->modify('+1 hour'),
            )->withClaim('nonce', $nonce)
            ->getToken($configuration->signer(), $configuration->signingKey())->toString();

        return [$token, $details['key']];
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    private function emptyState(): void
    {
        self::assertFalse($this->session->has(OAuth2Client::OAUTH2_SESSION_STATE_KEY));
        self::assertFalse($this->session->has(OAuth2PKCEClient::VERIFIER_KEY));
        self::assertFalse($this->session->has('calendify.social.provider_flow'));
    }

    private function refused(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected opaque refusal.');
        } catch (DomainException $error) {
            self::assertSame('social.provider_failed', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    public function testSignupAdmissionIsBoundToTheExactProtectedExchangeAndCannotBeAddedToSignin(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $provider = new KnpSocialProvider(
            $this->configuration(SocialProviderType::GitHub), $this->requests, $this->clock,
            http: OAuthHttp::client(HandlerStack::create($handler)),
        );
        $plain = $provider->authorization(self::STATE);
        self::assertFalse($plain->signupAdmitted());
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $forged = new ProviderAuthorization($plain->url(), $plain->verifier(), $plain->nonce(), false, true);
        $this->refused(fn() => $provider->identity(self::CODE, $forged));
        self::assertFalse($provider->pendingAuthorization()->signupAdmitted());
        $admitted = $provider->authorizationForSignup(self::STATE);
        self::assertTrue($admitted->signupAdmitted());
        self::assertTrue($provider->pendingAuthorization()->signupAdmitted());
        self::assertSame(self::SUBJECT, $provider->identity(self::CODE, $provider->pendingAuthorization())->subject());
        $this->emptyState();
        $this->refused(fn() => $provider->identity(self::CODE, $admitted));
    }

    #[DataProvider('providers')]
    public function testAccountProofTransportRetainsOnlyItsExactOpaqueIntentAndRequestsIdentityOnly(
        SocialProviderType $type,
    ): void {
        $intent = ProviderReauthenticationToken::issue()->reveal();
        $provider = new KnpSocialProvider(
            $this->configuration($type, requestEmail: SocialProviderType::Facebook !== $type),
            $this->requests,
            $this->clock,
        );
        $authorization = $provider->authorizationForAccount(self::STATE, $intent);
        self::assertTrue($authorization->reauthentication());
        self::assertFalse($authorization->signupAdmitted());
        self::assertSame($intent, $authorization->accountIntent());
        parse_str((string) parse_url($authorization->url(), \PHP_URL_QUERY), $parameters);
        self::assertSame(
            match ($type) {
                SocialProviderType::Google => 'openid',
                SocialProviderType::Facebook => 'public_profile',
                SocialProviderType::GitHub => '',
            },
            $parameters['scope'],
        );
        self::assertStringNotContainsString($intent, $authorization->url());
        $entry = $this->session->get('calendify.social.provider_flow');
        self::assertIsArray($entry);
        self::assertSame(4, $entry['schema']);
        self::assertSame($intent, $entry['accountIntent']);
        foreach (['actor', 'account', 'subject', 'email', 'password', 'profile'] as $private) {
            self::assertArrayNotHasKey($private, $entry);
        }
        self::assertSame($intent, $provider->pendingAuthorization()->accountIntent());
    }

    public function testAccountIntentCannotBeReplacedAndProofIgnoresOptionalPrivateEmailProfile(): void
    {
        $handler = new MockHandler([
            $this->json(['access_token' => 'invented-access-token']),
            $this->json(
                ['id' => self::SUBJECT, 'email' => 'untrusted-contact@example.invalid', 'email_verified' => true],
            ),
        ]);
        $provider = new KnpSocialProvider(
            $this->configuration(SocialProviderType::GitHub, requestEmail: true), $this->requests, $this->clock,
            http: OAuthHttp::client(HandlerStack::create($handler)),
        );
        $intent = ProviderReauthenticationToken::issue()->reveal();
        $authorization = $provider->authorizationForAccount(self::STATE, $intent);
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $replaced = new ProviderAuthorization(
            $authorization->url(), $authorization->verifier(), '', true, false,
            ProviderReauthenticationToken::issue()->reveal(),
        );
        $this->refused(fn() => $provider->identity(self::CODE, $replaced));
        self::assertSame($intent, $provider->pendingAuthorization()->accountIntent());
        $identity = $provider->identity(self::CODE, $provider->pendingAuthorization());
        self::assertSame(self::SUBJECT, $identity->subject());
        self::assertNull($identity->emailEvidence());
        self::assertCount(0, $handler);
        $this->emptyState();
    }

    public function testForeignStateBrowserProviderAndAlteredContextCannotConsumeTheCurrentOwnersFlow(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $provider = $this->service($handler);
        $authorization = $provider->authorization(self::STATE);
        $this->request(['code' => self::CODE, 'state' => str_repeat('x', 43)]);
        $this->refused(fn() => $provider->identity(self::CODE, $authorization));
        self::assertSame($authorization->verifier(), $provider->pendingAuthorization()->verifier());
        self::assertSame(2, $handler->count());
        $ownerSession = $this->session;
        $this->session = new Session(new MockArraySessionStorage());
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $this->refused(fn() => $provider->identity(self::CODE, $authorization));
        self::assertSame(2, $handler->count());
        $this->session = $ownerSession;
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $other = $this->service($handler, 'other-provider');
        $this->refused(fn() => $other->identity(self::CODE, $authorization));
        foreach (
            [
                new ProviderAuthorization($authorization->url() . '&foreign=1', $authorization->verifier()),
                new ProviderAuthorization($authorization->url(), str_repeat('x', 128)),
                new ProviderAuthorization($authorization->url(), $authorization->verifier(), 'foreign-nonce'),
            ] as $foreign
        ) {
            $this->refused(fn() => $provider->identity(self::CODE, $foreign));
        }
        self::assertSame(2, $handler->count());
        self::assertSame(self::SUBJECT, $provider->identity(self::CODE, $provider->pendingAuthorization())->subject());
        $this->emptyState();
    }

    private function service(MockHandler $handler, string $key = 'stable-github'): SocialBrowserProvider
    {
        return new KnpSocialProvider(
            $this->configuration(SocialProviderType::GitHub, $key), $this->requests, $this->clock,
            http: OAuthHttp::client(HandlerStack::create($handler)),
        );
    }

    public function testNewStartReplacesOldBrowserFlowAndItsLateCallbackCannotDestroyTheNewFlow(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $provider = $this->service($handler);
        $old = $provider->authorization(self::STATE);
        $newState = str_repeat('x', 43);
        $new = $provider->authorization($newState);
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $this->refused(fn() => $provider->identity(self::CODE, $old));
        self::assertSame($new->verifier(), $provider->pendingAuthorization()->verifier());
        self::assertSame(2, $handler->count());
        $this->request(['code' => self::CODE, 'state' => $newState]);
        self::assertSame(self::SUBJECT, $provider->identity(self::CODE, $new)->subject());
        $this->emptyState();
    }

    public function testReauthenticationContextCannotBeReplacedWithASigninContext(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $provider = $this->service($handler);
        $authorization = $provider->authorization(self::STATE, true);
        self::assertTrue($authorization->reauthentication());
        self::assertTrue($provider->pendingAuthorization()->reauthentication());
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $this->refused(
            fn() => $provider->identity(
                self::CODE,
                new ProviderAuthorization($authorization->url(), $authorization->verifier(), $authorization->nonce()),
            ),
        );
        self::assertSame(2, $handler->count());
        self::assertSame(self::SUBJECT, $provider->identity(self::CODE, $provider->pendingAuthorization())->subject());
        $this->emptyState();
    }

    public function testChangedAppCallbackProviderTypeOrDeliveryChannelCannotConsumeTheOwnersFlow(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $owner = $this->service($handler);
        $authorization = $owner->authorization(self::STATE);
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        foreach (
            [
                [SocialProviderType::GitHub, 'different-app', self::CALLBACK, 'native'],
                [SocialProviderType::GitHub, 'synthetic-client', self::CALLBACK . '/different', 'native'],
                [SocialProviderType::Google, 'synthetic-client', self::CALLBACK, 'native'],
                [SocialProviderType::GitHub, 'synthetic-client', self::CALLBACK, 'api'],
                [SocialProviderType::GitHub, 'synthetic-client', self::CALLBACK, 'native.sensitive'],
            ] as [$type, $client, $callback, $context]
        ) {
            $configuration = new SocialProviderConfiguration(
                'stable-github',
                $type,
                $client,
                'synthetic-secret',
                $callback,
            );
            $foreign = new KnpSocialProvider(
                $configuration, $this->requests, $this->clock,
                http: OAuthHttp::client(HandlerStack::create($handler)), context: $context,
            );
            try {
                $foreign->pendingAuthorization();
                self::fail('Expected a foreign context refusal.');
            } catch (DomainException $error) {
                self::assertSame('social.invalid_state', $error->getMessage());
            }
            $this->refused(fn() => $foreign->identity(self::CODE, $authorization));
            self::assertSame(2, $handler->count());
            self::assertSame($authorization->verifier(), $owner->pendingAuthorization()->verifier());
        }
        self::assertSame(self::SUBJECT, $owner->identity(self::CODE, $owner->pendingAuthorization())->subject());
        $this->emptyState();
    }

    public function testValidatedPostParametersWorkAndAmbiguousOrUnsupportedTransportCannotConsumeTheFlow(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $provider = $this->service($handler);
        $authorization = $provider->authorization(self::STATE);
        foreach (
            [
                ['POST', ['state' => self::STATE], ['code' => self::CODE, 'state' => self::STATE]],
                ['GET', ['code' => self::CODE, 'state' => self::STATE], ['state' => self::STATE]],
                ['DELETE', ['code' => self::CODE, 'state' => self::STATE], []],
            ] as [$method, $query, $form]
        ) {
            $request = Request::create(self::CALLBACK, $method);
            $request->query->replace($query);
            $request->request->replace($form);
            $request->setSession($this->session);
            $this->requests->pop();
            $this->requests->push($request);
            $this->refused(fn() => $provider->identity(self::CODE, $authorization));
            self::assertSame(2, $handler->count());
            self::assertSame($authorization->verifier(), $provider->pendingAuthorization()->verifier());
        }
        $request = Request::create(self::CALLBACK, 'POST', ['code' => self::CODE, 'state' => self::STATE]);
        $request->setSession($this->session);
        $this->requests->pop();
        $this->requests->push($request);
        self::assertSame(self::SUBJECT, $provider->identity(self::CODE, $provider->pendingAuthorization())->subject());
        $this->emptyState();
    }

    public function testOldUnboundStateRequiresAFreshStartAndInvalidDeliveryContextIsRejected(): void
    {
        $handler = new MockHandler(
            [$this->json(['access_token' => 'invented-access-token']), $this->json(['id' => self::SUBJECT])],
        );
        $provider = $this->service($handler);
        $old = $provider->authorization(self::STATE);
        $entry = $this->session->get('calendify.social.provider_flow');
        self::assertIsArray($entry);
        $entry['schema'] = 1;
        unset($entry['binding']);
        $this->session->set('calendify.social.provider_flow', $entry);
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $this->refused(fn() => $provider->identity(self::CODE, $old));
        self::assertSame(2, $handler->count());
        $fresh = $provider->authorization(self::STATE);
        self::assertSame(self::SUBJECT, $provider->identity(self::CODE, $fresh)->subject());
        $this->emptyState();
        $this->expectException(InvalidArgumentException::class);
        new KnpSocialProvider(
            $this->configuration(SocialProviderType::GitHub),
            $this->requests,
            $this->clock,
            context: 'Invalid context',
        );
    }

    public function testExactExpiryBackwardClockProviderFailureAndDenialAreClosedAndConsumed(): void
    {
        $handler = new MockHandler([$this->json(['error' => 'invented-secret-diagnostic'])]);
        $provider = $this->service($handler);
        $expired = $provider->authorization(self::STATE);
        $this->clock->sleep(300);
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $this->refused(fn() => $provider->identity(self::CODE, $expired));
        $this->emptyState();
        self::assertSame(1, $handler->count());
        $future = $provider->authorization(self::STATE);
        $this->clock->modify('-1 second');
        $this->refused(fn() => $provider->identity(self::CODE, $future));
        $this->emptyState();
        self::assertSame(1, $handler->count());
        $failed = $provider->authorization(self::STATE);
        $this->refused(fn() => $provider->identity(self::CODE, $failed));
        $this->emptyState();
        self::assertSame(0, $handler->count());
        $denied = $provider->authorization(self::STATE);
        $this->request(['state' => self::STATE, 'error' => 'access_denied']);
        $this->refused(fn() => $provider->identity('', $denied));
        $this->emptyState();
    }

    public function testUnprotectedRequestCannotWriteAFlowAndInvalidGoogleTokenCannotReturnAnIdentity(): void
    {
        $handler = new MockHandler();
        $provider = $this->service($handler);
        $request = Request::create('http://calendify.example.invalid/social/callback');
        $request->setSession($this->session);
        $this->requests->pop();
        $this->requests->push($request);
        try {
            $provider->authorization(self::STATE);
            self::fail('Expected HTTPS refusal.');
        } catch (DomainException $error) {
            self::assertSame('social.protected_request_required', $error->getMessage());
        }
        $this->emptyState();
        self::assertSame(0, $handler->count());
        $this->request([]);
        $google = new KnpSocialProvider(
            $this->configuration(SocialProviderType::Google), $this->requests, $this->clock,
            http: OAuthHttp::client(HandlerStack::create($handler)),
        );
        $authorization = $google->authorization(self::STATE);
        $handler->append($this->json(['access_token' => 'invented-access-token', 'id_token' => 'invalid-token']),
            $this->json(['sub' => self::SUBJECT]));
        $this->request(['code' => self::CODE, 'state' => self::STATE]);
        $this->refused(fn() => $google->identity(self::CODE, $authorization));
        $this->emptyState();
    }

    protected function setUp(): void
    {
        $this->requests = new RequestStack();
        $this->session = new Session(new MockArraySessionStorage());
        $this->clock = new MockClock('2026-11-01 12:00:00 UTC');
        $this->request([]);
    }

    /** @param array<string, string> $query */
    private function request(array $query): void
    {
        $request = Request::create(self::CALLBACK, parameters: $query);
        $request->setSession($this->session);
        $this->requests->pop();
        $this->requests->push($request);
    }
}
