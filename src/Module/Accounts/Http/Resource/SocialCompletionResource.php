<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Module\Accounts\Http\State\SocialCompletionState;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/social/{provider}/callback',
        requirements: ['provider' => '[a-z][a-z0-9._-]{0,95}'],
        stateless: false,
        name: 'calendify_social_callback',
        provider: SocialCompletionState::class,
        extraProperties: ['documentation' => ['security' => 'public', 'description' => 'identity-access.socialCompletion.description', 'response' => 'social_completion']],
    ),
    new Post(
        uriTemplate: '/social/{provider}/complete',
        requirements: ['provider' => '[a-z][a-z0-9._-]{0,95}'],
        stateless: false,
        status: 200,
        input: SocialCompleteInput::class,
        read: false,
        name: 'calendify_social_complete',
        processor: SocialCompletionState::class,
        extraProperties: ['documentation' => ['security' => 'public', 'description' => 'identity-access.socialCompletion.description', 'response' => 'social_completion']],
    ),
], denormalizationContext: ['allow_extra_attributes' => false], output: SessionResource::class, paginationEnabled: false)]
/** Browser callback or explicit completion of the same configured OAuth flow. */
final readonly class SocialCompletionResource {}
