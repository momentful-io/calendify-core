<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Setup;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Installation\Persistence\InstallationQueries;
use Calendify\Core\Shared\Installation\SchemaMigrations;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Privileged local installation only: never register these methods as HTTP operations.
 * Installs the schema and default roles, then lets an existing verified account
 * claim the first administrator role through the guarded bootstrap operation.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Installer implements InstallationInterface
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private SchemaMigrations $schemaMigrations,
        private Transactions $transactionManager,
        private ReadFreshness $readFreshness,
        private InstallationQueries $installationQueries,
        private InstallationGuard $installationGuard,
        private OperationLog $operationLog,
        private RoleRules $roleRules,
    ) {}

    public function install(): Identity
    {
        $this->schemaMigrations->migrate();

        return $this->transactionManager->run(function (): Identity {
            $this->readFreshness->initialize();
            $row = $this->installationQueries->lockInstallation();
            if (false !== $row) {
                $this->installationGuard->check();
            }
            if (false !== $row) {
                (new DefaultRoles(
                    roleRules: $this->roleRules, installationQueries: $this->installationQueries,
                ))->install($this->connection);

                return Identity::fromBytes((string) $row['namespace_uuid']);
            }
            $namespace = Identity::create();
            $this->installationQueries->insertInstallation($namespace);
            (new DefaultRoles(roleRules: $this->roleRules, installationQueries: $this->installationQueries))->install(
                $this->connection,
            );

            return $namespace;
        });
    }

    public function claimFirstAdministrator(Identity $id): AuthenticatedAccount
    {
        return $this->transactionManager->run(function () use ($id): AuthenticatedAccount {
            $installation = $this->installationQueries->lockBootstrap();
            $this->installationGuard->check();
            $account = $this->installationQueries->lockAdministrator($id);
            if (false === $account || 'user' !== $account['kind'] || 'active' !== $account['state']
                || null === $account['activated_at']) {
                throw new AuthorizationDenied(null, 'setup.claim', $id, 'setup.verified_user_required');
            }
            $existing = $this->installationQueries->existingAdministratorGrant($account);
            if (false !== $installation && (bool) $installation['bootstrap_complete']) {
                if (false === $existing) {
                    throw new AuthorizationDenied(null, 'setup.claim', $id, 'setup.bootstrap_closed');
                }

                return new AuthenticatedAccount($id, (string) $account['security_version']);
            }
            $role = $this->installationQueries->administratorRole();
            if (false === $role) {
                throw new OperationFailed('setup.administrator_role_missing');
            }
            $this->installationQueries->insertAdministratorGrant($account, $role);
            $this->installationQueries->advanceAdministrator($account);
            $this->installationQueries->completeBootstrap();
            $this->operationLog->record('setup.first_administrator', 'success', $this->clock->now(), $id, $id);
            $version = (string) $this->installationQueries->administratorVersion($account);

            return new AuthenticatedAccount($id, $version);
        });
    }

    /** Trusted local operator entry, never HTTP authentication. Does not claim or grant. */
    public function existingAdministrator(Identity $id): AuthenticatedAccount
    {
        return $this->transactionManager->run(function () use ($id): AuthenticatedAccount {
            $this->installationGuard->check();
            if (!(bool) $this->installationQueries->bootstrapComplete()) {
                throw new AuthorizationDenied(null, 'setup.admin', $id, 'setup.bootstrap_not_claimed');
            }
            $account = $this->installationQueries->readAdministrator($id);
            if (false === $account || 'user' !== $account['kind'] || 'active' !== $account['state']
                || null === $account['activated_at']) {
                throw new AuthorizationDenied(null, 'setup.admin', $id, 'setup.current_administrator_required');
            }
            $grant = $this->installationQueries->readAdministratorGrant($account);
            if (false === $grant) {
                throw new AuthorizationDenied(null, 'setup.admin', $id, 'setup.current_administrator_required');
            }

            return new AuthenticatedAccount($id, (string) $account['security_version']);
        });
    }
}
