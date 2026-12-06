<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\ClientCredentialsInterface;
use Calendify\Core\Api\IdentityAccess\Dto\ClientCredential;
use Calendify\Core\Api\IdentityAccess\Dto\ClientCredentialPage;
use Calendify\Core\Api\IdentityAccess\Dto\IssuedClientCredential;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Module\Accounts\Persistence\ClientCredentialQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/** Integration credential lifecycle with an explicitly configured maximum lifetime.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ClientCredentials implements ClientCredentialsInterface
{
    private ClientCredentialWorkflow $workflow;
    private DateInterval $maximumLifetime;

    public function __construct(
        int $maximumLifetimeSeconds,
        private Transactions $transactionManager,
        private ClientCredentialQueries $clientCredentialQueries,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private SecurityQueries $securityQueries,
        private ClientCredentialWorkflow $clientCredentialWorkflow,
    ) {
        if ($maximumLifetimeSeconds < 1) {
            throw new InvalidInput('credential.invalid_lifetime_policy');
        }
        $this->maximumLifetime = new DateInterval('PT' . $maximumLifetimeSeconds . 'S');
        $this->workflow = $this->clientCredentialWorkflow;
    }

    /** @param array<array-key, mixed> $actions */
    public function issue(
        AuthenticatedAccount $operator,
        Identity $account,
        RoleScope $scope,
        array $actions,
        DateTimeImmutable $expiresAt,
    ): IssuedClientCredential {
        $actions = $this->actions($scope, $actions);

        return $this->transactionManager->run(
            fn(): IssuedClientCredential => $this->workflow->issue(
                $operator,
                $account,
                $scope,
                $actions,
                $expiresAt,
                $this->maximumLifetime,
            ),
        );
    }

    /**
     * @param array<array-key, mixed> $actions
     *
     * @return list<string>
     */
    private function actions(RoleScope $scope, array $actions): array
    {
        if ('global' === $scope->kind || !array_is_list($actions) || [] === $actions || \count($actions) > 64) {
            throw new InvalidInput('credential.invalid_scope');
        }
        $normalized = [];
        foreach ($actions as $action) {
            if (!\is_string($action) || !preg_match('/\A[a-z][a-z0-9_.]{0,95}\z/', $action)) {
                throw new InvalidInput('credential.invalid_action');
            }
            $normalized[] = $action;
        }
        if (\count(array_unique($normalized)) !== \count($normalized)) {
            throw new InvalidInput('credential.invalid_scope');
        }
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    public function revoke(AuthenticatedAccount $operator, Identity $credential): void
    {
        $this->transactionManager->run(fn() => $this->workflow->revoke($operator, $credential));
    }

    public function credentials(
        AuthenticatedAccount $operator,
        ?Identity $account = null,
        ?Identity $after = null,
        int $limit = 25,
    ): ClientCredentialPage {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('credential.invalid_page');
        }

        return $this->transactionManager->read(
            function () use ($operator, $account, $after, $limit): ClientCredentialPage {
                $this->operator($operator);
                $rows = $this->clientCredentialQueries->page($account, $after, $limit);
                $more = \count($rows) > $limit;
                $items = array_map($this->view(...), \array_slice($rows, 0, $limit));
                $last = end($items);

                return new ClientCredentialPage($items, $more && false !== $last ? $last->id : null);
            },
        );
    }

    private function operator(AuthenticatedAccount $operator): void
    {
        $this->installationGuard->check();
        $current = $this->currentAccount->read($operator);
        $this->actionAccess->require($current['authority'], CoreAction::RolesManage->value);
    }

    public function credential(AuthenticatedAccount $operator, Identity $id): ClientCredential
    {
        return $this->transactionManager->read(function () use ($operator, $id): ClientCredential {
            $this->operator($operator);
            $row = $this->clientCredentialQueries->one($id);
            if (false === $row) {
                throw new OperationFailed('credential.not_found');
            }

            return $this->view($row);
        });
    }

    /** @param array<string,mixed> $row */
    private function view(array $row): ClientCredential
    {
        $actions = $this->securityQueries->clientActions($row);
        if (\count($actions) > 64 || [] === $actions
            || array_any(
                $actions,
                static fn(mixed $action): bool => !\is_string($action),
            )) {
            throw new OperationFailed('credential.unsupported_actions');
        }
        $scope = null === $row['publisher_uuid']
            ? RoleScope::publication(Identity::fromBytes((string) $row['publication_uuid']))
            : RoleScope::publisher(Identity::fromBytes((string) $row['publisher_uuid']));
        $utc = new DateTimeZone('UTC');

        return new ClientCredential(
            Identity::fromBytes((string) $row['public_uuid']),
            Identity::fromBytes((string) $row['account_uuid']),
            $scope,
            $actions,
            new DateTimeImmutable((string) $row['created_at'], $utc),
            new DateTimeImmutable((string) $row['expires_at'], $utc),
            null === $row['revoked_at'] ? null : new DateTimeImmutable((string) $row['revoked_at'], $utc),
        );
    }
}
