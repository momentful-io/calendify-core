<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Value\Identity;

/** Closed transport entries; current authorization/type/reference validation stays in Core. */
final readonly class PeopleInput
{
    /** @param array<array-key,mixed> $entries */
    public function __construct(
        #[ApiProperty(openapiContext: [
            'type' => 'array',
            'maxItems' => 100,
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['personId'],
                'properties' => [
                    'personId' => ['type' => 'string', 'format' => 'uuid'],
                    'role' => ['type' => 'string', 'maxLength' => 96, 'pattern' => '^[a-z][a-z0-9_.-]{0,95}$'],
                ],
            ],
        ])]
        public array $entries,
    ) {}

    public function selection(): PeopleSelection
    {
        if (!array_is_list($this->entries) || \count($this->entries) > 100) {
            throw new InvalidInput('person.invalid_selection');
        }
        $items = [];
        foreach ($this->entries as $entry) {
            $items[] = $this->assignment($entry);
        }

        return new PeopleSelection($items);
    }

    private function assignment(mixed $entry): PersonAssignment
    {
        if (!\is_array($entry) || [] !== array_diff(array_keys($entry), ['personId', 'role'])
            || !\is_string($entry['personId'] ?? null)
            || (array_key_exists('role', $entry) && !\is_string($entry['role']))) {
            throw new InvalidInput('request.invalid');
        }

        return new PersonAssignment(Identity::fromString($entry['personId']), $entry['role'] ?? 'speaker');
    }
}
