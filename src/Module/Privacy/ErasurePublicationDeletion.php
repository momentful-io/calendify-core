<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Module\Privacy\Persistence\ErasurePublicationQueries;
use Calendify\Core\Module\Publishing\Deletion\DeletionChanges;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Psr\Clock\ClockInterface;

/** Mechanical reference removal after fresh erasure consent and genuine sole-custody checks.
 * No foreign content/marks are read or returned and no ordinary editorial permission is granted.
 *
 * @internal
 */
final readonly class ErasurePublicationDeletion
{
    public function __construct(
        private ClockInterface $clock,
        private OperationLog $operationLog,
        private ErasurePublicationQueries $erasurePublicationQueries,
        private DeletionQueries $deletionQueries,
        private DeletionChanges $deletionChanges,
    ) {}

    /** @param list<string> $ids */
    public function apply(array $ids): void
    {
        if ([] === $ids) {
            return;
        }
        $queries = $this->erasurePublicationQueries;
        [$parents, $main] = $queries->related($ids);
        $recipients = array_map(strval(...), $this->deletionQueries->currentGrantRecipients($ids));
        sort($recipients, \SORT_STRING);
        $queries->lockRecipients($recipients);
        $this->deletionChanges->erase($ids, $parents, $main, $recipients, $this->clock->now());
        $this->operationLog->record('publication.erased', 'success', $this->clock->now());
    }
}
