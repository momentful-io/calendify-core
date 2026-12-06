<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Value\Identity;

/** Closed UUID list; scope/current authority is always checked by Core. */
final readonly class CategoriesInput
{
    /** @param array<array-key,mixed> $entries */
    public function __construct(
        #[ApiProperty(openapiContext: [
            'type' => 'array',
            'maxItems' => 32,
            'items' => ['type' => 'string', 'format' => 'uuid'],
        ])]
        public array $entries,
    ) {}

    public function selection(): CategorySelection
    {
        if (!array_is_list($this->entries) || \count($this->entries) > 32) {
            throw new InvalidInput('category.invalid_selection');
        }
        $items = [];
        foreach ($this->entries as $entry) {
            if (!\is_string($entry)) {
                throw new InvalidInput('request.invalid');
            }
            $items[] = Identity::fromString($entry);
        }

        return new CategorySelection($items);
    }
}
