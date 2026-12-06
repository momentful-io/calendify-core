<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Media\Http\MediaPreconditions;
use Calendify\Core\Module\Media\Http\Resource\MediaAssetResource;
use Calendify\Core\Module\Media\Http\Resource\MediaPatchInput;
use Calendify\Core\Module\Media\Http\Resource\MediaUploadInput;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed,MediaAssetResource|null>
 * Typed commands retain request/CAS semantics; no filesystem or SQL in the adapter.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MediaAssetProcessor implements ProcessorInterface
{
    public function __construct(
        private ApiContext $context,
        private MediaPreconditions $state,
        private ?MediaApiInterface $media = null,
        private MediaPolicy $policy = new MediaPolicy(),
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ?MediaAssetResource {
        $media = $this->media ?? throw new HttpException(503, 'capability.unavailable');
        $actor = $this->context->actor(true);
        if ($data instanceof MediaPatchInput) {
            QuerySyntax::validate($this->context->request(), ['locale'], allowBody: true);
            if ($this->context->request()->headers->has('If-None-Match')) {
                throw new InvalidInput('request.invalid');
            }
        } elseif ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        if ($data instanceof MediaUploadInput) {
            $this->context->unconditional();
            $asset = $media->upload(
                $actor,
                Identity::fromString($data->request),
                $this->bytes($data->base64),
                $data->rights,
                null === $data->publisher ? null : Identity::fromString($data->publisher),
            );

            return $this->result($asset);
        }
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        if ($operation instanceof Delete) {
            if ('' !== $this->context->request()->getContent()) {
                throw new InvalidInput('request.invalid');
            }
            $media->delete($actor, $id, $this->state->versionFor($id));

            return null;
        }
        if (!$data instanceof MediaPatchInput) {
            throw new InvalidInput('request.invalid');
        }
        $result = $media->update(
            $actor,
            $id,
            EntityTags::expectedVersion($this->context->request()->headers->get('If-Match'), 'media', $id),
            $data->definition($this->context->request()->query->get('locale', 'en')),
        );

        return $this->result($result);
    }

    private function bytes(#[SensitiveParameter] string $base64): string
    {
        if (strlen($base64) > 4 * (int) ceil($this->policy->maxOriginalBytes / 3)) {
            throw new HttpException(413, 'request.too_large');
        }
        $bytes = base64_decode($base64, true);
        if (false === $bytes || base64_encode($bytes) !== $base64) {
            throw new InvalidInput('media.invalid_base64');
        }

        return $bytes;
    }

    private function result(MediaAsset $asset): MediaAssetResource
    {
        $this->state->expose($asset);
        $this->context->request()->attributes->set(
            '_calendify_content_location',
            $this->context->mediaLocation((string) $asset->id),
        );

        return MediaAssetResource::from($asset);
    }
}
