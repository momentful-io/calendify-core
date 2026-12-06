<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\IssuedClientCredential;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Authentication\ClientJwt;
use Calendify\Core\Module\Accounts\Clients\ClientAccess;
use Calendify\Core\Module\Accounts\Clients\ClientCredentials;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Accounts\Clients\ServiceAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DateTimeImmutable;

/** Actual service account/role/credential/authentication operations; all identities/keys are invented. */
final readonly class ClientLifecycleScenario
{
    public Identity $account;
    public ClientCredentials $credentials;
    public ClientLogin $login;
    public ClientAccess $access;
    public ClientJwt $jwt;

    /** @param list<string> $actions */
    public function __construct(public PublicationScenario $base, array $actions = [])
    {
        $base->connection->executeStatement('SET timestamp=1792929600.000000');
        $this->account = InjectedServices::make(ServiceAccounts::class, [$base->connection, $base->accounts->clock])
            ->create($base->admin, 'IntegrationWorker');
        if ([] !== $actions) {
            $role = $base->accounts->role($actions);
            $uuid = Identity::fromBytes(
                (string) $base->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
            );
            InjectedServices::make(RoleAssignments::class, [$base->connection, $base->accounts->clock])->assign(
                $base->admin,
                $this->account,
                $uuid,
                $base->accounts->roleVersion($uuid),
                RoleScope::publisher($base->publisher),
            );
        }
        $this->credentials = InjectedServices::make(ClientCredentials::class, [$base->connection, 86400]);
        $this->login = new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$base->connection]),
            $base->accounts->limits);
        $key = sodium_crypto_sign_keypair();
        $this->jwt = new ClientJwt(
            $base->accounts->clock,
            'https://issuer.example.invalid',
            'calendify-test-api',
            'test-key',
            sodium_crypto_sign_secretkey($key),
            ['test-key' => sodium_crypto_sign_publickey($key)],
        );
        $this->access = InjectedServices::make(ClientAccess::class, [$base->connection, $this->login, $this->jwt]);
    }

    /** @param array<array-key, mixed> $actions */
    public function issue(
        array $actions = ['publication.read'],
        ?RoleScope $scope = null,
        ?DateTimeImmutable $expiresAt = null,
    ): IssuedClientCredential {
        return $this->credentials->issue(
            $this->base->admin,
            $this->account,
            $scope ?? RoleScope::publisher($this->base->publisher),
            $actions,
            $expiresAt ?? $this->base->accounts->clock
            ->now()->modify('+1 hour'),
        );
    }
}
