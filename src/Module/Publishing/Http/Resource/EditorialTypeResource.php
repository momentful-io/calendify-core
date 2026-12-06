<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use Calendify\Core\Extension\Contract\Type\TypeDefinition;

/** Public plugin descriptor fields needed to construct a valid authored request. */
final readonly class EditorialTypeResource
{
    /** @param list<string> $personRoles */
    public function __construct(
        public string $key,
        public string $kind,
        public string $payloadSchema,
        public ?string $contextType,
        public bool $personallyStartable,
        public bool $supportsRecurrence,
        public array $personRoles,
    ) {}

    public static function from(TypeDefinition $type): self
    {
        return new self(
            $type->key, $type->kind->value, $type->payloadSchema, $type->contextType, $type->personallyStartable,
            $type->supportsRecurrence, $type->personRoles,
        );
    }
}
