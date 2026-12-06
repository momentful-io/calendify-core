<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Deletion;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Doctrine\DBAL\Connection;
use LogicException;

/** Only scoped-grant recipients participate; never select a dependent personal-mark owner.
 * @internal
 */
final readonly class DeletionAccounts
{
    public function __construct(
        private Connection $connection,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private DeletionQueries $deletionQueries,
    ) {}

    /**
     * @param list<Identity> $recipients
     *
     * @return array<string, array<string, mixed>>
     */
    public function locked(AuthenticatedAccount $actor, array $recipients): array
    {
        $this->installationGuard->check();

        return $this->currentAccount->lockMany($actor, $recipients);
    }

    /**
     * @param list<string> $targets
     *
     * @return list<Identity>
     */
    public function recipients(array $targets): array
    {
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('deletion.recipient_discovery_requires_autocommit');
        }
        $rows = $this->deletionQueries->grantRecipients($targets);

        return array_map(static fn(mixed $id): Identity => Identity::fromBytes((string) $id), $rows);
    }

    /**
     * @param list<string> $targets
     * @param array<string, array<string, mixed>> $accounts
     *
     * @return list<string> Internal recipients whose protecting versions must advance
     */
    public function checkedInternal(array $targets, array $accounts): array
    {
        $recipients = array_map(static fn(mixed $id): string => (string) $id,
            $this->deletionQueries->currentGrantRecipients($targets));
        $locked = array_map(static fn(array $row): string => (string) $row['id'], array_values($accounts));
        if ([] !== array_diff($recipients, $locked)) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }

        return $recipients;
    }
}
