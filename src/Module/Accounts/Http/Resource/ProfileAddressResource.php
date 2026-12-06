<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use Calendify\Core\Api\IdentityAccess\Dto\ProfileAddress;
use Calendify\Core\Module\Accounts\Http\State\ProfileAddressProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/profile-addresses/{slug}',
        name: 'calendify_profile_address_resolve',
        provider: ProfileAddressProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'identity-access.profileAddress.description']],
    ),
    new Get(uriTemplate: '/accounts/{id}/address', uriVariables: [
        'id' => new Link(
            fromClass: self::class, identifiers: ['id'],
        ),
    ], name: 'calendify_account_address', provider: ProfileAddressProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'identity-access.profileAddress.description']]),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ProfileAddressResource
{
    public function __construct(
        #[ApiProperty(identifier: true)] public ?string $slug,
        #[ApiProperty(identifier: false)] public string $id,
    ) {}

    public static function from(ProfileAddress $address): self
    {
        return new self($address->slug, (string) $address->id);
    }
}
