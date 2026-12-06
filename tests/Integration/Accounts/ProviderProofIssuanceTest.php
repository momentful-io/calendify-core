<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\ProviderProofInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Social\OAuth\KnpSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\LeagueSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\OAuthHttp;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Tests\Fixtures\Accounts\InProcessSocialBrowser;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ProviderProofIssuanceTest extends TestCase
{
    private const SUBJECT = '123456789012345678901';
    private const CODE = 'invented-account-code';
    private Connection $connection;
    private TestAccounts $accounts;
    private AuthenticatedAccount $actor;
    private Identity $link;
    private RequestStack $requests;
    private Session $session;
    /** @var list<bool> */
    private array $peerTransactions = [];

    public function testActualMaintainedExchangeRotatesOpaqueIntentIntoOnePurposeProofAndOriginalEmailOperation(): void
    {
        $provider = $this->provider();
        $proofs = $this->factory()->providerProofs([$provider]);
        $methods = $proofs->loginMethods($this->actor);
        self::assertFalse($methods->hasLocalPassword);
        self::assertCount(1, $methods->providers);
        self::assertTrue($methods->providers[0]->canReauthenticate);
        self::assertSame((string) $this->link, (string) $methods->providers[0]->id);
        $url = $proofs->begin(
            $this->actor,
            $this->link,
            SensitiveAccountAction::Email,
            $methods->version,
            $this->accounts->address,
        );
        $intent = $provider->pendingAuthorization()->accountIntent();
        $pending = ProviderReauthenticationToken::parse($intent);
        foreach ([(string) $this->actor->id, self::SUBJECT, 'untrusted-profile@example.invalid'] as $private) {
            self::assertStringNotContainsString($private, serialize($this->session->all()));
        }
        $this->arrive($url);
        $signin = $this->factory()->socialAuthentication([$provider]);
        self::assertSame(SocialFlow::AccountProof, $signin->flow('stable-github'));
        $this->denied(fn() => $signin->complete('stable-github', self::CODE, $this->accounts->address),
            'authentication.invalid');
        self::assertSame([], $this->peerTransactions);
        $grant = $proofs->complete('stable-github', self::CODE, $this->accounts->address, $this->actor);
        self::assertNotSame($intent, $grant->proof()->reveal());
        self::assertSame(SensitiveAccountAction::Email, $grant->purpose);
        self::assertSame(
            $this->accounts->clock
                ->now()->modify('+5 minutes')->format('c'),
            $grant->expiresAt->format('c'),
        );
        self::assertSame([false, false], $this->peerTransactions);
        self::assertFalse(
            $this->connection->fetchOne(
                'SELECT id FROM account_action WHERE public_uuid=?',
                [$pending->selector->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertFalse($this->session->has('calendify.social.provider_flow'));
        $changes = $this->factory()->identityChanges($this->accounts->hasher, $this->accounts->mail);
        $changes->requestEmail(
            $this->actor,
            $grant->accountVersion,
            'requested-contact@example.invalid',
            '',
            $this->accounts->address,
            $grant->proof(),
        );
        self::assertCount(1, $this->accounts->mail->messages);
        self::assertNull(
            $this->connection->fetchOne(
                'SELECT email FROM account WHERE public_uuid=?',
                [$this->actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $this->denied(
            fn() => $changes->requestEmail(
                $this->actor,
                $grant->accountVersion,
                'other-contact@example.invalid',
                '',
                $this->accounts->address,
                $grant->proof(),
            ),
        );
    }

    private function provider(string $subject = self::SUBJECT, ?Closure $mutate = null): KnpSocialProvider
    {
        $handler = new MockHandler([
            function (): Response {
                $this->peerTransactions[] = $this->connection->isTransactionActive();

                return new Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    '{"access_token":"invented-peer-access-token"}',
                );
            },
            function () use ($subject, $mutate): Response {
                $this->peerTransactions[] = $this->connection->isTransactionActive();
                $mutate?->__invoke();

                return new Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    json_encode(['id' => $subject, 'email' => 'untrusted-profile@example.invalid'],
                        \JSON_THROW_ON_ERROR,
                    ),
                );
            },
        ]);

        return new KnpSocialProvider(
            $this->configuration(),
            $this->requests,
            $this->accounts->clock,
            http: OAuthHttp::client(HandlerStack::create($handler)),
        );
    }

    private function configuration(): SocialProviderConfiguration
    {
        return new SocialProviderConfiguration(
            'stable-github', SocialProviderType::GitHub, 'synthetic-client', 'synthetic-secret',
            'https://calendify.example.invalid/social/callback', requestEmail: true,
        );
    }

    private function factory(): SecurityFactory
    {
        return new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-provider-issuer-', 3),
            ['sensitive-owner' => 100, 'sensitive-address' => 100, 'login-address' => 100],
        );
    }

    private function arrive(string $url): void
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parameters);
        self::assertIsString($parameters['state']);
        $this->request(['state' => $parameters['state'], 'code' => self::CODE]);
    }

    private function denied(callable $operation, string $expected = 'account.reauthentication_failed'): void
    {
        try {
            $operation();
            self::fail('Expected refused provider proof.');
        } catch (DomainException $failure) {
            self::assertSame($expected, $failure->getMessage());
        }
    }

    public function testDifferentSubjectCannotSupplyProofEvenWithMatchingProfileEmail(): void
    {
        $provider = $this->provider('other-provider-subject');
        $proofs = $this->factory()->providerProofs([$provider]);
        $this->arrive($this->begin($proofs));
        $this->denied(fn() => $proofs->complete('stable-github', self::CODE, $this->accounts->address));
        self::assertSame([false, false], $this->peerTransactions);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='social-proof' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.data.ready'))='true'",
            ),
        );
        self::assertSame([], $this->accounts->mail->messages);
    }

    public function testNativeCurrentUserMustMatchTheBoundFamilyBeforeAnyPeerRequest(): void
    {
        $provider = $this->provider();
        $proofs = $this->factory()->providerProofs([$provider]);
        $this->arrive($this->begin($proofs));
        $other = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin(
            new AuthenticatedAccount($this->actor->id, $this->actor->securityVersion),
        )->actor;
        $this->denied(fn() => $proofs->complete('stable-github', self::CODE, $this->accounts->address, $other));
        self::assertSame([], $this->peerTransactions);
        self::assertSame(
            SensitiveAccountAction::Email,
            $proofs->complete('stable-github', self::CODE, $this->accounts->address, $this->actor)->purpose,
        );
    }

    public function testLibraryMethodsAndBeginRespectCurrentInstallationMaintenance(): void
    {
        $proofs = $this->factory()->providerProofs([$this->provider()]);
        $this->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
        $this->denied(fn() => $proofs->loginMethods($this->actor), 'installation.incompatible_or_maintenance');
        $this->denied(fn() => $this->begin($proofs), 'installation.incompatible_or_maintenance');
        self::assertSame(
            0,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'"),
        );
        self::assertSame([], $this->peerTransactions);
    }

    public function testInstallationMaintenanceActivatedDuringPeerIoCannotIssueProof(): void
    {
        $activated = false;
        $provider = $this->provider(mutate: function () use (&$activated): void {
            $this->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
            $activated = true;
        });
        $proofs = $this->factory()->providerProofs([$provider]);
        $this->arrive($this->begin($proofs));
        $this->denied(fn() => $proofs->complete('stable-github', self::CODE, $this->accounts->address));
        self::assertTrue($activated, 'The peer hook must activate real installation maintenance.');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT maintenance FROM core_installation WHERE id=1'));
        self::assertSame([false, false], $this->peerTransactions);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='social-proof' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.data.ready'))='true'",
            ),
        );
    }

    public function testVersionChangedDuringPeerIoCannotReceiveAReadyProof(): void
    {
        $provider = $this->provider(mutate: function (): void {
            $this->connection->executeStatement(
                'UPDATE account SET version=version+1 WHERE public_uuid=?',
                [$this->actor->id->bytes()],
                [ParameterType::BINARY],
            );
        });
        $proofs = $this->factory()->providerProofs([$provider]);
        $this->arrive($this->begin($proofs));
        $this->denied(fn() => $proofs->complete('stable-github', self::CODE, $this->accounts->address));
        self::assertSame([false, false], $this->peerTransactions);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM account_action WHERE kind='social-proof' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.data.ready'))='true'",
            ),
        );
    }

    public function testExpiredPendingStateCannotCallThePeerOrIssueProof(): void
    {
        $proofs = $this->factory()->providerProofs([$this->provider()]);
        $url = $this->begin($proofs);
        $this->accounts->clock->sleep(300);
        $this->arrive($url);
        $this->denied(fn() => $proofs->complete('stable-github', self::CODE, $this->accounts->address));
        self::assertSame([], $this->peerTransactions);
    }

    public function testLocalPasswordAccountsKeepTheirPasswordRequirement(): void
    {
        $local = $this->accounts->active('LocalIssuer', 'local-issuer@example.invalid');
        $proofs = $this->factory()->providerProofs([$this->provider()]);
        self::assertTrue($proofs->loginMethods($local)->hasLocalPassword);
        $before = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'");
        $this->denied(
            fn() => $proofs->begin($local, $this->link, SensitiveAccountAction::Email, '1', $this->accounts->address),
        );
        self::assertSame(
            $before,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'"),
        );
    }

    public function testUnsupportedBrowserCapabilityIsReportedWithoutCreatingAPendingSlot(): void
    {
        $configuration = $this->configuration();
        $browser = new InProcessSocialBrowser(
            new LeagueSocialProvider($configuration, $this->accounts->clock),
            $this->accounts->clock,
        );
        $proofs = $this->factory()->providerProofs([$browser]);
        self::assertFalse($proofs->loginMethods($this->actor)->providers[0]->canReauthenticate);
        $this->denied(fn() => $this->begin($proofs), 'social.account_proof_unavailable');
        self::assertSame(
            0,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'"),
        );
    }

    public function testIssuedReadyProofCannotBeReinterpretedAsAnotherPendingAuthorization(): void
    {
        $provider = $this->provider();
        $proofs = $this->factory()->providerProofs([$provider]);
        $this->arrive($this->begin($proofs));
        $grant = $proofs->complete('stable-github', self::CODE, $this->accounts->address);
        $authorization = $provider->authorizationForAccount(str_repeat('s', 43), $grant->proof()->reveal());
        $this->arrive($authorization->url());
        $this->denied(fn() => $proofs->complete('stable-github', self::CODE, $this->accounts->address));
        self::assertSame([false, false], $this->peerTransactions);
        $this
            ->factory()->identityChanges($this->accounts->hasher, $this->accounts->mail)
            ->requestEmail(
                $this->actor,
                $grant->accountVersion,
                'still-valid@example.invalid',
                '',
                $this->accounts->address,
                $grant->proof(),
            );
        self::assertCount(1, $this->accounts->mail->messages);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
        $actor = InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        )
            ->create(new ProviderIdentity('stable-github', self::SUBJECT), $this->accounts->clock->now());
        $this->actor = InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($actor)->actor;
        $this->link = Identity::fromBytes(
            (string) $this->connection->fetchOne(
                'SELECT public_uuid FROM social_identity WHERE account_id=?',
                [$this->accounts->internal($actor)],
            ),
        );
        $this->requests = new RequestStack();
        $this->session = new Session(new MockArraySessionStorage());
        $this->request([]);
    }

    private function begin(ProviderProofInterface $proofs): string
    {
        return $proofs->begin($this->actor, $this->link, SensitiveAccountAction::Email, '1', $this->accounts->address);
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
