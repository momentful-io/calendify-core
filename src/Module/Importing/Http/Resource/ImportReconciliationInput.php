<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;

/** An explicit import reconciliation decision retains the accepted current dependency plan. */
final readonly class ImportReconciliationInput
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

    /** @param array<array-key,mixed> $targets
     * @param array<array-key,mixed> $parents
     * @param array<array-key,mixed> $clearMain
     */
    public function __construct(
        #[ApiProperty(openapiContext: ['type' => 'string', 'format' => 'uuid'])]
        public string $request,
        #[ApiProperty(openapiContext: [...self::REFERENCES, 'maxItems' => 1000, 'minItems' => 1])]
        public array $targets,
        #[ApiProperty(openapiContext: self::REFERENCES)]
        public array $parents = [],
        #[ApiProperty(openapiContext: self::REFERENCES)]
        public array $clearMain = [],
    ) {}

    /** Translate the accepted import reconciliation references into their validated plan. */
    public function plan(): DeletionPlan
    {
        return new DeletionPlan(
            $this->versions($this->targets, 1000),
            $this->versions($this->parents),
            $this->versions($this->clearMain),
        );
    }

    /** @param array<array-key,mixed> $entries
     * @return array<string,string>
     */
    private function versions(array $entries, int $maximum = 100000): array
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
