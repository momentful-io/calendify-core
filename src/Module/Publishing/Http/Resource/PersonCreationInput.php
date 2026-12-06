<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Value\Identity;

/** A required creation identity distinguishes a bulk command from ordinary updates. */
final readonly class PersonCreationInput
{
    public function __construct(
        #[ApiProperty(required: true, openapiContext: ['type' => 'string', 'format' => 'uuid'])]
        public string $creationId,
        #[ApiProperty(required: true)]
        public PersonDetailsInput $details,
    ) {}

    public function identity(): Identity
    {
        return Identity::fromString($this->creationId);
    }
}
