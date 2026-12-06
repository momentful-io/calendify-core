<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Module\Accounts\Http\State\PasswordActionsProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/password-resets',
        status: 202,
        input: ResetRequestInput::class,
        output: false,
        read: false,
        processor: PasswordActionsProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
    new Post(
        uriTemplate: '/account/password-resets/confirm',
        status: 204,
        input: PasswordResetInput::class,
        output: false,
        read: false,
        processor: PasswordActionsProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
    new Post(
        uriTemplate: '/account/password',
        status: 204,
        input: PasswordChangeInput::class,
        output: false,
        read: false,
        processor: PasswordActionsProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class PasswordActionsResource {}
