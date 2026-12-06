<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Public resource identity and its creation day; no authored text, account or publisher details. */
final readonly class CrawlItem
{
    public function __construct(public Identity $id, public string $kind, public ?string $type, public string $date) {}
}
