<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Clients\ServiceAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Invented stored credentials/assertions only; not a credential-issuance/authentication proof. */
final readonly class ClientAuthorityScenario
{
    public Identity $account;

    /** @param list<string> $actions */
    public function __construct(public PublicationScenario $base, array $actions)
    {
        $this->account = InjectedServices::make(ServiceAccounts::class, [$base->connection, $base->accounts->clock])
            ->create($base->admin, 'MachineFixture');
        $role = $base->accounts->role($actions);
        $uuid = Identity::fromBytes(
            (string) $base->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$base->connection, $base->accounts->clock])->assign(
            $base->admin,
            $this->account,
            $uuid,
            $base->accounts->roleVersion($uuid),
            RoleScope::global(),
        );
    }

    /** @param list<string> $actions */
    public function credential(
        array $actions,
        ?Identity $publisher = null,
        ?Identity $publication = null,
    ): AuthenticatedAccount {
        $connection = $this->base->connection;
        $account = $connection->fetchAssociative(
            'SELECT id,security_version FROM account WHERE public_uuid=?',
            [$this->account->bytes()],
            [ParameterType::BINARY],
        );
        if (false === $account) {
            throw new LogicException('test.missing_account');
        }
        $scope = null === $publication ? 'publisher' : 'publication';
        $target = $publication ?? $publisher ?? $this->base->publisher;
        $table = 'publisher' === $scope ? 'account' : 'publication';
        $internal = $connection->fetchOne(
            'SELECT id FROM ' . $table . ' WHERE public_uuid=?',
            [$target->bytes()],
            [ParameterType::BINARY],
        );
        $id = Identity::create();
        $connection->insert(
            'api_client_credential',
            [
                'public_uuid' => $id->bytes(),
                'account_id' => $account['id'],
                $scope . '_id' => $internal,
                'token_hash' => random_bytes(32),
                'security_version' => $account['security_version'],
                'created_at' => '2026-10-25 12:00:00.000000',
                'expires_at' => '2099-10-25 12:00:00.000000',
            ],
            ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY],
        );
        $key = $connection->lastInsertId();
        foreach ($actions as $action) {
            $connection->insert('api_client_scope', ['credential_id' => $key, 'action_key' => $action]);
        }

        return new AuthenticatedAccount($this->account, (string) $account['security_version'], $id);
    }
}
