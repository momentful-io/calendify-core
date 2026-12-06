<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use Calendify\Core\Module\Accounts\Http\State\SessionRevocationProcessor;

#[ApiResource(operations: [
    new Delete(
        uriTemplate: '/sessions/current',
        input: false,
        output: false,
        read: false,
        deserialize: false,
        name: 'calendify_api_session_logout',
        processor: SessionRevocationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.sessions.delete.description']],
    ),
    new Delete(
        uriTemplate: '/sessions',
        input: false,
        output: false,
        read: false,
        deserialize: false,
        name: 'calendify_api_session_logout_all',
        processor: SessionRevocationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.sessions.delete.description']],
    ),
], paginationEnabled: false)]
final readonly class SessionRevocationResource {}
