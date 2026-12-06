<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\Publishing\Dto\CrawlItem;
use Calendify\Core\Api\Publishing\Dto\CrawlPartition;
use Calendify\Core\Api\Value\Identity;

/** Public crawler inventory. Caller identity never widens visibility; directory function limits apply. */
interface CrawlerReaderInterface
{
    /** Partition currently public entries/collections of the requested installed types and optional user profiles.
     * @param list<string> $types
     *
     * @return list<CrawlPartition>
     */
    public function partitions(array $types, int $limit = 5000, bool $accounts = true): array;

    /** Current public identities in one creation-day/type partition, in UUID order. No text hydration.
     * @return list<CrawlItem>
     */
    public function read(
        string $kind,
        string $date,
        ?string $type = null,
        ?Identity $after = null,
        int $limit = 5000,
    ): array;
}
