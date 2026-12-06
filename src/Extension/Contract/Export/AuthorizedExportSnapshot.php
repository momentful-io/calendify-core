<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Export;

use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;

/** Core supplies a complete finite snapshot from one consistently authorized display view.
 * A formatter receives no actor, connection, provider payload or permission to fetch more data.
 */
final readonly class AuthorizedExportSnapshot
{
    /** @param list<ExportEvent> $events */
    public function __construct(
        public Identity $source,
        public string $title,
        public string $dateFrom,
        public string $dateUntil,
        public string $timezone,
        public string $locale,
        public DateTimeImmutable $generatedAt,
        public array $events,
        public ?DateTimeImmutable $updatedAt = null,
        public string $sourceKind = 'collection',
    ) {}
}
