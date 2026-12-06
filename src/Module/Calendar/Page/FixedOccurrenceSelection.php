<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Module\Calendar\Fixed\FixedRuleIterator;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use DateTimeImmutable;
use Generator;

/** @internal Page selection after complete fixed-source classification and exception validation. */
final readonly class FixedOccurrenceSelection
{
    public function __construct(private FixedRuleIterator $reader) {}

    /**
     * @param list<TemporalOccurrence> $exceptions All already validated/charged moved or included outputs
     *
     * @return list<array{OccurrenceOrderKey, TemporalOccurrence}>
     */
    public function candidates(
        array $exceptions,
        ViewerWindow $window,
        ?OccurrenceContinuation $continuation,
        int $size,
    ): array {
        $resume = $this->resume($continuation, $window);

        return $this->ordered($exceptions, $window, $resume)->candidates($continuation, $size + 1);
    }

    /** @return array{date:string,utc:string,date_key?:string,utc_key?:string}|null */
    private function resume(?OccurrenceContinuation $continuation, ViewerWindow $window): ?array
    {
        if (null === $continuation) {
            return null;
        }
        $position = $continuation->after->position();
        $instant = new DateTimeImmutable('@' . $position['seconds']);

        $bounds = $window->seekBoundary($instant, (int) $position['microseconds'], $position['date']);
        $resume = [
            'date' => $bounds['date'],
            'utc' => $instant->format('Y-m-d H:i:s') . '.' . $position['microseconds'],
        ];
        if ($bounds['dateTied']) {
            $resume['date_key'] = $position['key'];
        }
        if ($bounds['utcTied']) {
            $resume['utc_key'] = $position['key'];
        }

        return $resume;
    }

    /** @param list<TemporalOccurrence> $exceptions
     * @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     */
    private function ordered(array $exceptions, ViewerWindow $window, ?array $resume = null): OrderedOccurrenceMerge
    {
        $streams = [];
        foreach ($this->reader->streams($window->evaluation, $resume) as $stream) {
            $streams[] = $this->occurrences($stream);
        }
        if ([] !== $exceptions) {
            [$sorted] = (new CalendarOrdering())->page($exceptions, $window, null, \count($exceptions));
            $streams[] = (static function (array $items): Generator {
                yield from $items;
            })(
                $sorted,
            );
        }

        return new OrderedOccurrenceMerge($streams, $window, true);
    }

    /**
     * @param Generator<int, array{string, string, OccurrenceSlot}> $rows
     *
     * @return Generator<int, TemporalOccurrence>
     */
    private function occurrences(Generator $rows): Generator
    {
        foreach ($rows as [$content, $series, $slot]) {
            yield new TemporalOccurrence(
                SelectionTarget::occurrence(
                    Identity::fromBytes($content),
                    Identity::fromBytes($series),
                    $slot->originalKey,
                ), $slot->time,
            );
        }
    }

    /** Complete authorized candidates for filtering, ranking and exports; the caller orders them.
     * Drain independent domains sequentially so unopened units do not age behind another domain.
     *
     * @param list<TemporalOccurrence> $exceptions
     *
     * @return list<TemporalOccurrence>
     */
    public function complete(array $exceptions, ViewerWindow $window): array
    {
        return iterator_to_array($this->completeItems($exceptions, $window), false);
    }

    /** Stream complete domains without allocating a complete temporal array. Descending export sources may stop below their retained frontier.
     * @param list<TemporalOccurrence> $exceptions
     *
     * @return Generator<int,TemporalOccurrence>
     */
    public function completeItems(
        array $exceptions,
        ViewerWindow $window,
        ?ExportSelection $selection = null,
    ): Generator {
        foreach ($exceptions as $item) {
            if ($window->contains($item->time)) {
                yield $item;
            }
        }
        foreach ($this->reader->streams($window->evaluation, null) as $stream) {
            foreach ($this->occurrences($stream) as $item) {
                if ($selection?->canStopDescending($item)) {
                    break;
                }
                if ($window->contains($item->time)) {
                    yield $item;
                }
            }
        }
    }
}
