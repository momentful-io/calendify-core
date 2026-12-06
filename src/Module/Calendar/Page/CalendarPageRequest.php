<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Closure;
use DateTimeImmutable;
use LogicException;

/** @internal Admitted page selection, still provisional until the complete current source context is checked. */
final readonly class CalendarPageRequest
{
    public function __construct(
        public ViewerWindow $window,
        public ?OccurrenceContinuation $continuation,
        public int $size,
        public bool $completeWindow = false,
        public ?DateTimeImmutable $now = null,
        public bool $exportProjection = false,
        public ?ExportSelection $exportSelection = null,
        public ?Closure $readGuard = null,
    ) {
        if ($size < 1 || ($size > 100 && !$exportProjection)) {
            throw new InvalidInput('reader.invalid_page_size');
        }
    }

    public function requireWindow(ReadWindow $window): void
    {
        if ($window != $this->window->evaluation) {
            throw new LogicException('reader.page_window_mismatch');
        }
    }
}
