<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Module\Accounts\Http\State\CurrentAccountProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account',
        name: 'calendify_current_account',
        provider: CurrentAccountProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Current human identity, display preferences and publisher-creation capability. No contact or credential data. No query/body fields.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class CurrentAccountResource
{
    public function __construct(
        public string $id,
        public string $username,
        public string $displayName,
        public string $version,
        public AccountPreferences $preferences,
        public bool $hasAvatar,
        public bool $canCreatePublisher,
    ) {}
}
