<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Operations\Importing\CompletionsInterface;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Doctrine\DBAL\Connection;

/** Explicit complete-source confirmation after every complete graph has committed.
 * @internal
 */
final readonly class ImportCompletions implements CompletionsInterface
{
    public function __construct(
        Connection $connection,
        private ImportInputs $inputs,
        private ImportCompletionWorkflow $workflow,
        private Transactions $transactionManager,
        private TopologyLock $topologyLock,
    ) {
        if (!$inputs->usesConnection($connection) || !$workflow->usesConnection($connection)) {
            throw new InvalidInput('import.connection_mismatch');
        }
    }

    /** A null plan means no missing target, or an already completed request. */
    public function preview(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        BoundedDocument $document,
    ): ?DeletionPlan {
        $input = $this->inputs->prepare($actor, $source, $document);

        return $this->transactionManager->run(
            fn(): ?DeletionPlan => $this->workflow->inspect(
                $actor,
                $source,
                $run,
                $input,
            )['deletion'],
        );
    }

    public function complete(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        BoundedDocument $document,
        ?DeletionPlan $accepted = null,
    ): ImportRunView {
        if (null !== $accepted && count($accepted->parents) + count($accepted->clearMain) > 100000) {
            throw new InvalidInput('deletion.plan_too_large_or_empty');
        }
        $input = $this->inputs->prepare($actor, $source, $document);
        // Without approved removals, execute the ordinary guarded completion once.
        // A newly missing target still requires an explicit preview/accepted plan;
        // retirement recipient/topology discovery is needed only for that plan.
        if (null === $accepted) {
            return $this->transactionManager->run(
                fn(): ImportRunView => $this->workflow->execute($actor, $source, $run, $input, null, [], false),
            );
        }
        $preview = $this->transactionManager->run(
            fn(): array => $this->workflow->inspect($actor, $source, $run, $input, $accepted, true),
        );
        if (null !== $preview['replay']) {
            return $preview['replay'];
        }
        // Discover grant recipients only after releasing preview locks. Never discover personal-mark owners.
        $recipients = $this->workflow->recipients($preview['targets']);
        $operation = fn(): ImportRunView => $this->transactionManager->run(
            fn(): ImportRunView => $this->workflow->execute(
                $actor,
                $source,
                $run,
                $input,
                $accepted,
                $recipients,
                $preview['topology'],
            ),
        );

        return $preview['topology'] ? ($this->topologyLock)->run($operation) : $operation();
    }
}
