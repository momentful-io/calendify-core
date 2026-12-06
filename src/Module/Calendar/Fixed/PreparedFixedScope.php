<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Fixed;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedScopeQuery;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Closure;
use Doctrine\DBAL\Connection;
use LogicException;

/** Verified temporal facts. Current publication and source authorization precedes every yield.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PreparedFixedScope
{
    /**
     * @param list<string>|null $rules exact authorized authored-rule keys
     * @param list<string> $followedRoots Current authorized root keys whose direct fixed members are deferred
     * @param list<string>|null $contents already authorized internal content keys, never adapter input
     * @param (Closure(array<string,mixed>):bool)|null $filter owner-local intent after current authority
     */
    public function __construct(
        private Connection $connection,
        public string $id,
        private ?AccountAuthority $account,
        private PublicationReadScope $policy,
        private PublicationAccess $publicationAccess,
        private FixedReadQueries $fixedReadQueries,
        private PublicationReadRows $publicationReadRowsForCompact,
        private ?array $contents = null,
        private ?Closure $filter = null,
        private ?array $rules = null,
        public string $sourcePredicate = '1',
        private array $followedRoots = [],
        private bool $preferTemporalMembership = false,
        private ?CalendarReadContext $metadataContext = null,
        private bool $useMemberLeadingUtc = false,
        private bool $exportProjection = false,
    ) {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $id)) {
            throw new LogicException('reader.invalid_fixed_scope');
        }
        foreach ([...($contents ?? []), ...($rules ?? []), ...$followedRoots] as $content) {
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $content)) {
                throw new LogicException('reader.invalid_fixed_scope');
            }
        }
    }

    /**
     * @param list<string> $contents current authorized required public owners, not per-calendar copies
     * @param (Closure(array<string,mixed>):bool)|null $filter
     */
    public static function forContents(
        Connection $connection,
        array $contents,
        ?AccountAuthority $account,
        PublicationReadScope $policy,
        PublicationAccess $publicationAccess,
        FixedReadQueries $fixedReadQueries,
        PublicationReadRows $publicationReadRowsForCompact,
        ?Closure $filter = null,
    ): self {
        return new self(
            connection: $connection,
            id: $contents[0] ?? '1',
            account: $account,
            policy: $policy,
            publicationAccess: $publicationAccess,
            fixedReadQueries: $fixedReadQueries,
            publicationReadRowsForCompact: $publicationReadRowsForCompact,
            contents: array_values(array_unique($contents)),
            filter: $filter,
        );
    }

    /**
     * @param list<string> $wholeContents entire currently required public contents
     * @param list<string> $followedRoots Current authorized root keys
     * @param list<string> $rules exact currently required authored rule keys
     * @param (Closure(array<string,mixed>):bool)|null $filter
     */
    public static function forSelection(
        Connection $connection,
        array $wholeContents,
        array $rules,
        ?AccountAuthority $account,
        PublicationReadScope $policy,
        PublicationAccess $publicationAccess,
        FixedReadQueries $fixedReadQueries,
        PublicationReadRows $publicationReadRowsForCompact,
        ?Closure $filter = null,
        array $followedRoots = [],
    ): self {
        return new self(
            connection: $connection,
            id: $wholeContents[0] ?? $rules[0] ?? '1',
            account: $account,
            policy: $policy,
            publicationAccess: $publicationAccess,
            fixedReadQueries: $fixedReadQueries,
            publicationReadRowsForCompact: $publicationReadRowsForCompact,
            contents: array_values(array_unique($wholeContents)),
            filter: $filter,
            rules: array_values(
                array_unique($rules),
            ),
            followedRoots: $followedRoots,
        );
    }

    /** Persistence receives the selected keys, without the application authorization scope. */
    public function query(): FixedScopeQuery
    {
        $this->requireConnection($this->connection);

        return new FixedScopeQuery(
            $this->id, $this->contents, $this->rules,
            $this->followedRoots, $this->preferTemporalMembership, $this->sourcePredicate, $this->useMemberLeadingUtc,
        );
    }

    public function requireConnection(Connection $connection): void
    {
        if ($connection !== $this->connection) {
            throw new LogicException('reader.discovery_connection_mismatch');
        }
        $this->policy->requireAccount($this->account);
    }

    /**
     * @param list<array<string, mixed>> $rows At most 500 ordered facts, before any global page truncation
     *
     * @return list<array<string, mixed>>
     */
    public function readable(array $rows): array
    {
        $this->requireConnection($this->connection);
        $ids = array_values(array_unique(array_map(static fn(array $row): string => (string) $row['content_id'], $rows)),
        );
        $metadata = (new PublicationReadRows($this->connection, true, includeModified: $this->exportProjection))->load(
            $ids,
        );
        $allowed = [];
        foreach (($this->publicationAccess)->readableBatch($metadata, $this->account, $this->policy) as $row) {
            if ('content' === $row['kind']) {
                $allowed['p' . $row['id']] = $row;
            }
        }

        $visible = [];
        foreach ($rows as $row) {
            $current = $allowed['p' . $row['content_id']] ?? null;
            if (null === $current) {
                continue;
            }
            if ($this->connection->isTransactionActive()) {
                $this->requireSourceMetadata($row, $current);
            }
            $visible[] = $row;
        }
        if ($this->connection->isTransactionActive()) {
            $this->lockRules($visible);
        }
        $this->metadataContext?->captureNativeMetadata(array_values($allowed), $this->exportProjection);
        $visible = $this->followedCandidates($visible);

        return array_values(
            array_filter($visible, fn(array $row): bool => null === $this->filter || ($this->filter)($row)),
        );
    }

    /**
     * @param array<string,mixed> $source
     * @param array<string,mixed> $current
     */
    private function requireSourceMetadata(array $source, array $current): void
    {
        // A fixed child's canonical parent does not determine its audience or fixed time.
        // Write-side consumers retain source/rule fences. Ordinary display consumers
        // use autocommit admission and skip these write-side comparisons.
        foreach (
            [
                'publisher_id',
                'kind',
                'visibility',
                'state',
                'moderation_state',
                'default_locale',
                'access_version',
                'type_key',
                'event_status',
                'spoken_locale',
            ] as $field
        ) {
            $before = $source['source_' . $field] ?? null;
            $after = $current[$field] ?? null;
            if ((null === $before ? null : (string) $before) !== (null === $after ? null : (string) $after)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
        }
    }

    /** Called only inside an active caller transaction; shared rule locks last until that transaction ends.
     * Ordinary autocommit display skips this method.
     *
     * @param list<array<string,mixed>> $rows at most 500 candidates, already currently authorized
     */
    private function lockRules(array $rows): void
    {
        if ([] === $rows) {
            return;
        }
        $rules = $this->fixedReadQueries->currentRules($rows);
        $byId = [];
        foreach ($rules as $rule) {
            $byId['r' . $rule['id']] = $rule;
        }
        foreach ($rows as $row) {
            $current = $byId['r' . $row['id']] ?? null;
            if (null === $current || (string) $current['content_id'] !== (string) $row['content_id']
                || $current['public_uuid'] !== $row['series_uuid']
                || $current['read_guard'] !== $row['source_rule_guard']) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
        }
    }

    /** @param list<array<string,mixed>> $visible Currently authorized candidates; rule locks exist only in an active caller transaction
     * @return list<array<string,mixed>>
     */
    private function followedCandidates(array $visible): array
    {
        if ([] === $this->followedRoots || [] === $visible) {
            return $visible;
        }
        $roots = json_encode($this->followedRoots, \JSON_THROW_ON_ERROR);
        // A relational root set avoids the optimizer constructing roots*candidates IN ranges.
        $followed = array_fill_keys(
            array_map(strval(...), $this->fixedReadQueries->followedCandidates($visible, $roots)),
            true,
        );
        foreach ($visible as &$row) {
            $row['source_followed'] = isset($followed[(string) $row['content_id']]);
        }
        unset($row);
        // A canonical exceptional follow is also in the public intent scope. That must
        // not let its unmodified native original back in through the explicit-mark test.
        $visible = array_values(array_filter($visible, fn(array $row): bool
            => (bool) $row['source_followed']
            || \in_array((string) $row['content_id'], $this->contents ?? [], true)
            || \in_array((string) $row['id'], $this->rules ?? [], true)));

        return $visible;
    }

    /** @param list<TemporalOccurrence> $page
     * @return list<array<string, mixed>> Current authorized page metadata, never cached permission
     */
    public function pageMetadata(array $page): array
    {
        $this->requireConnection($this->connection);
        $ids = array_values(
            array_unique(array_map(static fn($item): string => $item->target->publication->bytes(), $page)),
        );
        $metadata = $this->publicationReadRowsForCompact;
        $access = $this->publicationAccess;
        $readable = [];
        foreach (array_chunk($ids, 500) as $batch) {
            $rows = $metadata->loadPublic($batch);
            $rows = $access->readableBatch($rows, $this->account, $this->policy);
            if (\count($rows) !== \count($batch)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            array_push($readable, ...$rows);
        }

        return $readable;
    }
}
