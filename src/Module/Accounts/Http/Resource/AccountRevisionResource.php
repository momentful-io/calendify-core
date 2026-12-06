<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Accounts\Http\State\ManagedAccountState;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/accounts',
        input: ManagedAccountInput::class,
        read: false,
        name: 'calendify_managed_account_create',
        processor: ManagedAccountState::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Create a managed publisher through the common account operation. Requires current human publisher.create authority. Closed displayName and optional visibility (private default) input. Returns public UUID, revision and account ETag; no implicit public visibility. No query fields or entity condition headers. Private/no-store.',
        ),
    ),
    new Get(
        uriTemplate: '/accounts/{id}/revision',
        name: 'calendify_account_revision',
        provider: ManagedAccountState::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Current manage-only account revision without profile data. This advisory preflight uses current authorization in a nonlocking autocommit read scope. It reserves no revision; the subsequent write rechecks authority and version under lock. The ETag can condition an account PATCH.',
        ),
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class AccountRevisionResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id, public string $version) {}
}
