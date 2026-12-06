<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;
use Iterator;
use LogicException;

/** @internal Merge complete authorized source frontiers; never stop inside an uncollected time bucket. */
final class OrderedOccurrenceMerge
{
    private readonly ViewerOrder $order;
    private readonly CalendarFrontiers $heap;
    /** @var array<string, SelectionTarget> */
    private array $identities = [];

    /** @param list<Iterator<int, TemporalOccurrence>> $streams Each stream is monotone in viewer instant/microsecond/civil-date */
    public function __construct(
        private readonly array $streams,
        private readonly ViewerWindow $window,
        private readonly bool $identityOrdered = false,
    ) {
        $this->order = new ViewerOrder($window->zone);
        $this->heap = new CalendarFrontiers();
        foreach ($streams as $index => $stream) {
            $stream->rewind();
            $this->push($index);
        }
    }

    /** @param array{0:int,1:int,2:string,3?:string}|null $previous */
    private function push(int $index, ?array $previous = null): void
    {
        $stream = $this->streams[$index];
        if (!$stream->valid()) {
            return;
        }
        $time = $this->order->key($stream->current()->time);
        if ($this->identityOrdered) {
            $time[] = bin2hex($stream->current()->target->digest());
        }
        if (null !== $previous && $time < $previous) {
            throw new LogicException('reader.unordered_candidates');
        }
        $this->heap->insert([$time, $index]);
    }

    /** @return list<array{OccurrenceOrderKey, TemporalOccurrence}> Exact prefix, enough for size+1 global selection */
    public function candidates(?OccurrenceContinuation $continuation, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidInput('reader.invalid_page_size');
        }
        $page = [];
        while (!$this->heap->isEmpty()) {
            foreach (($this->identityOrdered ? $this->one() : $this->bucket()) as [$key, $occurrence]) {
                if (null !== $continuation && $key->compare($continuation->after) <= 0) {
                    continue;
                }
                $page[] = [$key, $occurrence];
                if (\count($page) === $limit) {
                    return $page;
                }
            }
        }

        return $page;
    }

    /** Already identity-ordered streams need only the next candidate, never a complete tie bucket.
     * @return list<array{OccurrenceOrderKey,TemporalOccurrence}>
     */
    private function one(): array
    {
        [$previous, $index] = $this->heap->extract();
        $stream = $this->streams[$index];
        $occurrence = $stream->current();
        $key = OccurrenceOrderKey::create($occurrence->time, $occurrence->target, $this->order);
        $this->identity($key, $occurrence->target);
        $stream->next();
        $this->push($index, $previous);

        return $this->window->contains($occurrence->time) ? [[$key, $occurrence]] : [];
    }

    private function identity(OccurrenceOrderKey $key, SelectionTarget $target): void
    {
        $digest = $key->key();
        if (isset($this->identities[$digest]) && !$this->identities[$digest]->sameAs($target)) {
            throw new OperationFailed('selection.hash_collision');
        }
        $this->identities[$digest] = $target;
    }

    /** @return list<array{OccurrenceOrderKey, TemporalOccurrence}> */
    private function bucket(): array
    {
        $boundary = $this->heap->top()[0];
        $bucket = [];
        do {
            [$time, $index] = $this->heap->extract();
            $stream = $this->streams[$index];
            $occurrence = $stream->current();
            if ($this->window->contains($occurrence->time)) {
                $key = OccurrenceOrderKey::create($occurrence->time, $occurrence->target, $this->order);
                $this->identity($key, $occurrence->target);
                $bucket[] = [$key, $occurrence];
            }
            $stream->next();
            $this->push($index, $time);
        } while (!$this->heap->isEmpty() && $this->heap->top()[0] === $boundary);
        usort($bucket, function (array $left, array $right): int {
            return $left[0]->compare($right[0]);
        });

        return $bucket;
    }
}
