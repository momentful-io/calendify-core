<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Deletion\DeletionAccounts;
use Doctrine\DBAL\Connection;

/** Completion metadata and lock ordering; document preparation and graph application are separate.
 * @internal
 */
final readonly class ImportCompletionWorkflow
{
    public function __construct(
        private Connection $connection,
        private ImportRunWorkflow $runs,
        private ImportReconciliationPlan $planner,
        private ImportRetirement $retirement,
        private ImportSourceWorkflow $importSourceWorkflow,
        private DeletionAccounts $deletionAccounts,
    ) {
        if (!$runs->usesConnection($connection) || !$planner->usesConnection($connection)
            || !$retirement->usesConnection($connection)) {
            throw new InvalidInput('import.connection_mismatch');
        }
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /** @return array{replay: ?ImportRunView, deletion: ?DeletionPlan, targets: list<string>, topology: bool} */
    public function inspect(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        ImportPlan $input,
        ?DeletionPlan $accepted = null,
        bool $requireAccepted = false,
    ): array {
        $row = $this->importSourceWorkflow->lock($actor, $source);
        $replay = $this->runs->completion($row, $run, $input);
        if (null !== $replay) {
            return ['replay' => $replay, 'deletion' => null, 'targets' => [], 'topology' => false];
        }
        $prepared = $this->planner->prepare($row, $source, $input);
        if ($requireAccepted) {
            $this->retirement->requireAccepted($prepared['plan'], $accepted);
        }

        return ['replay' => null, 'deletion' => $prepared['plan']] + $this->retirement->metadata(
            $prepared['plan'],
            $prepared['rows'],
        );
    }

    /**
     * @param list<string> $targets
     *
     * @return list<Identity>
     */
    public function recipients(array $targets): array
    {
        return $this->retirement->recipients($targets);
    }

    /** @param list<Identity> $recipients */
    public function execute(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        ImportPlan $input,
        ?DeletionPlan $accepted,
        array $recipients,
        bool $topologyHeld,
    ): ImportRunView {
        // All account guards precede publisher/source/resource guards, including when deleting scoped grants.
        $this->deletionAccounts->locked($actor, $recipients);
        $row = $this->importSourceWorkflow->lock($actor, $source);

        return $this->runs->finish(
            $row,
            $run,
            $input,
            function () use ($row, $actor, $source, $input, $accepted, $recipients, $topologyHeld): void {
                $prepared = $this->planner->prepare($row, $source, $input);
                $this->retirement->requireAccepted($prepared['plan'], $accepted);
                $this->retirement->requireTopology($prepared['plan'], $prepared['rows'], $topologyHeld);
                $this->retirement->execute($row, $actor, $prepared['plan'], $prepared['rows'], $recipients);
            },
        );
    }
}
