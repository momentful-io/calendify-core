<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** A complete public inventory partition; read it with the same limit used for its index. */
final readonly class CrawlPartition
{
    public function __construct(
        public string $kind,
        public ?string $type,
        public string $date,
        public ?Identity $after,
    ) {}
}
