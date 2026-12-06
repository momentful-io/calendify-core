<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

final readonly class LocationInput
{
    public function __construct(
        public LocationDetailsInput $address,
        #[ApiProperty(openapiContext: [
            'type' => ['string', 'null'],
            'format' => 'uuid',
            'description' => 'Creation only: optional client UUID. An existing identity conflicts; recover with a currently authorized GET. Creation never updates an existing location.',
        ])]
        public ?string $creationId = null,
    ) {}

    public function creationIdentity(bool $creating): ?Identity
    {
        if (!$creating && null !== $this->creationId) {
            throw new InvalidInput('request.invalid');
        }

        return null === $this->creationId ? null : Identity::fromString($this->creationId);
    }
}
