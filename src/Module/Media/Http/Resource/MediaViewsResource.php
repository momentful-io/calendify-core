<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Put;
use Calendify\Core\Module\Media\Http\State\MediaContextProcessor;
use Calendify\Core\Module\Media\Http\State\MediaContextProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/accounts/{id}/avatar',
        name: 'calendify_media_avatar_view',
        provider: MediaContextProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'media.assetRead.description']],
    ),
    new Get(
        uriTemplate: '/accounts/{id}/avatar/image',
        outputFormats: ['png' => ['image/png']],
        output: false,
        serialize: false,
        name: 'calendify_media_avatar',
        provider: MediaContextProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'media.assetRead.description', 'response' => 'media_image']],
    ),
    new Put(
        uriTemplate: '/accounts/{id}/avatar',
        input: AvatarInput::class,
        output: AccountAvatarResource::class,
        read: false,
        name: 'calendify_media_avatar_set',
        processor: MediaContextProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'account']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class MediaViewsResource
{
    /** @param list<MediaViewResource> $items */
    public function __construct(public string $id, public array $items) {}
}
