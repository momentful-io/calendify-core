<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

/** Core-authorized current metadata; providers cannot grant access or mutate identity. */
final readonly class MemberValidationContext
{
    /** @param list<string> $childTimeShapes */
    public function __construct(
        public ValidationContext $authority,
        public TypeDefinition $childType,
        public array $childTimeShapes,
        public string $parentPayload,
        public string $childPayload,
    ) {}
}
