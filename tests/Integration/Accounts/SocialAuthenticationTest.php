<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaMedia;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Module\Accounts\Configuration\CaptchaConfiguration;
use Calendify\Core\Module\Accounts\Configuration\RegistrationConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Social\OAuth\KnpSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\LeagueSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\OAuthHttp;
use Calendify\Core\Module\Accounts\Social\SocialLoginWorkflow;
use Calendify\Core\Tests\Fixtures\Accounts\CaptchaServices as CaptchaFactory;
use Calendify\Core\Tests\Fixtures\Accounts\InProcessSocialBrowser;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SocialAuthenticationTest extends TestCase
{
    private const SUBJECT = '123456789012345678901';
    private const CODE = 'invented-code';
    private Connection $connection;
    private TestAccounts $accounts;
    private string $owner;
    private RequestStack $requests;
    private Session $session;
    private RecordingOperationLogger $logs;

    public function testActualKnpAndNativeProtocolReplacementPreservesAllAccountDetailsAndExistingLinks(): void
    {
        $before = $this->details();
        $knp = $this->operation($this->knp());
        self::assertSame(['stable-github'], $knp->configured());
        $url = $knp->begin('stable-github', $this->accounts->address);
        $this->arrive($url);
        $first = $knp->complete('stable-github', self::CODE, $this->accounts->address);
        self::assertSame($before, $this->details());
        $protocol = new LeagueSocialProvider(
            $this->configuration(),
            $this->accounts->clock,
            OAuthHttp::client(HandlerStack::create($this->responses())),
        );
        $replacement = $this->operation(new InProcessSocialBrowser($protocol, $this->accounts->clock));
        $otherUrl = $replacement->begin('stable-github', $this->accounts->address);
        self::assertNotSame($url, $otherUrl);
        $second = $replacement->complete('stable-github', self::CODE, $this->accounts->address);
        self::assertSame((string) $first->id, (string) $second->id);
        self::assertSame($first->securityVersion, $second->securityVersion);
        self::assertNull($second->sessionFamily);
        self::assertNull($second->clientCredential);
        self::assertSame($before, $this->details());
        self::assertCount(1, $this->accounts->mail->messages);
        $audit = $this->logs->events();
        $text = json_encode($audit, \JSON_THROW_ON_ERROR);
        foreach (
            [
                self::SUBJECT,
                self::CODE,
                'synthetic-secret',
                'social-owner@example.invalid',
                'invented-access-token',
            ] as $private
        ) {
            self::assertStringNotContainsString($private, $text);
        }
    }

    /** @return array<string, mixed> */
    private function details(): array
    {
        return [
            'account' => $this->connection->fetchAssociative('SELECT * FROM account WHERE id=?', [$this->owner]),
            'roles' => $this->connection->fetchAllAssociative(
                'SELECT * FROM role_assignment WHERE account_id=? ORDER BY id',
                [$this->owner],
            ),
            'identities' => $this->connection->fetchAllAssociative(
                'SELECT * FROM social_identity WHERE account_id=? ORDER BY id',
                [$this->owner],
            ),
        ];
    }

    private function operation(SocialBrowserProvider $provider): SocialAuthenticationInterface
    {
        return (new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->socialAuthentication([$provider]);
    }

    private function knp(
        string $namespace = 'stable-github',
        string $subject = self::SUBJECT,
        bool $requestEmail = false,
    ): SocialBrowserProvider {
        return new KnpSocialProvider(
            $this->configuration($namespace, $requestEmail), $this->requests, $this->accounts->clock,
            http: OAuthHttp::client(HandlerStack::create($this->responses($subject, $requestEmail))),
        );
    }

    private function configuration(
        string $namespace = 'stable-github',
        bool $requestEmail = false,
    ): SocialProviderConfiguration {
        return new SocialProviderConfiguration(
            $namespace,
            SocialProviderType::GitHub,
            'synthetic-client',
            'synthetic-secret',
            'https://calendify.example.invalid/social/callback',
            requestEmail: $requestEmail,
        );
    }

    private function responses(string $subject = self::SUBJECT, bool $requestEmail = false): MockHandler
    {
        $handler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"invented-access-token"}'),
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(['id' => $subject, 'email' => 'social-owner@example.invalid'], \JSON_THROW_ON_ERROR),
            ),
        ]);
        if ($requestEmail) {
            $handler->append(
                new Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    '[{"email":"verified-primary@example.invalid","primary":true,"verified":true}]',
                ),
            );
        }

        return $handler;
    }

    private function arrive(string $url): void
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parameters);
        self::assertIsString($parameters['state']);
        $this->request(['state' => $parameters['state'], 'code' => self::CODE]);
    }

    public function testDifferentSubjectOrNamespaceCannotMatchTheExistingAccountByEmail(): void
    {
        foreach ([['stable-github', '999999999'], ['another-github', self::SUBJECT]] as [$namespace, $subject]) {
            $before = $this->details();
            $operation = $this->operation($this->knp($namespace, $subject));
            $url = $operation->begin($namespace, $this->accounts->address);
            $this->arrive($url);
            $this->denied(fn() => $operation->complete($namespace, self::CODE, $this->accounts->address),
                'authentication.invalid');
            self::assertSame($before, $this->details());
        }
    }

    private function denied(callable $work, string $expected): void
    {
        try {
            $work();
            self::fail('Expected current Core denial.');
        } catch (DomainException $failure) {
            self::assertSame($expected, $failure->getMessage());
        }
    }

    public function testCurrentBlockedPendingAndServiceAccountsCannotUseAnAuthenticProviderIdentity(): void
    {
        foreach (
            [
                ['user', 'blocked', '2026-10-25 12:00:00', 'authentication.blocked'],
                ['user', 'pending', null, 'authentication.not_active'],
                ['integration', 'active', '2026-10-25 12:00:00', 'authentication.invalid'],
            ] as [$kind, $state, $activated, $expected]
        ) {
            $operation = $this->operation($this->knp());
            $url = $operation->begin('stable-github', $this->accounts->address);
            $this->connection->update(
                'account',
                [
                    'kind' => $kind,
                    'state' => $state,
                    'activated_at' => $activated,
                    'pending_until' => 'pending' === $state ? '2026-10-26 12:00:00' : null,
                ],
                ['id' => $this->owner],
            );
            $this->arrive($url);
            $this->denied(fn() => $operation->complete('stable-github', self::CODE, $this->accounts->address),
                $expected,
            );
        }
    }

    public function testReplayedBrowserProofAndReauthenticationContextCannotBecomeSignin(): void
    {
        $provider = $this->knp();
        $operation = $this->operation($provider);
        $url = $operation->begin('stable-github', $this->accounts->address);
        $this->arrive($url);
        $operation->complete('stable-github', self::CODE, $this->accounts->address);
        $this->denied(fn() => $operation->complete('stable-github', self::CODE, $this->accounts->address),
            'social.invalid_state');
        $reauthentication = $provider->authorization(str_repeat('x', 43), true);
        $this->arrive($reauthentication->url());
        $this->denied(fn() => $operation->complete('stable-github', self::CODE, $this->accounts->address),
            'authentication.invalid');
        self::assertTrue($provider->pendingAuthorization()->reauthentication());
    }

    public function testAccountFirstCompletionRejectsDetachedReplacedOrSecurityChangedLinkSnapshots(): void
    {
        $workflow = InjectedServices::make(SocialLoginWorkflow::class, [$this->connection]);
        $identity = new ProviderIdentity('stable-github', self::SUBJECT);
        foreach (['link', 'security'] as $mutation) {
            $candidate = $workflow->candidate($identity);
            self::assertNotNull($candidate);
            if ('link' === $mutation) {
                $this->connection->executeStatement(
                    'UPDATE social_identity SET public_uuid=? WHERE account_id=?',
                    [Identity::create()->bytes(), $this->owner],
                    [ParameterType::BINARY, ParameterType::STRING],
                );
            } else {
                $this->connection->executeStatement(
                    'UPDATE account SET security_version=security_version+1 WHERE id=?',
                    [$this->owner],
                );
            }
            $this->denied(fn() => $workflow->complete($identity, $candidate, $this->accounts->clock->now()),
                'authentication.invalid');
        }
        $candidate = $workflow->candidate($identity);
        self::assertNotNull($candidate);
        $this->connection->delete('social_identity', ['account_id' => $this->owner]);
        $this->denied(fn() => $workflow->complete($identity, $candidate, $this->accounts->clock->now()),
            'authentication.invalid');
    }

    public function testSocialAndPasswordLoginShareTheCurrentAccountAttemptLimit(): void
    {
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->denied(
                fn() => $this->accounts->login->password(
                    'SocialOwner',
                    'wrong-invented-password',
                    $this->accounts->address,
                ),
                'authentication.invalid',
            );
        }
        $operation = $this->operation($this->knp());
        $this->arrive($operation->begin('stable-github', $this->accounts->address));
        $this->expectException(LimitExceeded::class);
        $operation->complete('stable-github', self::CODE, $this->accounts->address);
    }

    public function testMaintenanceAndUnknownProviderRefuseBeforeExternalProofIsUsed(): void
    {
        $provider = $this->knp();
        $operation = $this->operation($provider);
        $this->denied(fn() => $operation->begin('unknown-provider', $this->accounts->address),
            'social.provider_not_enabled');
        $this->connection->update('core_installation', ['maintenance' => true], ['id' => 1]);
        $this->denied(fn() => $operation->begin('stable-github', $this->accounts->address),
            'installation.incompatible_or_maintenance');
        self::assertFalse($this->session->has('calendify.social.provider_flow'));
        $this->denied(fn() => $operation->complete('stable-github', self::CODE, $this->accounts->address),
            'installation.incompatible_or_maintenance');
    }

    public function testNativeAndApiSocialIssueTheExistingPurposeBoundRotatableRevocableFamilies(): void
    {
        $before = $this->details();
        $factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        );
        $native = $factory->nativeSessions(
            $this->accounts->hasher,
            'synthetic-unused-dummy',
            social: $factory->socialAuthentication([$this->knp()]),
        );
        $this->arrive($native->socialBegin('stable-github', $this->accounts->address));
        $first = $native->socialComplete('stable-github', self::CODE, $this->accounts->address);
        self::assertNotNull($first->actor->sessionFamily);
        self::assertNull($first->actor->clientCredential);
        $row = $this->connection->fetchAssociative(
            "SELECT token_hash,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) AS remaining FROM account_action WHERE kind='refresh'",
        );
        self::assertIsArray($row);
        self::assertSame($first->refresh->digest(), $row['token_hash']);
        self::assertGreaterThanOrEqual(43190, (int) $row['remaining']);
        self::assertLessThanOrEqual(43200, (int) $row['remaining']);
        $rotated = $native->refresh($first->refresh->reveal(), $this->accounts->address);
        self::assertSame((string) $first->actor->sessionFamily, (string) $rotated->actor->sessionFamily);
        $pair = sodium_crypto_sign_keypair();
        $private = sodium_crypto_sign_secretkey($pair);
        $public = ['one' => sodium_crypto_sign_publickey($pair)];
        $api = $factory->humanAccess(
            $this->accounts->hasher,
            'synthetic-unused-dummy',
            'https://issuer.example.invalid',
            'api',
            'one',
            $private,
            $public,
            $factory->socialAuthentication([$this->knp()]),
        );
        $this->arrive($api->socialBegin('stable-github', $this->accounts->address));
        $apiSession = $api->socialComplete('stable-github', self::CODE, $this->accounts->address);
        $bearer = $factory->apiAccess('https://issuer.example.invalid', 'api', 'one', $private, $public);
        self::assertSame((string) $first->actor->id, (string) $bearer->authenticate($apiSession->access->reveal())->id);
        self::assertNotSame((string) $first->actor->sessionFamily, (string) $apiSession->actor->sessionFamily);
        $apiRow = $this->connection->fetchAssociative(
            "SELECT token_hash,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) AS remaining FROM account_action WHERE kind='refresh' AND token_hash=?",
            [$apiSession->refresh->digest('api')],
            [ParameterType::BINARY],
        );
        self::assertIsArray($apiRow);
        self::assertGreaterThanOrEqual(2591990, (int) $apiRow['remaining']);
        self::assertLessThanOrEqual(2592000, (int) $apiRow['remaining']);
        $this->denied(fn() => $native->refresh($apiSession->refresh->reveal(), $this->accounts->address),
            'authentication.invalid');
        $this->denied(fn() => $api->refresh($rotated->refresh->reveal(), $this->accounts->address),
            'authentication.invalid');
        $apiNext = $api->refresh($apiSession->refresh->reveal(), $this->accounts->address);
        self::assertSame((string) $apiSession->actor->sessionFamily, (string) $apiNext->actor->sessionFamily);
        $api->logout($apiNext->actor);
        $this->denied(fn() => $bearer->authenticate($apiNext->access->reveal()), 'authentication.invalid');
        $this->denied(fn() => $api->refresh($apiNext->refresh->reveal(), $this->accounts->address),
            'authentication.invalid');
        self::assertSame(
            (string) $rotated->actor->sessionFamily,
            (string) $native->refresh($rotated->refresh->reveal(), $this->accounts->address)->actor->sessionFamily,
        );
        self::assertSame($before, $this->details());
    }

    public function testConfiguredFirstSigninCreatesImmediatePasswordlessAccountAndUsesTheSameNativeFamily(): void
    {
        $factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        );
        $before = $this->details();
        $social = $factory->socialAuthentication([$this->knp(subject: 'new-stable-subject')],
            new SocialSignupConfiguration(true));
        $native = $factory->nativeSessions($this->accounts->hasher, 'synthetic-unused-dummy', social: $social);
        $this->arrive($native->socialBegin('stable-github', $this->accounts->address));
        $first = $native->socialComplete('stable-github', self::CODE, $this->accounts->address);
        self::assertNotSame(bin2hex((string) $before['account']['public_uuid']), bin2hex($first->actor->id->bytes()));
        self::assertNotNull($first->actor->sessionFamily);
        $row = $this->connection->fetchAssociative(
            'SELECT state,email,email_key,password_hash,pending_until,reservation_eligible FROM account WHERE public_uuid=?',
            [$first->actor->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('active', $row['state']);
        foreach (['email', 'email_key', 'password_hash', 'pending_until'] as $field) {
            self::assertNull($row[$field]);
        }
        self::assertSame('0', (string) $row['reservation_eligible']);
        self::assertCount(1, $this->accounts->mail->messages);
        self::assertSame($before, $this->details());
        self::assertSame(
            (string) $first->actor->id,
            (string) $native->refresh($first->refresh->reveal(), $this->accounts->address)->actor->id,
        );
        $again = $factory->socialAuthentication([$this->knp(subject: 'new-stable-subject')],
            new SocialSignupConfiguration(true, SocialEmailPolicy::RequireVerified));
        $this->arrive($again->begin('stable-github', $this->accounts->address));
        self::assertSame(
            (string) $first->actor->id,
            (string) $again->complete('stable-github', self::CODE, $this->accounts->address)->id,
        );
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
    }

    public function testMasterRegistrationAndStrictPolicyBlockCreationButLeaveExistingSigninAvailable(): void
    {
        $factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        );
        $disabled = $factory->socialAuthentication([$this->knp(subject: 'new-subject')],
            new SocialSignupConfiguration(true),
            new RegistrationConfiguration(acceptRequests: false));
        $this->arrive($disabled->begin('stable-github', $this->accounts->address));
        $this->denied(fn() => $disabled->complete('stable-github', self::CODE, $this->accounts->address),
            'registration.disabled');
        $strict = $factory->socialAuthentication([$this->knp(subject: 'new-subject')],
            new SocialSignupConfiguration(true, SocialEmailPolicy::RequireVerified));
        $this->arrive($strict->begin('stable-github', $this->accounts->address));
        $this->denied(fn() => $strict->complete('stable-github', self::CODE, $this->accounts->address),
            'authentication.verified_contact_required');
        $existing = $factory->socialAuthentication([$this->knp()],
            new SocialSignupConfiguration(true),
            new RegistrationConfiguration(acceptRequests: false));
        $this->arrive($existing->begin('stable-github', $this->accounts->address));
        self::assertSame(
            $this->details()['account']['public_uuid'],
            $existing->complete('stable-github', self::CODE, $this->accounts->address)->id->bytes(),
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
    }

    public function testFirstSigninUsesTheSameConfiguredRegistrationQuotaBeforeAnyCreation(): void
    {
        $factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
            ['registration-address' => 1],
        );
        $address = new ClientAddress('192.0.2.222');
        foreach (['first-new-subject', 'second-new-subject'] as $index => $subject) {
            $operation = $factory->socialAuthentication([$this->knp(subject: $subject)],
                new SocialSignupConfiguration(true));
            $this->arrive($operation->begin('stable-github', $address));
            if (0 === $index) {
                $operation->complete('stable-github', self::CODE, $address);
            } else {
                try {
                    $operation->complete('stable-github', self::CODE, $address);
                    self::fail('Expected configured signup limit.');
                } catch (LimitExceeded) {
                    self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
                }
            }
        }
    }

    public function testConfiguredCaptchaIsSingleUseBoundToSignupFlowAndDoesNotBlockExistingSignin(): void
    {
        $presentation = new class implements CaptchaPresentation {
            public string $digits = '';

            public function render(#[SensitiveParameter] string $digits, string $locale): CaptchaMedia
            {
                $this->digits = $digits;

                return new CaptchaMedia('invented-image');
            }
        };
        $captcha = CaptchaFactory::create(
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
            $this->accounts->clock,
            new CaptchaConfiguration(true),
            presentation: $presentation,
        );
        $factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        );
        $missing = $factory->socialAuthentication([$this->knp(subject: 'new-captcha-subject')],
            new SocialSignupConfiguration(true),
            captcha: $captcha);
        $this->arrive($missing->begin('stable-github', $this->accounts->address));
        $this->denied(fn() => $missing->complete('stable-github', self::CODE, $this->accounts->address),
            'captcha.invalid_or_expired');
        $existing = $factory->socialAuthentication([$this->knp()],
            new SocialSignupConfiguration(true),
            captcha: $captcha);
        $this->arrive($existing->begin('stable-github', $this->accounts->address));
        $existing->complete('stable-github', self::CODE, $this->accounts->address);
        $challenge = $captcha->issue(CaptchaPurpose::Registration, $this->accounts->address);
        $values = get_object_vars($presentation);
        self::assertIsString($values['digits']);
        $answer = new CaptchaAnswer($challenge->id, $values['digits']);
        $operation = $factory->socialAuthentication([$this->knp(subject: 'new-captcha-subject')],
            new SocialSignupConfiguration(true),
            captcha: $captcha);
        $this->arrive($operation->begin('stable-github', $this->accounts->address, $answer));
        $entry = $this->session->get('calendify.social.provider_flow');
        self::assertIsArray($entry);
        self::assertTrue($entry['signupAdmitted']);
        self::assertArrayNotHasKey('captcha', $entry);
        self::assertArrayNotHasKey('answer', $entry);
        $created = $operation->complete('stable-github', self::CODE, $this->accounts->address);
        self::assertNotSame($this->details()['account']['public_uuid'], $created->id->bytes());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        $this->denied(fn() => $operation->begin('stable-github', $this->accounts->address, $answer),
            'captcha.invalid_or_expired');
    }

    public function testVerifiedProviderSignupNeedsNoConfirmationAndIssuesTheNormalApiCredentials(): void
    {
        $factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        );
        $social = $factory->socialAuthentication([$this->knp(subject: 'verified-new-subject', requestEmail: true)],
            new SocialSignupConfiguration(true, SocialEmailPolicy::RequireVerified));
        self::assertTrue($social->providers()[0]->signupEnabled);
        self::assertSame('require_verified', $social->providers()[0]->signupEmailPolicy);
        $pair = sodium_crypto_sign_keypair();
        $private = sodium_crypto_sign_secretkey($pair);
        $public = ['one' => sodium_crypto_sign_publickey($pair)];
        $api = $factory->humanAccess(
            $this->accounts->hasher,
            'synthetic-unused-dummy',
            'https://issuer.example.invalid',
            'api',
            'one',
            $private,
            $public,
            $social,
        );
        $this->arrive($api->socialBegin('stable-github', $this->accounts->address));
        $session = $api->socialComplete('stable-github', self::CODE, $this->accounts->address);
        $bearer = $factory->apiAccess('https://issuer.example.invalid', 'api', 'one', $private, $public);
        self::assertSame((string) $session->actor->id, (string) $bearer->authenticate($session->access->reveal())->id);
        $row = $this->connection->fetchAssociative(
            'SELECT state,email,password_hash,pending_until FROM account WHERE public_uuid=?',
            [$session->actor->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('active', $row['state']);
        self::assertSame('verified-primary@example.invalid', $row['email']);
        self::assertNull($row['password_hash']);
        self::assertNull($row['pending_until']);
        self::assertCount(1, $this->accounts->mail->messages);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='confirm' AND account_id=(SELECT id FROM account WHERE public_uuid=?)",
                [$session->actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $next = $api->refresh($session->refresh->reveal(), $this->accounts->address);
        $api->logout($next->actor);
        $this->denied(fn() => $bearer->authenticate($next->access->reveal()), 'authentication.invalid');
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
        $actor = $this->accounts->active('SocialOwner', 'social-owner@example.invalid');
        $this->owner = $this->accounts->internal($actor);
        $this->connection->insert('social_identity', [
            'public_uuid' => Identity::create()->bytes(),
            'account_id' => $this->owner,
            'provider_key' => 'stable-github',
            'subject' => self::SUBJECT,
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->requests = new RequestStack();
        $this->session = new Session(new MockArraySessionStorage());
        $this->request([]);
    }

    /** @param array<string, string> $parameters */
    private function request(array $parameters): void
    {
        $request = Request::create('https://calendify.example.invalid/social/callback', parameters: $parameters);
        $request->setSession($this->session);
        $this->requests->pop();
        $this->requests->push($request);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
