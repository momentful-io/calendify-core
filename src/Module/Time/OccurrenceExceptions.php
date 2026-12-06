<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Generator;

/** Common original-key exception semantics for canonical and authoritative fixed reads.
 * @internal
 */
final class OccurrenceExceptions
{
    /**
     * @param list<OccurrenceException> $exceptions
     * @param array<string, OccurrenceSlot> $slots Already charged base outputs
     * @param callable(string): bool $hasOriginal Independent of whether that original overlaps the window
     * @param ReadWindow|null $window Null applies the finite exception set without clipping; never expands recurrence
     *
     * @return array<string, OccurrenceSlot>
     */
    public function apply(array $exceptions, array $slots, ?ReadWindow $window, callable $hasOriginal): array
    {
        foreach ($exceptions as $exception) {
            if ('include' !== $exception->action && !$hasOriginal($exception->originalKey)) {
                throw new OperationFailed('evaluation.exception_original_missing');
            }
            if ($this->removes($exception)) {
                unset($slots[$exception->originalKey]);
            }
            if (null !== $exception->replacement && (null === $window || $exception->replacement->overlaps($window))) {
                $slot = new OccurrenceSlot($exception->originalKey, $exception->replacement);
                $slots[$slot->originalKey] = $slot;
            }
        }

        return $slots;
    }

    private function removes(OccurrenceException $exception): bool
    {
        return 'exclude' === $exception->action || null !== $exception->replacement;
    }

    /** Stream the independently captured, unique-original-key exception rows without building output slots.
     * @param list<OccurrenceException> $exceptions
     * @param callable(string):bool $hasOriginal
     *
     * @return Generator<int,OccurrenceSlot>
     */
    public function replacements(array $exceptions, ?ReadWindow $window, callable $hasOriginal): Generator
    {
        foreach ($exceptions as $exception) {
            if ('include' !== $exception->action && !$hasOriginal($exception->originalKey)) {
                throw new OperationFailed('evaluation.exception_original_missing');
            }
            if (null !== $exception->replacement && (null === $window || $exception->replacement->overlaps($window))) {
                yield new OccurrenceSlot($exception->originalKey, $exception->replacement);
            }
        }
    }

    /** @param list<OccurrenceException> $exceptions Already validated independently of overlap */
    public function keepsOriginal(string $key, array $exceptions): bool
    {
        foreach ($exceptions as $exception) {
            if ($key === $exception->originalKey && $this->removes($exception)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<OccurrenceException> $exceptions
     * @return array<string,true>
     */
    public function removedKeys(array $exceptions): array
    {
        $keys = [];
        foreach ($exceptions as $exception) {
            if ($this->removes($exception)) {
                $keys[$exception->originalKey] = true;
            }
        }

        return $keys;
    }
}
