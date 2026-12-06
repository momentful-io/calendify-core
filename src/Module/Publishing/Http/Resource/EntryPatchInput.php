<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Value\Identity;

/** Sparse object update: omitted members stay unchanged; structured authored values are replacements. */
final class EntryPatchInput extends AuthoredPatchInput
{
    public ?string $website;
    public TimeInput $time;
    public ?LocationDetailsInput $location;
    public ?string $locationId;
    public ContentDetails $details;
    /** @var array<string,list<string>> Explicit kind-to-target UUID replacements. */
    #[ApiProperty(openapiContext: [
        'type' => 'object',
        'additionalProperties' => false,
        'maxProperties' => 2,
        'properties' => [
            'follow-up' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string', 'format' => 'uuid']],
            'substitute' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string', 'format' => 'uuid']],
        ],
        'description' => 'Event-only named relation replacements. Omitted kinds stay unchanged; an empty target list clears that kind. Core requires source ownership and current field rights; each newly linked readable event must be owned by the actor or share the same non-null main collection, and start later. Later time edits retain links and return safe warnings.',
    ])]
    public ?array $relations;

    /** @var list<array{personId:string,role?:string}> Complete ordered participant selection. */
    public ?array $people;
    /** Existing series identity when editing an entry with more than one authored series. */
    public string $timeSeries;

    /** @param array<array-key,mixed> $values */
    public static function relationsDefinition(array $values): EventRelations
    {
        if ([] !== array_diff(array_keys($values), EventRelations::KINDS)) {
            throw new InvalidInput('relation.invalid_selection');
        }
        $targets = [];
        foreach ($values as $kind => $ids) {
            if (!\is_array($ids) || !array_is_list($ids) || \count($ids) > 100) {
                throw new InvalidInput('relation.invalid_selection');
            }
            $targets[$kind] = [];
            foreach ($ids as $id) {
                if (!\is_string($id)) {
                    throw new InvalidInput('relation.invalid_selection');
                }
                $targets[$kind][] = Identity::fromString($id);
            }
        }

        return new EventRelations($targets);
    }
}
