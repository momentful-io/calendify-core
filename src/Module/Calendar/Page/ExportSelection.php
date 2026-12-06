<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Temporal\Configuration\ExportPolicy;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Exception\ExportLimitExceeded;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;

/** Export-only bounded temporal selection, before publication/event hydration. @internal
 * Public request/time values and the existing filters/ranker/order share one collector.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class ExportSelection
{
    public readonly ?int $limit;
    public readonly bool $rollingFeed;
    /** @var array<string,TemporalOccurrence> */
    private array $selected = [];
    /** @var array<string,int|string> */
    private array $ranks = [];
    private bool $offered = false;
    private ?OccurrenceOrderKey $boundary = null;

    public function __construct(
        private readonly TypeRegistry $types,
        private readonly OccurrenceQuery $query,
        private readonly ViewerWindow $window,
        string $format,
        ExportPolicy $policy,
        string $type,
        private readonly OperationAvailability $operationAvailability,
        private readonly ReadPolicy $readPolicy,
        private readonly PublicationFilterMetadata $publicationFilterMetadata,
        private readonly PublicationCategoryQueries $publicationCategoryQueries,
        private readonly PublicationAccess $publicationAccess,
        private readonly PublicationReadRows $publicationReadRowsForCompact,
        private readonly SelectionQueries $selectionQueries,
        private readonly TextQueries $textQueries,
        private readonly TitleDocumentQueries $titleDocumentQueries,
        private readonly PersonalSourceQueries $personalSourceQueries,
        private readonly RoleGrants $roleGrants,
    ) {
        $this->limit = $policy->limit($format, $type, $query->rollingExport);
        $this->rollingFeed = $query->rollingExport && \in_array($format, ['rss', 'atom'], true);
    }

    public function hasOffered(): bool
    {
        return $this->offered;
    }

    /** Independent source subsets may refuse excess, but must not share provisional items. */
    public function fork(): self
    {
        $copy = clone $this;
        $copy->reset();

        return $copy;
    }

    /** Each source attempt/retry starts with an empty provisional selection. */
    public function reset(): void
    {
        $this->selected = $this->ranks = [];
        $this->offered = false;
        $this->boundary = null;
    }

    /** An unfiltered complete scope can refuse as soon as limit+1 authorized times are known. */
    public function simpleLimit(): ?int
    {
        return !$this->rollingFeed && !$this->query->requiresSelection() ? $this->limit : null;
    }

    /** @param iterable<TemporalOccurrence> $items */
    public function offer(CalendarReadSnapshot $snapshot, iterable $items): void
    {
        $this->offered = true;
        // Title scoring initializes native FULLTEXT once per bounded scalar set.
        // Unfiltered exports retain their smaller batches; no display payload is held here.
        $batchSize = '' === $this->query->text ? 100 : 1200;
        $batch = [];
        foreach ($items as $item) {
            $batch[] = $item;
            if ($batchSize === \count($batch)) {
                $this->batch($snapshot, $batch);
                $batch = [];
            }
        }
        if ([] !== $batch) {
            $this->batch($snapshot, $batch);
        }
    }

    /** @param list<TemporalOccurrence> $items */
    private function batch(CalendarReadSnapshot $snapshot, array $items): void
    {
        $part = new CalendarReadSnapshot(
            $items,
            $snapshot->context,
            $snapshot->connection,
            now: $snapshot->referenceTime(),
        );
        [$items] = (new CalendarPageFilters(
            types: $this->types,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationAccess: $this->publicationAccess,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
            locale: $this->query->locale,
        ))->apply($part, $this->query->filters, $this->window);
        [$items, $ranks] = (new CalendarRanking(
            operationAvailability: $this->operationAvailability,
            readPolicy: $this->readPolicy,
            selectionQueries: $this->selectionQueries,
            textQueries: $this->textQueries,
            titleDocumentQueries: $this->titleDocumentQueries,
        ))->apply($part, $items, $this->query, $this->window);
        $order = new ViewerOrder($this->window->zone);
        foreach ($items as $item) {
            if (!$this->window->contains($item->time)
                || ($this->rollingFeed
                    && !$this->pastStart(
                        $item,
                        $snapshot,
                        $order,
                    ))) {
                continue;
            }
            $this->selected[$item->target->key()] = $item;
            $digest = bin2hex($item->target->digest());
            if (!$this->rollingFeed) {
                $this->ranks[$digest] = $ranks[$digest] ?? 0;
            }
            if (!$this->rollingFeed && null !== $this->limit && \count($this->selected) > $this->limit) {
                throw new ExportLimitExceeded($this->limit);
            }
        }
        $this->trim();
    }

    private function pastStart(TemporalOccurrence $item, CalendarReadSnapshot $snapshot, ViewerOrder $order): bool
    {
        $now = $snapshot->referenceTime();
        if ('unknown' === $item->time->shape) {
            return $this->window->containsStart($item->time)
                && $item->time->startDate < $now->setTimezone($this->window->zone)->format('Y-m-d');
        }
        $key = $order->key($item->time);

        return $this->window->containsStart($item->time)
            && [$key[0], $key[1]] < [
                $now->getTimestamp(),
                (int) $now->format('u'),
            ];
    }

    private function trim(): void
    {
        if (!$this->rollingFeed || null === $this->limit || \count($this->selected) < $this->limit) {
            return;
        }
        [$ordered] = (new CalendarOrdering())->page(
            array_values($this->selected),
            $this->window,
            null,
            \count($this->selected),
        );
        $kept = \array_slice($ordered, -$this->limit);
        $this->selected = [];
        foreach ($kept as $item) {
            $this->selected[$item->target->key()] = $item;
        }
        $first = $kept[0];
        $this->boundary = OccurrenceOrderKey::create(
            $first->time,
            $first->target,
            new ViewerOrder($this->window->zone),
        );
        $this->ranks = [];
    }

    /** Only a source already proved to descend in the common complete identity order may use this boundary. */
    public function canStopDescending(TemporalOccurrence $item): bool
    {
        return null !== $this->boundary
            && OccurrenceOrderKey::create(
                $item->time,
                $item->target,
                new ViewerOrder($this->window->zone),
            )->compare($this->boundary) < 0;
    }

    /** @return list<TemporalOccurrence> */
    public function items(): array
    {
        [$ordered] = (new CalendarOrdering())->page(
            array_values($this->selected),
            $this->window,
            null,
            max(1, \count($this->selected)),
            $this->rollingFeed ? [] : $this->ranks,
        );

        return $this->rollingFeed ? array_reverse($ordered) : $ordered;
    }
}
