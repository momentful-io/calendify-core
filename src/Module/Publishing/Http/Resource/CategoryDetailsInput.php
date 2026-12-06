<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;

final readonly class CategoryDetailsInput
{
    /** @param array<array-key,mixed> $labels */
    public function __construct(
        public string $key,
        public string $label,
        #[ApiProperty(openapiContext: [
            'type' => 'object',
            'additionalProperties' => ['type' => 'string'],
            'maxProperties' => 32,
        ])]
        public array $labels = [],
    ) {}

    public function definition(): CategoryDetails
    {
        return new CategoryDetails($this->key, $this->label, $this->labels);
    }
}
