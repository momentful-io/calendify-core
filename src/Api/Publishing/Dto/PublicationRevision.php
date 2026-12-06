<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current aggregate revision or mutation acknowledgement; the revision alone does not confer read permission. */
final readonly class PublicationRevision
{
    /** @param list<string> $warnings Safe operation codes, without protected related-resource data. */
    public function __construct(public Identity $id, public string $version, public array $warnings = []) {}
}
