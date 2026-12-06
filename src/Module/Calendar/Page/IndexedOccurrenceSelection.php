<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/** Candidate-first selection through the existing Core authority, ordering and page projection.
 * Current policy fences, exact temporal identities and viewer/page contracts compose one candidate selection.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class IndexedOccurrenceSelection
{
    public function __construct(
        private Connection $connection,
        private CandidateCoverage $candidateCoverage,
        private PublicationReadRows $publicationReadRowsForCompact,
        private PublicationAccess $publicationAccess,
        private RoleGrants $roleGrants,
    ) {}

    public function fromRoot(CalendarPreparationScope $scope, CalendarPageRequest $page): ?CalendarReadSnapshot
    {
        if ($page->completeWindow || $scope->freshness->checks->source() || $scope->context->capturesSource()) {
            return null;
        }
        $root = (string) $scope->root['id'];
        $coverage = $this->candidateCoverage->load([$root], $page->window->evaluation);
        if (null === $coverage || $coverage[$root]['relative']) {
            return null;
        }
        $current = [$scope->root];
        $scope->context->preparedMetadata($current, array_map(strval(...), array_column($current, 'publisher_id')));
        $selected = $this->select([$root], [], $scope->context, $page, new PersonalIgnoreSet([]), scope: $scope->scope);

        return new CalendarReadSnapshot([], $scope->context, $this->connection, $selected, $page->now);
    }

    /** @param list<string> $roots
     * @param list<string> $runs
     * @param list<string> $selectedContents
     *
     * @return array{list<TemporalOccurrence>,?OccurrenceOrderKey}
     */
    public function select(
        array $roots,
        array $runs,
        CalendarReadContext $context,
        CalendarPageRequest $page,
        PersonalIgnoreSet $ignores,
        array $selectedContents = [],
        ?PersonalIgnoreSet $positive = null,
        bool $retainExtra = false,
        ?string $unitIdentity = null,
        bool $nativeOnly = false,
        ?PublicationReadScope $scope = null,
    ): array {
        $selection = new CalendarPageSelection($page->size);
        $scope ??= new PublicationReadScope(account: $context->authority(), roleGrants: $this->roleGrants);
        $retained = $offered = [];
        foreach ([false, true] as $zoned) {
            foreach ([false, true] as $selected) {
                if ($selected && [] === $selectedContents) {
                    continue;
                }
                [$prefix, $metadata] = $this->prefix(
                    $roots,
                    $runs,
                    $selectedContents,
                    $selected,
                    $zoned,
                    $context,
                    $page,
                    $ignores,
                    $positive,
                    $unitIdentity,
                    $nativeOnly,
                    $scope,
                );
                $unique = [];
                foreach ($prefix as $target => $candidate) {
                    if (isset($offered[$target])) {
                        if (0 !== $offered[$target]->compare($candidate[0])) {
                            throw new OperationFailed(
                                'evaluation.context_changed',
                                failureKind: FailureKind::Incomplete,
                                failureCode: 'evaluation.incomplete',
                            );
                        }
                        continue;
                    }
                    $offered[$target] = $candidate[0];
                    $retained[$target] = $metadata[$target];
                    $unique[] = $candidate;
                }
                $selection->offer($unique);
            }
        }
        [$items, $after] = $selection->finish($retainExtra);
        $metadata = [];
        foreach ($items as $item) {
            $metadata[(string) $item->target->publication] = $retained[$item->target->key()];
        }
        $context->preparedMetadata(
            array_values($metadata),
            array_map(strval(...), array_column($metadata, 'publisher_id')),
        );

        return [$items, $after];
    }

    /** @param list<string> $roots
     * @param list<string> $runs
     * @param list<string> $contents
     *
     * @return array{array<string,array{OccurrenceOrderKey,TemporalOccurrence}>,array<string,array<string,mixed>>}
     */
    private function prefix(
        array $roots,
        array $runs,
        array $contents,
        bool $selected,
        bool $zoned,
        CalendarReadContext $context,
        CalendarPageRequest $page,
        PersonalIgnoreSet $ignores,
        ?PersonalIgnoreSet $positive,
        ?string $unitIdentity,
        bool $nativeOnly,
        PublicationReadScope $scope,
    ): array {
        $seek = $this->resume($page, $zoned);
        $prefix = $retained = [];
        // Include the lookahead while retaining the existing 64-row blocks.
        $batchSize = 64 * (1 + intdiv($page->size, 64));
        $queries = new CandidateOrderQueries($this->connection, $batchSize);
        do {
            $rows = $selected
                ? $queries->selectedCandidates($contents, $zoned, $page->window->evaluation, $seek)
                : $queries->candidates(
                    $roots,
                    $runs,
                    $zoned,
                    $page->window->evaluation,
                    $seek,
                    $unitIdentity,
                    $nativeOnly,
                );
            $readable = $this->readable($rows, $context, $scope);
            foreach ($rows as $row) {
                $seek = [
                    (string) $row['sort_start'],
                    (string) $row['sort_date'],
                    (string) $row['target_key'],
                    (string) $row['root_id'],
                ];
                $metadata = $readable[(string) $row['content_id']] ?? null;
                if (!$this->profileIncludes($context, $metadata, $row)) {
                    continue;
                }
                $candidate = $this->accepted($row, $page, $ignores, $selected ? $positive : null);
                if (null === $candidate || isset($prefix[$candidate[1]->target->key()])) {
                    continue;
                }
                $target = $candidate[1]->target->key();
                $prefix[$target] = $candidate;
                $retained[$target] = $metadata;
                if (\count($prefix) > $page->size) {
                    break 2;
                }
            }
        } while ($batchSize === \count($rows));

        return [$prefix, $retained];
    }

    /** Native branch seeks preserve viewer civil ties, including skipped dates.
     * @return array{string,string,string,string}|null
     */
    private function resume(CalendarPageRequest $page, bool $zoned): ?array
    {
        if (null === $page->continuation) {
            return null;
        }
        $after = $page->continuation->after->position();
        $target = hex2bin($after['key']);
        if (false === $target) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $stamp = gmdate('Y-m-d H:i:s', (int) $after['seconds']) . '.' . $after['microseconds'];
        $instant = new DateTimeImmutable($stamp, new DateTimeZone('UTC'));
        $maximum = '18446744073709551615';
        if (!$zoned) {
            $boundary = $page->window->seekBoundary($instant, (int) $after['microseconds'], $after['date']);
            $tied = $boundary['dateTied'] && $boundary['date'] === $after['date'];

            return [
                $boundary['date'] . ' 00:00:00.000000',
                $boundary['date'],
                $tied ? $target : str_repeat("\0", 32),
                $tied ? $maximum : '0',
            ];
        }

        return $this->utcResume($page, $instant, $after['date'], $target, $stamp);
    }

    /** @return array{string,string,string,string} */
    private function utcResume(
        CalendarPageRequest $page,
        DateTimeImmutable $instant,
        string $date,
        string $target,
        string $stamp,
    ): array {
        $civil = $instant->setTimezone($page->window->zone)->format('Y-m-d');
        if ($civil < $date) {
            return [$stamp, '9999-12-31', str_repeat("\xff", 32), '18446744073709551615'];
        }
        if ($civil === $date) {
            return [$stamp, $instant->format('Y-m-d'), $target, '18446744073709551615'];
        }

        return [$stamp, '0000-00-00', str_repeat("\0", 32), '0'];
    }

    /** Admit current candidate metadata before final hydration; ordinary reads hold no SQL locks.
     * @param list<array<string,mixed>> $rows
     *
     * @return array<string,array<string,mixed>>
     */
    private function readable(array $rows, CalendarReadContext $context, PublicationReadScope $scope): array
    {
        $ids = array_values(array_unique(array_map(strval(...), array_column($rows, 'content_id'))));
        $metadata = [] === $ids ? [] : ($this->publicationReadRowsForCompact)->load($ids);
        $access = $this->publicationAccess;
        $account = $context->authority();
        $allowed = array_column($access->readableBatch($metadata, $account, $scope), null, 'id');

        return $allowed;
    }

    /** @param array<string,mixed>|null $metadata
     * @param array<string,mixed> $row
     *
     * @phpstan-assert-if-true array<string,mixed> $metadata
     */
    private function profileIncludes(CalendarReadContext $context, ?array $metadata, array $row): bool
    {
        return null !== $metadata
            && (null === $context->streamProfile
                || ($context->streamProfile->content((string) $metadata['type_key'])
                    && $context->streamProfile->provider((string) $row['provider_key'])));
    }

    /** @param array<string,mixed> $row
     * @return array{OccurrenceOrderKey,TemporalOccurrence}|null
     */
    private function accepted(
        array $row,
        CalendarPageRequest $page,
        PersonalIgnoreSet $ignores,
        ?PersonalIgnoreSet $positive,
    ): ?array {
        $occurrence = $this->occurrence($row);
        $target = $occurrence->target;
        $key = OccurrenceOrderKey::create($occurrence->time, $target, new ViewerOrder($page->window->zone));
        if ($ignores->target($target) || (null !== $positive && !$positive->target($target))
            || !$page->window->contains($occurrence->time)
            || (null !== $page->continuation && $key->compare($page->continuation->after) <= 0)) {
            return null;
        }

        return [$key, $occurrence];
    }

    /** @param array<string,mixed> $row */
    private function occurrence(array $row): TemporalOccurrence
    {
        $content = Identity::fromBytes((string) $row['content_uuid']);
        $series = Identity::fromBytes((string) $row['series_uuid']);
        $target = null === $row['run_id']
            ? SelectionTarget::occurrence(
                $content,
                $series,
                (string) $row['original_key'],
            )
            : SelectionTarget::personal(
                $content,
                $series,
                (string) $row['original_key'],
                Identity::fromBytes((string) $row['run_uuid']),
                PlacementPath::fromString((string) $row['placement_path']),
            );
        if (!hash_equals($target->digest(), (string) $row['target_key'])) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $columns = array_map(static fn(mixed $value): ?string => null === $value ? null : (string) $value, $row);

        return new TemporalOccurrence($target, OccurrenceTime::fromColumns($columns));
    }
}
