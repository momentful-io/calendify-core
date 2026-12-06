<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\ServiceAccountsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/** Minimal operator-owned integration identity; grants are separate explicit operations.
 * @internal
 */
final readonly class ServiceAccounts implements ServiceAccountsInterface
{
    public function __construct(
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private ServiceAccountWorkflow $serviceAccountWorkflow,
    ) {}

    public function create(AuthenticatedAccount $operator, string $username): Identity
    {
        if (!preg_match('/\A[A-Za-z0-9]{1,64}\z/', $username)) {
            throw new InvalidInput('account.invalid_username');
        }
        try {
            return $this->transactionManager->run(function () use ($operator, $username): Identity {
                return $this->serviceAccountWorkflow->create($operator, $username, $this->clock->now());
            });
        } catch (UniqueConstraintViolationException) {
            throw new OperationFailed('account.identifier_conflict');
        }
    }
}
