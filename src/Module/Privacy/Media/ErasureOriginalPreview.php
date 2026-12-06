<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use Calendify\Core\Module\Media\Image\ImageInfo;
use Calendify\Core\Module\Media\Image\ImageProcessor;

/** Complete prospective image inspection; returns only reservation metadata and changes no file.
 * @internal
 */
final readonly class ErasureOriginalPreview
{
    public function __construct(
        private OriginalPrivacyStorage $storage,
        private ImageProcessor $images,
        private MediaPolicy $policy,
    ) {}

    /** @return array{digest:string,image:ImageInfo,size:int} */
    public function target(string $key, string $expectedDigest): array
    {
        $source = $this->storage->read($key, $this->policy->maxOriginalBytes);
        if (!hash_equals($expectedDigest, hash('sha256', $source, true))) {
            throw new EnvironmentFailure('media.original_integrity_failed');
        }
        $target = $this->images->privacyOriginal($source);

        return [
            'digest' => hash('sha256', $target->content(), true),
            'image' => new ImageInfo($target->mime, $target->width, $target->height),
            'size' => \strlen($target->content()),
        ];
    }
}
