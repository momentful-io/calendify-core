<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use SensitiveParameter;

final readonly class PersonDetailsInput
{
    /** @param array<array-key,mixed> $labels */
    public function __construct(
        #[ApiProperty(required: true)] public string $displayName,
        #[SensitiveParameter] public ?string $biography = null,
        public ?string $website = null,
        #[ApiProperty(openapiContext: [
            'type' => 'object',
            'additionalProperties' => ['type' => 'string'],
            'maxProperties' => 32,
        ])]
        public array $labels = [],
    ) {}

    public function definition(): PersonDetails
    {
        return new PersonDetails($this->displayName, $this->biography, $this->website, $this->labels);
    }
}
