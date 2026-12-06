<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentsUnavailable;
use Calendify\Core\Module\Publishing\Read\SearchDocumentRecovery;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Closure;
use Doctrine\DBAL\Connection;
use LogicException;

/** Internal Core reader composition; adapters must use complete authorized application reads.
 * @internal
 * The operation composes owner capture, autocommit display reads and separately authorized native-title repair
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PersonalSources
{
    public function __construct(
        private Connection $connection,
        private Transactions $transactionManager,
        private PersonalSourceCapture $personalSourceCapture,
        private SearchDocumentRecovery $searchDocumentRecovery,
    ) {}

    /**
     * @param Closure(PersonalSourceSnapshot): T $consume
     *
     * @return T
     * @internal read-only Core callback must finish current target/run/path policy before display
     *
     * @template T
     *
     */
    public function consume(AuthenticatedAccount $actor, Closure $consume, ?Identity $run = null): mixed
    {
        if (!$this->connection instanceof ReaderConnection) {
            throw new LogicException('sql.reader_connection_required');
        }

        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->transactionManager->read(function () use ($actor, $consume, $run) {
                    if (null !== $actor->clientCredential) {
                        throw new AuthorizationDenied(
                            null,
                            'personal.interactive',
                            publicCode: 'selection.interactive_owner_required',
                        );
                    }

                    return $consume($this->personalSourceCapture->capture($actor, $run));
                });
            } catch (SearchDocumentsUnavailable $missing) {
                if ($attempt >= 1) {
                    throw new OperationFailed(
                        'evaluation.incomplete',
                        previous: $missing,
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                $this->searchDocumentRecovery->repair($actor, $missing);
            }
        }
    }
}
