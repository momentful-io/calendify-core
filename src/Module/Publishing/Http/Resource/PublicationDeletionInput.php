<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Genuine multi-root deletion supplies only target aggregate versions; Core owns dependent checks. */
final readonly class PublicationDeletionInput
{
    private const array REFERENCES = [
        'type' => 'array',
        'maxItems' => 100000,
        'items' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['id', 'version'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'version' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'],
            ],
        ],
    ];

    /** @param array<array-key,mixed> $targets */
    public function __construct(
        #[ApiProperty(openapiContext: [...self::REFERENCES, 'maxItems' => 1000, 'minItems' => 1])]
        public array $targets,
    ) {}

    /** @return array<string,string> */
    public function versions(): array
    {
        return $this->targetVersions($this->targets, 1000);
    }

    /** @param array<array-key,mixed> $entries
     * @return array<string,string>
     */
    private function targetVersions(array $entries, int $maximum = 100000): array
    {
        if (!array_is_list($entries) || \count($entries) > $maximum) {
            throw new InvalidInput('request.invalid');
        }
        $result = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry) || [] !== array_diff(array_keys($entry), ['id', 'version'])
                || !\is_string($entry['id'] ?? null)
                || !\is_string($entry['version'] ?? null)) {
                throw new InvalidInput('request.invalid');
            }
            $id = (string) Identity::fromString($entry['id']);
            if (isset($result[$id])) {
                throw new InvalidInput('deletion.duplicate_reference');
            }
            $result[$id] = $entry['version'];
        }

        return $result;
    }
}
