<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use SensitiveParameter;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;

/** Ordinary location inputs with required creation UUIDs; no update/upsert. */
final readonly class LocationBulkInput
{
    /** @param array<int,LocationCreationInput> $items */
    public function __construct(
        #[Assert\Count(min: 1, max: 500, groups: ['catalogue.bulk'])]
        #[Assert\Valid]
        #[ApiProperty(required: true, openapiContext: ['minItems' => 1, 'maxItems' => 500], nativeType: new CollectionType(
            new GenericType(
                new BuiltinType(TypeIdentifier::ARRAY),
                new BuiltinType(TypeIdentifier::INT),
                new ObjectType(LocationCreationInput::class),
            ), true,
        ))]
        #[SensitiveParameter] public array $items,
    ) {}

    /** @return array<string,LocationDetails> */
    public function creations(): array
    {
        if (!array_is_list($this->items)) {
            throw new InvalidInput('request.invalid');
        }
        $result = [];
        foreach ($this->items as $item) {
            $identity = $item->identity();
            if (isset($result[(string) $identity])) {
                throw new InvalidInput('request.invalid');
            }
            $result[(string) $identity] = $item->address->definition();
        }

        return $result;
    }
}
