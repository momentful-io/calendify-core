<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Module\Accounts\Persistence\SocialIdentityQueries;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Social\OAuth\KnpSocialProvider;
use Calendify\Core\Module\Accounts\Social\OAuth\OAuthHttp;
use Calendify\Core\Module\Accounts\Social\ProviderLinkWorkflow;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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

/** Actual current password/provider proof plus maintained target exchange; invented data only. */
final class ProviderLinksTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private AuthenticatedAccount $local;
    private RequestStack $requests;
    private Session $session;
    /** @var list<bool> */
    private array $peerTransactions = [];

    public function testLocalPasswordThenActualTargetExchangePreservesAllAccountDetailsAndRevokesOldAuthority(): void
    {
        $before = $this->details($this->local);
        $provider = $this->provider('new-target');
        $links = $this->api([$provider]);
        self::assertCount(1, $links->available());
        $url = $links->begin(
            $this->local,
            'stable-github',
            $this->version($this->local),
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        foreach ([(string) $this->local->id, 'local-linker@example.invalid', TestAccounts::PASSWORD] as $private) {
            self::assertStringNotContainsString($private, serialize($this->session->all()));
        }
        $this->arrive($url);
        self::assertSame(
            SocialFlow::AccountLink,
            $this
                ->factory()->socialAuthentication([$provider])->flow('stable-github'),
        );
        $this->denied(fn() => $this
            ->factory()->socialAuthentication([$provider])->complete('stable-github', 'code', $this->accounts->address),
            'authentication.invalid');
        self::assertSame([], $this->peerTransactions);
        $result = $links->complete('stable-github', 'code', $this->accounts->address, $this->local);
        self::assertTrue($result->changed);
        self::assertSame('stable-github', $result->provider);
        self::assertSame($before, $this->details($this->local));
        self::assertSame([false, false], $this->peerTransactions);
        self::assertCount(1, $this->owned($this->local));
        $this->denied(
            fn() => (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->current(
                $this->local,
            ),
            'authentication.no_longer_valid',
        );
        $current = $this->accounts->login->password('LocalLinker', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame((string) $this->local->id, (string) $current->id);
        self::assertNotSame($this->local->securityVersion, $current->securityVersion);
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address),
            'account.link_failed',
        );
    }

    /** @return array<string,mixed> */
    private function details(AuthenticatedAccount $actor): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM account WHERE public_uuid=?',
            [$actor->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        unset($row['version'], $row['security_version']);

        return $row;
    }

    private function provider(string $subject, ?Closure $mutate = null): KnpSocialProvider
    {
        $handler = new MockHandler([
            function (): Response {
                $this->peerTransactions[] = $this->connection->isTransactionActive();

                return new Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    '{"access_token":"invented-provider-access"}',
                );
            },
            function () use ($subject, $mutate): Response {
                $this->peerTransactions[] = $this->connection->isTransactionActive();
                $mutate?->__invoke();

                return new Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    json_encode(['id' => $subject, 'email' => 'local-linker@example.invalid'], \JSON_THROW_ON_ERROR),
                );
            },
        ]);
        $config = new SocialProviderConfiguration(
            'stable-github',
            SocialProviderType::GitHub,
            'invented-client',
            'invented-secret',
            'https://calendify.example.invalid/social/callback',
            requestEmail: true,
        );

        return new KnpSocialProvider(
            $config, $this->requests, $this->accounts->clock, http: OAuthHttp::client(
                HandlerStack::create($handler),
            ),
        );
    }

    /** @param list<KnpSocialProvider> $providers */
    private function api(array $providers): LinkedProvidersInterface
    {
        return $this->factory()->linkedProviders($this->accounts->hasher, $providers);
    }

    private function factory(): SecurityFactory
    {
        return new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('invented-provider-link-', 3),
            ['sensitive-owner' => 100, 'sensitive-address' => 100, 'login-address' => 100],
        );
    }

    private function version(AuthenticatedAccount $actor): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT version FROM account WHERE public_uuid=?',
            [$actor->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function arrive(string $url): void
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertIsString($query['state']);
        $scope = $query['scope'] ?? '';
        self::assertIsString($scope);
        self::assertStringNotContainsString('email', $scope);
        $this->request(['code' => 'code', 'state' => $query['state']]);
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected refused link operation.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    /** @return list<array<string,mixed>> */
    private function owned(AuthenticatedAccount $actor): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM social_identity WHERE account_id=? ORDER BY public_uuid',
            [$this->accounts->internal($actor)],
        );
    }

    public function testForeignIdentityCannotBeAttachedEvenWhenProfileEmailMatchesCurrentAccount(): void
    {
        $other = $this->social('foreign-target');
        $before = [$this->details($this->local), $this->owned($other), $this->version($this->local)];
        $links = $this->api([$this->provider('foreign-target')]);
        $this->arrive(
            $links->begin(
                $this->local,
                'stable-github',
                $this->version($this->local),
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
        );
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address),
            'account.link_failed',
        );
        self::assertSame($before, [$this->details($this->local), $this->owned($other), $this->version($this->local)]);
        self::assertSame([], $this->owned($this->local));
    }

    private function social(string $subject): AuthenticatedAccount
    {
        return InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        )
            ->create(new ProviderIdentity('stable-github', $subject), $this->accounts->clock->now());
    }

    public function testAlreadyLinkedExactIdentityConsumesIntentWithoutChangingAccountVersionOrLinks(): void
    {
        $link = Identity::create();
        (new SocialIdentityQueries($this->connection))->insert(
            $link,
            $this->accounts->internal($this->local),
            new ProviderIdentity('stable-github', 'same-target'),
        );
        $before = $this->owned($this->local);
        $version = $this->version($this->local);
        $links = $this->api([$this->provider('same-target')]);
        $this->arrive(
            $links->begin($this->local, 'stable-github', $version, TestAccounts::PASSWORD, $this->accounts->address),
        );
        $result = $links->complete('stable-github', 'code', $this->accounts->address);
        self::assertFalse($result->changed);
        self::assertSame((string) $link, (string) $result->link);
        self::assertSame($version, $this->version($this->local));
        self::assertSame($before, $this->owned($this->local));
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address),
            'account.link_failed',
        );
    }

    public function testWrongCurrentPasswordOrStaleVersionCreatesNoPendingSlotAndPerformsNoIo(): void
    {
        $links = $this->api([$this->provider('target')]);
        $this->denied(
            fn() => $links->begin(
                $this->local,
                'stable-github',
                $this->version($this->local),
                'wrong',
                $this->accounts->address,
            ),
            'account.reauthentication_failed',
        );
        $this->denied(
            fn() => $links->begin(
                $this->local,
                'stable-github',
                '999',
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
            'write.precondition_failed',
        );
        self::assertSame([], $this->peerTransactions);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'"),
        );
    }

    public function testNativeForeignFamilyCannotCompleteTheCurrentAccountTargetIntent(): void
    {
        $links = $this->api([$this->provider('target')]);
        $this->arrive(
            $links->begin(
                $this->local,
                'stable-github',
                $this->version($this->local),
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
        );
        $other = $this->family(new AuthenticatedAccount($this->local->id, $this->local->securityVersion));
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address, $other),
            'account.link_failed');
        self::assertSame([], $this->peerTransactions);
        self::assertTrue($links->complete('stable-github', 'code', $this->accounts->address, $this->local)->changed);
    }

    public function testCurrentVersionChangedDuringTargetIoCannotAttachAnIdentity(): void
    {
        $provider = $this->provider('target', mutate: function (): void {
            $this->connection->executeStatement(
                'UPDATE account SET version=version+1 WHERE public_uuid=?',
                [$this->local->id->bytes()],
                [ParameterType::BINARY],
            );
        });
        $links = $this->api([$provider]);
        $this->arrive(
            $links->begin(
                $this->local,
                'stable-github',
                $this->version($this->local),
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
        );
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address),
            'account.link_failed',
        );
        self::assertSame([], $this->owned($this->local));
        self::assertSame([false, false], $this->peerTransactions);
    }

    public function testPendingLinkCannotBecomeAnOrdinarySensitiveProof(): void
    {
        $actor = $this->social('source-for-link');
        $source = Identity::fromBytes((string) $this->owned($actor)[0]['public_uuid']);
        $currentProof = $this->proof($actor, $source, 'source-for-link', SensitiveAccountAction::Link);
        $provider = $this->provider('target');
        $links = $this->api([$provider]);
        $url = $links->begin(
            $actor,
            'stable-github',
            $this->version($actor),
            '',
            $this->accounts->address,
            $currentProof,
        );
        $pending = ProviderReauthenticationToken::parse($provider->pendingAuthorization()->accountIntent());
        $this->denied(fn()
            => $this
            ->factory()->identityChanges($this->accounts->hasher, $this->accounts->mail)
            ->requestEmail(
                $actor,
                $this->version($actor),
                'other@example.invalid',
                '',
                $this->accounts->address,
                $pending,
            ), 'account.reauthentication_failed');
        $this->arrive($url);
        self::assertTrue($links->complete('stable-github', 'code', $this->accounts->address)->changed);
    }

    private function proof(
        AuthenticatedAccount $actor,
        Identity $link,
        string $subject,
        SensitiveAccountAction $purpose,
    ): ProviderReauthenticationToken {
        $token = ProviderReauthenticationToken::issue();
        $binding = new ProviderProofBinding(
            $purpose,
            'stable-github',
            $link,
            hash('sha256', "stable-github\0" . $subject),
            $actor->sessionFamily,
            $this->version($actor),
            true,
        );
        (new ProviderProofQueries($this->connection))->insert(
            $this->accounts->internal($actor),
            $actor->securityVersion,
            $token,
            $this->accounts->clock
                ->now()->modify('+5 minutes')->format('Y-m-d H:i:s.u'),
            ProviderProofPayload::encode($binding),
        );

        return $token;
    }

    public function testSocialOnlyCurrentLinkedProofThenIndependentTargetProofAddsAnotherIdentity(): void
    {
        $actor = $this->family($this->social('original-subject'));
        $source = $this->provider('original-subject');
        $proofs = $this->factory()->providerProofs([$source]);
        $this->arrive(
            $proofs->begin(
                $actor,
                $proofs->loginMethods($actor)->providers[0]->id,
                SensitiveAccountAction::Link,
                $this->version($actor),
                $this->accounts->address,
            ),
        );
        $grant = $proofs->complete('stable-github', 'code', $this->accounts->address, $actor);
        $target = $this->provider('independent-target');
        $links = $this->api([$target]);
        $url = $links->begin(
            $actor,
            'stable-github',
            $this->version($actor),
            '',
            $this->accounts->address,
            $grant->proof(),
        );
        $this->arrive($url);
        self::assertTrue($links->complete('stable-github', 'code', $this->accounts->address, $actor)->changed);
        self::assertCount(2, $this->owned($actor));
        self::assertNull(
            $this->connection->fetchOne(
                'SELECT email FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame([false, false, false, false], $this->peerTransactions);
    }

    public function testLastUsableProviderCannotBeUnlinkedAndDisabledAlternativeDoesNotCount(): void
    {
        $actor = $this->social('only-usable');
        $owned = $this->owned($actor);
        $selected = Identity::fromBytes((string) $owned[0]['public_uuid']);
        (new SocialIdentityQueries($this->connection))->insert(
            Identity::create(),
            $this->accounts->internal($actor),
            new ProviderIdentity('disabled-other', 'unavailable-subject'),
        );
        $proof = $this->proof($actor, $selected, 'only-usable', SensitiveAccountAction::Unlink);
        $links = $this->api([$this->provider('only-usable')]);
        $this->denied(
            fn() => $links->unlink($actor, $selected, $this->version($actor), '', $this->accounts->address, $proof),
            'account.last_login_method',
        );
        self::assertCount(2, $this->owned($actor));
        self::assertNull(
            $this->connection->fetchOne(
                'SELECT consumed_at FROM account_action WHERE public_uuid=?',
                [$proof->selector->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testUnlinkAllowsARealRemainingMethodAndInvalidatesPriorProofAndActor(): void
    {
        $actor = $this->social('remove-me');
        $selected = Identity::fromBytes((string) $this->owned($actor)[0]['public_uuid']);
        $remaining = Identity::create();
        (new SocialIdentityQueries($this->connection))->insert(
            $remaining,
            $this->accounts->internal($actor),
            new ProviderIdentity('stable-github', 'keep-me'),
        );
        $proof = $this->proof($actor, $selected, 'remove-me', SensitiveAccountAction::Unlink);
        $this
            ->api([$this->provider('keep-me')])->unlink(
                $actor,
                $selected,
                $this->version($actor),
                '',
                $this->accounts->address,
                $proof,
            );
        $owned = $this->owned($actor);
        self::assertCount(1, $owned);
        self::assertSame($remaining->bytes(), $owned[0]['public_uuid']);
        $this->denied(
            fn() => (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->current(
                $actor,
            ),
            'authentication.no_longer_valid',
        );
    }

    public function testLocalPasswordIsAUsableRemainingMethodAndForeignLinkCannotBeRemoved(): void
    {
        $other = $this->social('foreign-kept');
        $foreign = Identity::fromBytes((string) $this->owned($other)[0]['public_uuid']);
        $links = $this->api([]);
        $this->denied(
            fn() => $links->unlink(
                $this->local,
                $foreign,
                $this->version($this->local),
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
            'resource.not_found',
        );
        $selected = Identity::create();
        (new SocialIdentityQueries($this->connection))->insert(
            $selected,
            $this->accounts->internal($this->local),
            new ProviderIdentity('disabled-provider', 'removable-with-local-password'),
        );
        $links->unlink(
            $this->local,
            $selected,
            $this->version($this->local),
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        self::assertSame([], $this->owned($this->local));
        self::assertCount(1, $this->owned($other));
    }

    public function testExpiredIntentAndInstallationMaintenanceCannotPerformTargetPeerIo(): void
    {
        $links = $this->api([$this->provider('target')]);
        $this->arrive(
            $links->begin(
                $this->local,
                'stable-github',
                $this->version($this->local),
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
        );
        $this->accounts->clock->sleep(300);
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address),
            'account.link_failed',
        );
        $this->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
        $this->denied(
            fn() => $links->begin(
                $this->local,
                'stable-github',
                $this->version($this->local),
                TestAccounts::PASSWORD,
                $this->accounts->address,
            ),
            'installation.incompatible_or_maintenance',
        );
        $this->denied(fn() => $links->complete('stable-github', 'code', $this->accounts->address),
            'installation.incompatible_or_maintenance');
        self::assertSame([], $this->peerTransactions);
        self::assertSame([], $this->owned($this->local));
    }

    public function testConcurrentDifferentAccountsCannotClaimTheSameTargetIdentity(): void
    {
        $other = $this->accounts->active('OtherLinker', 'other-linker@example.invalid');
        $clock = $this->accounts->clock;
        $hasher = $this->accounts->hasher;
        $store = InjectedServices::make(ProviderLinkWorkflow::class, [$this->connection, $hasher, $clock]);
        $attempts = [
            $store->begin($this->local, 'stable-github', $this->version($this->local), TestAccounts::PASSWORD, null),
            $store->begin($other, 'stable-github', $this->version($other), TestAccounts::PASSWORD, null),
        ];
        $this->connection->close();
        $workers = [];
        foreach ($attempts as $attempt) {
            $workers[] = static function () use ($attempt, $clock, $hasher): string {
                $connection = SyntheticDatabase::connect();
                try {
                    InjectedServices::make(ProviderLinkWorkflow::class, [$connection, $hasher, $clock])
                        ->complete($attempt, new ProviderIdentity('stable-github', 'contended-identity'));

                    return 'accepted';
                } catch (DomainException|UniqueConstraintViolationException) {
                    return 'collision';
                } finally {
                    $connection->close();
                }
            };
        }
        $results = ParallelWorkers::run($workers);
        sort($results);
        self::assertSame(['accepted', 'collision'], $results);
        $this->connection = SyntheticDatabase::connect();
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM social_identity WHERE provider_key='stable-github' AND subject='contended-identity'",
            ),
        );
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
        $this->local = $this->family($this->accounts->active('LocalLinker', 'local-linker@example.invalid'));
        $this->requests = new RequestStack();
        $this->session = new Session(new MockArraySessionStorage());
        $this->request([]);
    }

    private function family(AuthenticatedAccount $actor): AuthenticatedAccount
    {
        return InjectedServices::make(SessionWorkflow::class, [$this->connection])->begin($actor)->actor;
    }

    /** @param array<string,string> $parameters */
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
