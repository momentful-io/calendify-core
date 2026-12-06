<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;

/** Admitted publisher creation/editing options; Core rechecks authority when a command is submitted. */
final readonly class PublisherEditingContext
{
    /**
     * @param list<TypeDefinition> $creatable
     * @param list<string> $publishableTypes Current publisher-scoped publish capabilities for creatable types
     * @param list<string> $linkableTypes Current declared link-field capabilities for creatable content types
     * @param array<string,list<string>> $recurrenceFrequencies
     * @param list<string> $locatableTypes Current declared location-field capabilities
     */
    public function __construct(
        public Identity $id,
        public ?string $name,
        public ?string $version,
        public bool $canRename,
        public array $creatable,
        public array $publishableTypes = [],
        public array $linkableTypes = [],
        public array $locatableTypes = [],
        public ?string $contextVersion = null,
        public bool $resolveRelativeFromContext = false,
        public bool $derivePeriodFromMembers = false,
        public array $recurrenceFrequencies = [],
    ) {}
}
