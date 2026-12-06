<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Operations\DiagnosticsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Operations\Persistence\DiagnosticsQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Log\OperationalRecords;
use DateTimeZone;
use DomainException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Throwable;

/** Bounded operator projections without content hydration, background history or serving bypass.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Diagnostics implements DiagnosticsInterface
{
    public function __construct(
        private ClockInterface $clock,
        private JsonFileLogger $logs,
        private ServingAdmission $servingAdmission,
        private TransactionManager $transactionManager,
        private DiagnosticsQueries $diagnosticsQueries,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
    ) {}

    public function health(): array
    {
        $started = hrtime(true);
        $status = 'ready';
        $code = 'installation.ready';
        try {
            $this->servingAdmission->check();
        } catch (DomainException $failure) {
            $status = 'blocked';
            $code = \in_array(
                $failure->getMessage(),
                ['installation.incompatible_or_maintenance', 'installation.unsupported_or_incomplete_schema'],
                true,
            ) ? $failure->getMessage() : 'installation.not_ready';
        } catch (Throwable) {
            $status = 'unavailable';
            $code = 'installation.unavailable';
        }

        return [
            'status' => $status,
            'code' => $code,
            'elapsedMs' => round((hrtime(true) - $started) / 1000000, 3),
            'phpVersion' => \PHP_VERSION,
            'peakMemoryBytes' => memory_get_peak_usage(true),
        ];
    }

    public function logs(
        AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 100,
        ?string $action = null,
        ?string $result = null,
        ?string $channel = null,
    ): array {
        $this->validateAudit($limit, $action, $result);

        return $this->transactionManager->read(
            function () use ($actor, $after, $limit, $action, $result, $channel): array {
                $this->administrator($actor);
                $page = $this->logs->read(
                    $this->clock->now(),
                    $limit,
                    null === $after ? null : (string) $after,
                    $action,
                    $result,
                    $channel,
                );
                $items = array_map(static fn(array $row): array => [
                    'id' => $row['id'],
                    'occurredAt' => $row['occurredAt'],
                    'action' => $row['event'],
                    'result' => $row['result'] ?? 'unknown',
                    'actor' => $row['actor'] ?? null,
                    'resource' => $row['resource'] ?? null,
                    'correlation' => $row['correlation'] ?? null,
                ], $page['items']);
                $last = end($items);

                return [
                    'items' => $items,
                    'next' => $page['more'] && false !== $last ? $last['id'] : null,
                    'ignoredLines' => $page['ignoredLines'],
                ];
            },
        );
    }

    private function validateAudit(int $limit, ?string $action, ?string $result): void
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidInput('diagnostics.invalid_input');
        }
        foreach ([$action, $result] as $value) {
            if (null !== $value && !preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/D', $value)) {
                throw new InvalidInput('diagnostics.invalid_input');
            }
        }
    }

    private function administrator(AuthenticatedAccount $actor): void
    {
        $account = $this->publicationAccess->actor($actor);
        $this->actionAccess->require($account, CoreAction::RolesManage->value);
    }

    public function pruneLogs(AuthenticatedAccount $actor): int
    {
        $this->transactionManager->read(fn() => $this->administrator($actor));

        return $this->logs->prune($this->clock->now());
    }

    public function statistics(AuthenticatedAccount $actor): array
    {
        return $this->transactionManager->read(function () use ($actor): array {
            $this->administrator($actor);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $since = $now->modify('-30 days')->format('Y-m-d H:i:s.u');
            $at = $now->format('Y-m-d H:i:s.u');
            $queries = $this->diagnosticsQueries;

            return [
                'asOf' => $at,
                'since' => $since,
                'accounts' => $this->counts($queries->accounts($since, $at)),
                'publications' => $this->counts($queries->publications($since, $at)),
                'dailyCreated' => $this->counts($queries->dailyCreated($since, $at)),
            ];
        });
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,int|string>>
     */
    private function counts(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach ($row as $key => $value) {
                $row[$key] = \in_array($key, ['total', 'created_last_30_days'], true) ? (int) $value : (string) $value;
            }
        }

        return $rows;
    }

    public function errors(AuthenticatedAccount $actor, #[SensitiveParameter] string $input, int $limit = 100): array
    {
        return $this->transactionManager->read(function () use ($actor, $input, $limit): array {
            $this->administrator($actor);

            return OperationalRecords::errors($input, $limit);
        });
    }
}
