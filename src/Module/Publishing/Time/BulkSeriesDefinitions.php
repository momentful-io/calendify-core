<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Doctrine\DBAL\Connection;
use Generator;
use LogicException;

/** Prepare bounded batches of rules, overrides and coverage from authorized discovery.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class BulkSeriesDefinitions
{
    public function __construct(
        private Connection $connection,
        private SeriesDefinitions $normalizer,
        private RuleQueries $ruleQueries,
        private InstallationGuard $installationGuard,
        private PublicationAccess $publicationAccess,
        private bool $temporalOnly = false,
    ) {}

    /**
     * @param list<array<string, mixed>> $publications Current authorized metadata
     *
     * @return Generator<int, list<SeriesSnapshot>>
     */
    public function batches(
        array $publications,
        string $timeVersion,
        ReadWindow $window,
        bool $absoluteOnly = false,
    ): Generator {
        $owners = $this->owners($publications);
        if ([] === $owners) {
            return;
        }
        $after = null;
        do {
            $sizes = $this->ruleQueries->bulkBatchSizes($owners, $after, $absoluteOnly);
            $this->admitSizes($sizes);
            $rows = [] === $sizes ? [] : ($this->ruleQueries)->bulkRows($sizes);
            if ([] !== $rows) {
                yield $this->snapshots($owners, $rows, $timeVersion, $window, false);
            }
            $last = end($rows);
            $after = false === $last ? null : [(string) $last['content_id'], (string) $last['id']];
        } while (500 === \count($rows));
    }

    /**
     * @param list<array<string, mixed>> $publications
     *
     * @return array<string, array<string, mixed>>
     */
    private function owners(array $publications): array
    {
        if (\count($publications) > 500) {
            throw new LogicException('reader.metadata_batch_too_large');
        }
        $owners = [];
        foreach ($publications as $publication) {
            if ('content' !== $publication['kind']) {
                throw new LogicException('evaluation.content_metadata_required');
            }
            $owners['p' . $publication['id']] = $publication;
        }

        return $owners;
    }

    /** @param list<array<string,mixed>> $rows
     */
    private function admitSizes(array $rows): void
    {
        foreach ($rows as $row) {
            if ((int) $row['parameter_bytes'] > 65536) {
                throw new InvalidInput('time.parameters_too_large');
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $owners
     * @param list<array<string, mixed>> $rows
     *
     * @return list<SeriesSnapshot>
     */
    private function snapshots(array $owners, array $rows, string $timeVersion, ReadWindow $window, bool $write): array
    {
        $ids = array_map(static fn(array $row): string => (string) $row['id'], $rows);
        $overrides = (new RuleOverrides(
            ruleQueries: $this->ruleQueries, temporalOnly: $this->temporalOnly && !$write,
        ))->load($rows);
        $generations = $this->ruleQueries->unitGenerations($ids);
        $snapshots = [];
        foreach ($rows as $row) {
            $key = (string) $row['id'];
            $owner = $owners['p' . $row['content_id']] ?? throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
            $exceptions = $this->normalizer->normalizeExceptions($overrides['r' . $key] ?? []);
            $snapshots[] = $this->normalizer->snapshot(
                $owner,
                $row,
                $exceptions,
                isset($generations[$key]) ? (string) $generations[$key] : null,
                $timeVersion,
                $window,
                $write,
            );
        }

        return $snapshots;
    }

    /**
     * @param list<SeriesSnapshot> $captured At most 500 whole units
     *
     * @return array<string, SeriesSnapshot> Keyed by r + internal rule key
     */
    public function current(?AuthenticatedAccount $actor, array $captured, ReadWindow $window): array
    {
        return $this->reload($actor, $captured, $window, false);
    }

    /** @param list<SeriesSnapshot> $captured
     *
     * @return array<string,SeriesSnapshot>
     */
    private function reload(?AuthenticatedAccount $actor, array $captured, ReadWindow $window, bool $maintenance): array
    {
        $publications = $this->currentOwners($actor, $captured, $maintenance);
        $timeVersion = $this->installationGuard->checkTemporal();
        $rules = array_map(static fn(SeriesSnapshot $snapshot): string => $snapshot->seriesKey, $captured);
        $this->admitSizes($this->ruleQueries->lockedRuleSizes($rules));
        $rows = $this->ruleQueries->lockedRuleRows($rules);
        if (\count($rows) !== \count($rules)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $snapshots = $this->snapshots($this->owners($publications), $rows, $timeVersion, $window, true);
        $indexed = [];
        foreach ($snapshots as $snapshot) {
            $indexed['r' . $snapshot->seriesKey] = $snapshot;
        }

        return $indexed;
    }

    /** @param list<SeriesSnapshot> $captured
     * @return list<array<string,mixed>>
     */
    private function currentOwners(?AuthenticatedAccount $actor, array $captured, bool $maintenance): array
    {
        $this->requireTransaction();
        if ([] === $captured || \count($captured) > 500) {
            throw new LogicException('evaluation.invalid_unit_batch');
        }
        $access = $this->publicationAccess;
        $account = $maintenance ? null : $access->actor($actor);
        $ids = array_values(
            array_unique(array_map(static fn(SeriesSnapshot $snapshot): string => $snapshot->contentKey, $captured)),
        );
        $publications = $this->ruleQueries->lockedRuleOwners($ids);
        if (\count($publications) !== \count($ids)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        if (!$maintenance && \count($access->readableBatch($publications, $account)) !== \count($publications)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }

        return $publications;
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('evaluation.capture_requires_transaction');
        }
    }

    /** Privileged local maintenance only. Never called by an ordinary read/delivery adapter.
     * @param list<SeriesSnapshot> $captured
     *
     * @return array<string,SeriesSnapshot>
     */
    public function maintenanceCurrent(array $captured, ReadWindow $window): array
    {
        return $this->reload(null, $captured, $window, true);
    }
}
