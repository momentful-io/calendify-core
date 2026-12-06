<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Deletion;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\DeletionResult;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Psr\Clock\ClockInterface;

/**
 * @internal
 */
final readonly class DeletionWorkflow
{
    public function __construct(
        private ClockInterface $clock,
        private DeletionAccess $access,
        private PublicationAccess $publicationAccess,
        private DeletionAccounts $deletionAccounts,
        private DeletionQueries $deletionQueries,
        private DeletionReferences $deletionReferences,
        private DeletionChanges $deletionChanges,
    ) {}

    /** No receipt or dependent-version protocol for aggregate deletion.
     * @return array{targets:list<string>,topology:bool}
     */
    public function prepare(AuthenticatedAccount $actor, DeletionPlan $selection): array
    {
        $account = $this->publicationAccess->actor($actor, true);
        $rows = $this->access->resources($account, $selection);

        return [
            'targets' => $this->access->targets($selection, $rows),
            'topology' => $this->access->topology($selection, $rows),
        ];
    }

    /**
     * @param list<string> $targets
     *
     * @return list<Identity>
     */
    public function recipients(array $targets): array
    {
        return $this->deletionAccounts->recipients($targets);
    }

    /** @param list<Identity> $recipients */
    public function execute(AuthenticatedAccount $actor, DeletionPlan $plan, array $recipients): DeletionResult
    {
        $accounts = $this->deletionAccounts->locked($actor, $recipients);
        $account = $accounts[(string) $actor->id]['authority'];
        $locked = $this->access->resources($account, $plan);
        $plan = $this->deletionQueries->currentPlan($plan, $locked);
        $rows = $this->access->resources($account, $plan, $locked);
        $targets = $this->access->targets($plan, $rows);
        $grantRecipients = $this->deletionAccounts->checkedInternal($targets, $accounts);
        $this->deletionReferences->validate($plan, $targets, $rows);
        $parents = array_map(static fn(string $id): string => (string) $rows[$id]['id'], array_keys($plan->parents));
        $clearMain = array_map(static fn(string $id): string => (string) $rows[$id]['id'],
            array_keys($plan->clearMain),
        );
        $this->deletionChanges->erase($targets, $parents, $clearMain, $grantRecipients, $this->clock->now());
        $this->deletionChanges->audit($plan, $rows, $account, $this->clock->now());

        return new DeletionResult(array_keys($plan->targets));
    }
}
