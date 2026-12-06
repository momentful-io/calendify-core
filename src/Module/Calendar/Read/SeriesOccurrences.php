<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\SeriesOccurrencesInterface;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Authorized single-unit consumer. Calendar discovery/hydration is a separate caller.
 * Its dependencies are the concrete unit policy/evaluator/cache and public DTOs.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class SeriesOccurrences implements SeriesOccurrencesInterface
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private Transactions $transactionManager,
        private ReadFreshness $readFreshness,
        private OccurrenceCache $occurrenceCache,
        private ?ReadPolicy $policies = null,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @return list<TemporalOccurrence> Complete unit output in the requested window, without editorial display fields */
    public function read(?AuthenticatedAccount $actor, Identity $content, Identity $series, ReadWindow $window): array
    {
        $window = new ReadWindow(
            $window->dateFrom,
            $window->dateUntil,
            $window->utcFrom,
            $window->utcUntil,
            $this->readLimits->maxWindowDays,
        );
        if (!$this->connection instanceof ReaderConnection) {
            throw new LogicException('sql.reader_connection_required');
        }

        $evaluator = $this->seriesEvaluator;
        $definitions = $this->seriesDefinitions;
        $cache = $this->occurrenceCache;

        return $this->transactionManager->read(
            function () use ($actor, $content, $series, $window, $definitions, $cache, $evaluator): array {
                $snapshot = $definitions->capture($actor, $content, $series, $window);
                $state = $this->readFreshness->acquire($this->policies);
                $loaded = $cache->loadBatch([$snapshot]);
                if ($state->checks->derived()) {
                    $loaded = $cache->verifyBatch([$snapshot], $loaded, $evaluator);
                }
                $slots = $loaded['r' . $snapshot->seriesKey] ?? $evaluator->evaluate(
                    $snapshot->rule,
                    $snapshot->exceptions,
                    $window,
                );

                return array_map(
                    static fn(OccurrenceSlot $slot): TemporalOccurrence => new TemporalOccurrence(
                        SelectionTarget::occurrence($content, $series, $slot->originalKey), $slot->time,
                    ),
                    $slots,
                );
            },
        );
    }
}
