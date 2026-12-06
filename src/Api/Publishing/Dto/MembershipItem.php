<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** A readable direct placement, independent of its generated occurrences. Capabilities are hints, not grants. */
final readonly class MembershipItem
{
    public function __construct(
        public Identity $id,
        public PublicationLink $child,
        public string $contentVersion,
        public int $position,
        public ?int $offsetDays,
        public ?int $offsetSeconds,
        public bool $canRemove,
        public bool $canDelete,
        public bool $clearsMain,
    ) {}
}
