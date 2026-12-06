<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\IdentityAccess\Dto\AccountProfile;
use Calendify\Core\Module\Accounts\Http\State\AccountProfileState;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;

#[ApiResource(operations: [
    new Get(uriTemplate: '/accounts/{id}', name: 'calendify_account_profile', provider: AccountProfileState::class,
        openapi: new Operation(
            description: 'Common human or managed account profile under its current audience. Public profile, fixed address, owner preferences and avatar relationship writes share one account revision; GET ETags additionally reflect the rendered representation. Private settings remain owner-only. No query/body fields; private/no-store.',
        )),
    new Patch(
        uriTemplate: '/accounts/{id}',
        input: AccountPatchInput::class,
        output: WriteAcknowledgement::class,
        read: false,
        name: 'calendify_account_update',
        processor: AccountProfileState::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'account']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class AccountProfileResource
{
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $displayName,
        public string $visibility,
        public string $version,
        public string $biography,
        public ?string $website,
        public bool $hasAvatar,
        public string $kind,
    ) {}

    /** Translate the admitted common account profile without loading private settings. */
    public static function from(AccountProfile $profile): self
    {
        return new self(
            (string) $profile->id,
            $profile->displayName,
            $profile->visibility,
            $profile->version,
            $profile->biography,
            $profile->website,
            $profile->hasAvatar,
            $profile->kind,
        );
    }
}
