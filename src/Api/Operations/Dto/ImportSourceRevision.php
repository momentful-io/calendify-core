<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current import-source revision or successful write acknowledgment carrying its durable source revision. */
final readonly class ImportSourceRevision
{
    public function __construct(public Identity $id, public string $version) {}
}
