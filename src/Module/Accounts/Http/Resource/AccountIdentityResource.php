<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Module\Accounts\Http\State\AccountIdentityProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/username',
        status: 204,
        input: UsernameInput::class,
        output: false,
        read: false,
        processor: AccountIdentityProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/account/email-changes',
        status: 202,
        input: EmailChangeInput::class,
        output: false,
        read: false,
        processor: AccountIdentityProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/account/email-changes/confirm',
        status: 204,
        input: EmailConfirmationInput::class,
        output: false,
        read: false,
        processor: AccountIdentityProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class AccountIdentityResource {}
