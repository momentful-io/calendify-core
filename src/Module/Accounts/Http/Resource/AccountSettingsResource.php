<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\IdentityAccess\Dto\AccountSettings;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Module\Accounts\Http\State\AccountSettingsProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/settings',
        name: 'calendify_account_settings',
        provider: AccountSettingsProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Own human settings only, without raw private payload or a separate publisher association. Requires a current human bearer assertion. Use the returned account aggregate ETag as If-Match for a sparse PATCH to /accounts/{id}; field rights and the current revision are checked by the common Core update. Responses are private/no-store.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class AccountSettingsResource
{
    public function __construct(
        public string $id,
        public string $version,
        public string $displayName,
        public string $profileVisibility,
        public AccountPreferences $preferences,
        public string $biography,
        public ?string $website,
    ) {}

    public static function from(AccountSettings $settings): self
    {
        return new self(
            (string) $settings->id,
            $settings->version,
            $settings->displayName,
            $settings->profileVisibility,
            $settings->preferences,
            $settings->biography,
            $settings->website,
        );
    }
}
