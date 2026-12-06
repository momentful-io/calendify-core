<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;

/** Publication-type plugin contract for collection settings and admitted child placements. */
interface CollectionTypeProvider extends PublicationTypeProvider
{
    /** @return list<Violation> Validate a supported current payload and actual Core-authorized child */
    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array;
}
