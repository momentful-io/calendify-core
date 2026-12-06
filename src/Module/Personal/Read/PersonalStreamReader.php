<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\PersonalStreamReaderInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Module\Calendar\Page\PageWindowAdmission;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;

/** Complete owner-bound page using shared calendar policy, ordering, hydration and cursor signing.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PersonalStreamReader implements PersonalStreamReaderInterface
{
    public function __construct(
        private PersonalOccurrences $temporal,
        private PersonalPageProjection $projection,
        private SignedReadCursor $cursors,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    public function read(AuthenticatedAccount $actor, OccurrenceQuery $query): PersonalStreamPage
    {
        return $this->readUsing($this->temporal, $actor, $query);
    }

    private function readUsing(
        PersonalOccurrences $source,
        AuthenticatedAccount $actor,
        OccurrenceQuery $query,
    ): PersonalStreamPage {
        if ($query->collectionWindow) {
            throw new InvalidInput('reader.collection_context_required');
        }
        $request = (new PageWindowAdmission($this->cursors, $this->readLimits->maxWindowDays))->admit($query);
        if ('' !== $query->text) {
            $source = $source->forSearch();
        }

        try {
            return $source->consume(
                $actor,
                $request->window->evaluation,
                fn($snapshot, array $runs): PersonalStreamPage => $this->projection->page(
                    $snapshot,
                    $query,
                    $request,
                    $runs,
                ),
                $request,
            );
        } catch (DriverException $failure) {
            // Demand recovery follows the autocommit source callback in a separate
            // transaction. Its returned deadline reaches this boundary after that
            // recovery transaction rolls back; the ordinary read has no SQL transaction.
            if (\in_array((int) $failure->getCode(), [188, 1969, 3024], true)) {
                throw new OperationFailed(
                    'evaluation.incomplete',
                    previous: $failure,
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            if ($failure instanceof RetryableException || \in_array((int) $failure->getCode(), [3572], true)) {
                throw new OperationFailed(
                    'evaluation.concurrent_change',
                    previous: $failure,
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            throw $failure;
        }
    }

    public function favoriteSessions(AuthenticatedAccount $actor, OccurrenceQuery $query): PersonalStreamPage
    {
        $query = $query->withFilters($query->filters->withFavorites());

        return $this->readUsing($this->temporal->favoriteSessions(), $actor, $query);
    }
}
