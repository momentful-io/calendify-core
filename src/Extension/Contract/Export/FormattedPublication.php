<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Export;

/** Complete buffered output; an adapter must not emit anything before Core returns successfully. */
final readonly class FormattedPublication
{
    public function __construct(
        public string $body,
        public string $mediaType,
        public string $extension,
        public string $dateFrom,
        public string $dateUntil,
        public int $eventCount,
    ) {}
}
