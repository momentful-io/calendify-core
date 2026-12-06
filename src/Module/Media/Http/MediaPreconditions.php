<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** Explicit media representation conditions and safe binary response headers. */
final readonly class MediaPreconditions
{
    public function __construct(private ApiContext $context) {}

    public function version(MediaAsset $asset): string
    {
        return $this->versionFor($asset->id);
    }

    public function versionFor(Identity $id): string
    {
        $request = $this->context->request();
        if ([] !== $request->query->all() || $request->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }

        return EntityTags::expectedVersion($request->headers->get('If-Match'), 'media', $id);
    }

    public function expose(MediaAsset $asset): void
    {
        $this->context->request()->attributes->set('_calendify_write_etag', $this->tag($asset));
        $this->context->request()->attributes->set('_calendify_resource', (string) $asset->id);
    }

    private function tag(MediaAsset $asset): string
    {
        return EntityTags::aggregateTag('media', $asset->id, $asset->version);
    }
}
