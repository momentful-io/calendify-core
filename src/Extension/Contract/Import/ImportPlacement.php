<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;

/** One ordinary content-leaf placement in a source-managed parent. */
final readonly class ImportPlacement
{
    public function __construct(public ExternalKey $collection, public int $position = 0)
    {
        MembershipDraft::validatePosition($position);
    }
}
