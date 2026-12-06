<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentsUnavailable;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Orchestration\TransactionManager;

/** Derived-only repair after the source read ends, in a separate freshly authorized transaction. @internal */
final readonly class SearchDocumentRecovery
{
    public function __construct(
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private ReadFreshness $readFreshness,
        private SearchDocumentQueries $searchDocumentQueries,
        private PublicationReadRows $publicationReadRows,
        private TitleDocumentQueries $titleDocumentQueries,
    ) {}

    public function repair(?AuthenticatedAccount $actor, SearchDocumentsUnavailable $missing): void
    {
        $this->transactionManager->recover(function () use ($actor, $missing): void {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $this->readFreshness->acquire();
            $documents = $this->searchDocumentQueries;
            $documents->lockPublications($missing->publications);
            if ($missing->titlesOnly) {
                $rows = $this->publicationReadRows->load($missing->publications);
                $readable = $access->readableBatch($rows, $account);
                if (\count($readable) !== \count($missing->publications)) {
                    throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                }
                foreach ($missing->publications as $publication) {
                    $this->titleDocumentQueries->refresh($publication);
                }

                return;
            }
            // Corpus verification can include hidden documents; Core repairs its own
            // derived index, after actor admission, without exposing or editing authored data.
            $documents->rebuildMany($missing->publications);
        });
    }
}
