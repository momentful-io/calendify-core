<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Time\RuleExceptions;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use LogicException;

/** Capture one authorized unit. BulkSeriesDefinitions captures whole-calendar definitions in batches.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class SeriesDefinitions
{
    /** Closed authored source; derived validation tickets/guards are not semantic dependencies. */
    private RuleExceptions $patches;

    public function __construct(
        private Connection $connection,
        private SeriesEvaluator $evaluator,
        private PublicationAccess $publicationAccess,
        private InstallationGuard $installationGuard,
        private RuleQueries $ruleQueries,
        private RuleOverrides $ruleOverrides,
    ) {
        $this->patches = new RuleExceptions();
    }

    public function capture(
        ?AuthenticatedAccount $actor,
        Identity $content,
        Identity $series,
        ReadWindow $window,
        bool $write = false,
    ): SeriesSnapshot {
        if ($write && !$this->connection->isTransactionActive()) {
            throw new LogicException('evaluation.capture_requires_transaction');
        }
        $access = $this->publicationAccess;
        $account = $access->actor($actor);
        $publication = $access->metadata($content, $write);
        if (false === $publication || 'content' !== $publication['kind']
            || !$access->readable(
                $publication,
                $account,
            )) {
            throw new AuthorizationDenied($account, 'time.read', $content, 'resource.not_found');
        }
        $timeVersion = $this->installationGuard->checkTemporal();
        $size = $this->ruleQueries->singleRuleSize($series, $publication, $write);
        if (false === $size) {
            throw new AuthorizationDenied($account, 'time.read', $content, 'resource.not_found');
        }
        $row = $this->admittedRow($size, $write);
        $groups = $this->ruleOverrides->load([$row]);
        $overrides = $this->normalizeExceptions($groups['r' . $row['id']] ?? []);
        $generation = $this->ruleQueries->singleGeneration($row);

        return $this->snapshot(
            $publication,
            $row,
            $overrides,
            false === $generation ? null : (string) $generation,
            $timeVersion,
            $window,
            $write,
        );
    }

    /** @param array<string,mixed> $size Locked authored rule metadata
     * @return array<string,mixed>
     */
    private function admittedRow(array $size, bool $write): array
    {
        if ((int) $size['parameter_bytes'] > 65536) {
            throw new InvalidInput('time.parameters_too_large');
        }
        $row = $this->ruleQueries->singleRuleRow($size, $write);
        if (false === $row) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }

        return $row;
    }

    /**
     * @param iterable<array<string, mixed>> $rows Ordered by the rule's unique original_key index
     *
     * @return array{list<OccurrenceException>, string}
     */
    public function normalizeExceptions(iterable $rows): array
    {
        $exceptions = [];
        $guard = hash_init('sha256');
        foreach ($rows as $row) {
            $guardRow = $row;
            $guardRow['patch'] = $row['patch_guard'] ?? hash('sha256', (string) $row['patch']);
            unset($guardRow['patch_guard']);
            ksort($guardRow, \SORT_STRING);
            $encoded = serialize($guardRow);
            hash_update($guard, $encoded);
            $normalized = array_map(static fn(mixed $value): ?string => null === $value ? null : (string) $value, $row);
            $exceptions[] = $this->patches->parse($normalized);
        }
        usort(
            $exceptions,
            static fn(OccurrenceException $first, OccurrenceException $second): int => strcmp(
                $first->originalKey,
                $second->originalKey,
            ),
        );

        return [$exceptions, hash_final($guard, true)];
    }

    /**
     * Shared single/bulk capture normalization; caller holds current owner/source locks.
     *
     * @param array<string, mixed> $publication
     * @param array<string, mixed> $row
     * @param array{list<OccurrenceException>, string} $overrides
     */
    public function snapshot(
        array $publication,
        array $row,
        array $overrides,
        ?string $generation,
        string $timeVersion,
        ReadWindow $window,
        bool $write = false,
    ): SeriesSnapshot {
        if ($write && !$this->connection->isTransactionActive()) {
            throw new LogicException('evaluation.capture_requires_transaction');
        }
        if ((string) $row['content_id'] !== (string) $publication['id']) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $rule = $this->ruleInput(
            Identity::fromBytes((string) $publication['public_uuid']),
            Identity::fromBytes((string) $row['public_uuid']),
            $row,
        );
        [$exceptions, $overrideGuard] = $overrides;
        $fingerprint = $this->evaluator->fingerprint($rule, $exceptions, $timeVersion);
        $guard = hash(
            'sha256',
            serialize([$publication['version'], $publication['access_version'], $row, $overrideGuard, $timeVersion]),
            true,
        );

        return new SeriesSnapshot(
            (string) $publication['id'], (string) $row['id'], $guard, $generation,
            $rule, $exceptions, $fingerprint, $window, $write, $this->evaluator->preparationIdentity($timeVersion),
        );
    }

    /** @param array<string, mixed> $row */
    public function ruleInput(Identity $content, Identity $series, array $row): RuleInput
    {
        $fields = [];
        foreach (
            [
                'version',
                'shape',
                'start_date',
                'end_date',
                'local_start',
                'local_end',
                'timezone',
                'offset_days',
                'duration_seconds',
                'duration_mode',
                'fold_policy',
                'end_fold_policy',
                'gap_policy',
                'rrule',
                'calendar_key',
                'variant_key',
                'start_utc',
                'end_utc',
            ] as $field
        ) {
            $fields[$field] = null === $row[$field] ? null : (string) $row[$field];
        }

        return new RuleInput($content, $series, (string) $row['provider_key'], $fields, (string) $row['parameters']);
    }
}
