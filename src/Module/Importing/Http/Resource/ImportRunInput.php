<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use SensitiveParameter;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;

/** Operation groups reject fields belonging to another command before any effects. */
final readonly class ImportRunInput
{
    public function __construct(
        #[Groups(['import.begin', 'import.advance', 'import.preview', 'import.complete'])]
        #[ApiProperty(openapiContext: [
            'type' => 'string',
            'maxLength' => 16777216,
            'description' => 'Exact JSON text: schema calendify.native-graph-document:1, complete boolean, optional continuation, ordered graphs using the bulk graph grammar. Reuse identical bytes throughout one run; no source bytes are persisted.',
        ])]
        #[SensitiveParameter] public string $document,
        #[Groups(['import.begin'])]
        public ?string $request = null,
        #[Groups(['import.begin'])]
        public ?string $sourceVersion = null,
        #[Groups(['import.advance'])]
        public ?int $nextGraph = null,
        #[Groups(['import.advance'])]
        public int $maxGraphs = 1000,
        #[Groups(['import.complete'])]
        #[Context(denormalizationContext: ['groups' => ['*']])]
        public ?ImportReconciliationInput $accepted = null,
        #[Groups(['import.advance'])]
        public bool $atomic = false,
    ) {}

    public function acceptedPlan(string $run): ?DeletionPlan
    {
        if (null !== $this->accepted && $this->accepted->request !== $run) {
            throw new InvalidInput('request.invalid');
        }

        return $this->accepted?->plan();
    }
}
