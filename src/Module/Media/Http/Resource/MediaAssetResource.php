<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Module\Media\Http\State\MediaAssetProcessor;
use Calendify\Core\Module\Media\Http\State\MediaAssetProvider;

#[ApiResource(operations: [
    new Get(uriTemplate: '/media/assets/{id}', name: 'calendify_media_asset', provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'media.assetRead.description']]),
    new Get(
        uriTemplate: '/media/assets',
        output: MediaAssetPageResource::class,
        name: 'calendify_media_assets',
        provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['media_list'], 'description' => 'media.assetRead.description']],
    ),
    new Get(
        uriTemplate: '/media/choices',
        output: MediaChoicePageResource::class,
        name: 'calendify_media_choices',
        provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['media_list'], 'description' => 'media.assetRead.description']],
    ),
    new Post(
        uriTemplate: '/media/assets',
        input: MediaUploadInput::class,
        read: false,
        name: 'calendify_media_upload',
        processor: MediaAssetProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'location' => 'publishing.assetUpload.location']],
        openapi: new Operation(
            description: 'Upload one original using a required client UUID (request), base64 bytes and rights declaration. That UUID is the resulting asset identity. Current bearer and Core own/publisher media authority apply; native cookies do not authorize this API. A 201 Created response returns the asset representation and its canonical Location. An identical retry returns the current asset; another payload for an occupied UUID conflicts. The response includes the aggregate ETag and Content-Location. Original management remains private; public publication derivatives use separate current audience/rights checks. Closed JSON/XML input; no query parameters, If-Match or If-None-Match headers.',
        ),
    ),
    new Get(
        uriTemplate: '/media/assets/{id}/text',
        output: MediaText::class,
        name: 'calendify_media_text',
        provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'media.assetRead.description']],
        openapi: new Operation(
            parameters: [
                new Parameter('locale', 'query', 'Language of the original default-text metadata.', false, schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'default' => 'en']),
            ],
        ),
    ),
    new Get(
        uriTemplate: '/media/assets/{id}/attribution',
        output: MediaAttributionResource::class,
        name: 'calendify_media_attribution',
        provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'media.assetRead.description']],
    ),
    new Get(
        uriTemplate: '/media/assets/{id}/original',
        outputFormats: ['binary' => ['application/octet-stream']],
        output: false,
        serialize: false,
        name: 'calendify_media_original',
        provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'media.assetRead.description', 'response' => 'media_original']],
    ),
    new Get(
        uriTemplate: '/media/assets/{id}/preview',
        outputFormats: ['png' => ['image/png']],
        output: false,
        serialize: false,
        name: 'calendify_media_preview',
        provider: MediaAssetProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'media.assetRead.description', 'response' => 'media_image']],
    ),
    new Patch(
        uriTemplate: '/media/assets/{id}',
        input: MediaPatchInput::class,
        read: false,
        name: 'calendify_media_update',
        processor: MediaAssetProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'media']],
    ),
    new Delete(
        uriTemplate: '/media/assets/{id}',
        status: 204,
        input: false,
        output: false,
        read: false,
        deserialize: false,
        name: 'calendify_media_delete',
        processor: MediaAssetProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'media']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class MediaAssetResource
{
    public function __construct(
        public string $id,
        public string $version,
        public string $state,
        public string $mime,
        public int $byteSize,
        public int $width,
        public int $height,
        public RightsDeclaration $rights,
    ) {}

    public static function from(MediaAsset $asset): self
    {
        return new self(
            (string) $asset->id,
            $asset->version,
            $asset->state,
            $asset->mime,
            $asset->byteSize,
            $asset->width,
            $asset->height,
            $asset->rights,
        );
    }
}
