<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\ClientCredentialsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Accounts\Console\ClientCredentialCommand;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Real Core account/role/credential operations and Console composition, invented identities only. */
final class ClientCredentialAdministrationTest extends TestCase
{
    private RecordingOperationLogger $logs;
    private PublicationScenario $base;
    private CoreFactory $factory;
    private ClientCredentialsInterface $credentials;

    public function testActualConsoleCreatesIssuesInspectsAndRevokesWithoutRecoveringASecret(): void
    {
        $app = new Application();
        $app->addCommand(
            new ClientCredentialCommand(
                $this->factory->installation(),
                $this->factory->serviceAccounts(),
                $this->credentials,
                new NullLogger(),
            ),
        );
        $tester = new CommandTester($app->find('calendify:clients'));
        $admin = ['--administrator' => (string) $this->base->admin->id];
        self::assertSame(0, $tester->execute($admin + ['operation' => 'create-account', 'id' => 'InventedApiAccount']));
        $account = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['account'];
        $data = $this->base->connection->fetchAssociative(
            'SELECT kind,email,password_hash FROM account WHERE public_uuid=?',
            [Identity::fromString($account)->bytes()],
            [ParameterType::BINARY],
        );
        self::assertSame(['kind' => 'integration', 'email' => null, 'password_hash' => null], $data);
        $expires = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+30 minutes')->format('Y-m-d\TH:i:s\Z');
        self::assertSame(
            0,
            $tester->execute(
                $admin + [
                    'operation' => 'issue',
                    'id' => $account,
                    '--scope' => 'publisher',
                    '--scope-id' => (string) $this->base->publisher,
                    '--actions' => '["publication.read"]',
                    '--expires' => $expires,
                ],
            ),
        );
        $issued = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $secret = ClientSecret::parse($issued['secret']);
        self::assertSame($issued['id'], (string) $secret->selector);
        $actor = InjectedServices::make(ClientLoginWorkflow::class, [$this->base->connection])->authenticate($secret);
        self::assertSame($account, (string) $actor->actor->id);
        self::assertSame(0, $tester->execute($admin + ['operation' => 'show', 'id' => $issued['id']]));
        $shown = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['id', 'account', 'scope', 'actions', 'createdAt', 'expiresAt', 'revokedAt'],
            array_keys($shown));
        self::assertSame(['publication.read'], $shown['actions']);
        self::assertNull($shown['revokedAt']);
        self::assertStringNotContainsString($issued['secret'], $tester->getDisplay());
        self::assertSame(0, $tester->execute($admin + ['operation' => 'list', 'id' => $account]));
        self::assertCount(1, json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['items']);
        self::assertSame(0, $tester->execute($admin + ['operation' => 'revoke', 'id' => $issued['id']]));
        self::assertNotNull($this->credentials->credential($this->base->admin, $secret->selector)->revokedAt);
        self::assertSame(0, $tester->execute($admin + ['operation' => 'revoke', 'id' => $issued['id']]));
        $this->refused(
            fn() => InjectedServices::make(ClientLoginWorkflow::class, [$this->base->connection])->authenticate(
                $secret,
            ),
            'authentication.invalid',
        );
        self::assertCount(1, $this->logs->matching('credential.revoke'));
    }

    private function refused(callable $operation, string $code = 'access.denied'): void
    {
        try {
            $operation();
            self::fail('credential.operation_was_not_refused');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testCurrentRolesAndRealClientBoundaryProtectCredentialMetadata(): void
    {
        $machine = new ClientAuthorityScenario($this->base, ['roles.manage']);
        $client = $machine->credential(['roles.manage']);
        $issued = $this->credentials->issue(
            $this->base->admin,
            $machine->account,
            RoleScope::publisher($this->base->publisher),
            ['publication.read'],
            $this->expires(),
        );
        $this->refused(fn() => $this->credentials->credentials($this->base->owner));
        $this->refused(fn() => $this->credentials->credential($this->base->owner, $issued->secret->selector));
        $this->refused(fn() => $this->credentials->credentials($client));
        self::assertSame(
            (string) $issued->secret->selector,
            (string) $this->credentials->credential($this->base->admin, $issued->secret->selector)->id,
        );
        $this->base->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE public_uuid=?',
            [$this->base->admin->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->refused(fn() => $this->credentials->credentials($this->base->admin), 'authentication.no_longer_valid');
    }

    private function expires(): DateTimeImmutable
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+30 minutes');
    }

    public function testCredentialPagingAccountFilterAndPublicationScopeRemainIndependent(): void
    {
        $first = $this->factory->serviceAccounts()->create($this->base->admin, 'FirstMachine');
        $second = $this->factory->serviceAccounts()->create($this->base->admin, 'SecondMachine');
        $event = $this->base->event();
        foreach ([$first, $first, $second] as $account) {
            $this->credentials->issue(
                $this->base->admin,
                $account,
                RoleScope::publication($event->id),
                ['publication.read'],
                $this->expires(),
            );
        }
        $page = $this->credentials->credentials($this->base->admin, $first, limit: 1);
        self::assertCount(1, $page->items);
        self::assertNotNull($page->next);
        self::assertSame((string) $event->id, (string) $page->items[0]->scope->id);
        self::assertSame('publication', $page->items[0]->scope->kind);
        $last = $this->credentials->credentials($this->base->admin, $first, $page->next, 1);
        self::assertCount(1, $last->items);
        self::assertNull($last->next);
        self::assertNotSame((string) $page->items[0]->id, (string) $last->items[0]->id);
        self::assertCount(3, $this->credentials->credentials($this->base->admin)->items);
    }

    public function testIssueStillRequiresCurrentIntegrationGrantAndExplicitBoundedLifetime(): void
    {
        $machine = $this->factory->serviceAccounts()->create($this->base->admin, 'UngrantMachine');
        $this->refused(
            fn() => $this->credentials->issue(
                $this->base->admin,
                $this->base->owner->id,
                RoleScope::publisher($this->base->publisher),
                ['publication.read'],
                $this->expires(),
            ),
            'credential.integration_account_required',
        );
        $this->refused(
            fn() => $this->credentials->issue(
                $this->base->admin,
                $machine,
                RoleScope::publisher($this->base->publisher),
                ['event.manage'],
                $this->expires(),
            ),
            'credential.action_not_granted',
        );
        $this->refused(
            fn() => $this->credentials->issue(
                $this->base->admin,
                $machine,
                RoleScope::publisher($this->base->publisher),
                ['publication.read'],
                $this
                    ->expires()->modify('+2 hours'),
            ),
            'credential.expiry_outside_policy',
        );
        self::assertSame('0', (string) $this->base->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->logs);
        $this->factory = new CoreFactory($this->base->connection, $this->base->accounts->clock);
        $this->credentials = $this->factory->clientCredentials(3600);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
