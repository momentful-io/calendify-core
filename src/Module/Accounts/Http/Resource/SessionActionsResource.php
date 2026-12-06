<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Module\Accounts\Http\State\SessionProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/sessions',
        status: 200,
        input: PasswordInput::class,
        read: false,
        processor: SessionProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
    new Post(
        uriTemplate: '/sessions/refresh',
        status: 200,
        input: RefreshInput::class,
        read: false,
        processor: SessionProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
], denormalizationContext: ['allow_extra_attributes' => false], output: SessionResource::class, paginationEnabled: false)]
/** Operation metadata is separate from the non-identifiable credential representation. */
final readonly class SessionActionsResource {}
