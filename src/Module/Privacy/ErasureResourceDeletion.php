<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\Persistence\ErasurePublisherQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** Selected current sole-resource actions inside the confirmed erasure transaction.
 * No creator/grant-to-owner inference and no unsupported resource fallthrough.
 * Publishing/publication/media/run lifecycles and log/clock collaborators
 * remain visible in this one atomic coordinator; flattening them would hide policy boundaries.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ErasureResourceDeletion
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private OperationLog $operationLog,
        private ErasureResourceChecks $erasureResourceChecks,
        private ErasureRunDeletion $erasureRunDeletion,
        private ErasurePublicationDeletion $erasurePublicationDeletion,
        private Media\ErasureMediaDeletion $erasureMediaDeletion,
        private ErasurePublisherQueries $erasurePublisherQueries,
    ) {}

    /** The caller owns the outer non-retried transaction; the external success log follows commit.
     * @param list<OwnershipTarget> $resources
     */
    public function apply(Identity $subject, array $resources): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        $publications = $this->erasureResourceChecks->selected($subject, $resources);
        $this->imports($resources, $publications);
        $this->erasureRunDeletion->apply($subject, $resources, $this->clock->now());
        $this->erasurePublicationDeletion->apply($publications);
        $this->erasureMediaDeletion->reserve($subject, $resources, $this->clock);
        $queries = $this->erasurePublisherQueries;
        foreach ($resources as $resource) {
            if ('publisher' !== $resource->kind) {
                continue;
            }
            $publisher = $queries->resource($resource->id);
            if (false === $publisher) {
                continue; // Same identity already deleted; never repoint to another resource.
            }
            $internal = (string) $publisher['id'];
            if (!$queries->soleOwner($internal, $subject) || !$queries->supported($internal)) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
            $queries->remove($internal, 'user' === $publisher['kind']);
            $this->operationLog->record('publisher.erased', 'success', $this->clock->now());
        }
    }

    /** Intrinsic source children must be removed before the selected publication FK targets.
     * @param list<OwnershipTarget> $resources
     * @param list<string> $publications
     */
    private function imports(array $resources, array $publications): void
    {
        $publishers = $this->erasurePublisherQueries;
        foreach ($resources as $resource) {
            if ('publisher' !== $resource->kind) {
                continue;
            }
            $publisher = $publishers->resource($resource->id);
            if (false !== $publisher) {
                $publishers->removeImports((string) $publisher['id'], $publications);
            }
        }
    }
}
