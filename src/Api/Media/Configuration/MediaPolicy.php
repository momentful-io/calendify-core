<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;

/** Trusted host policy for media admission and processing limits; request data cannot override it. */
final readonly class MediaPolicy
{
    public function __construct(
        public int $maxOriginalBytes = 10485760,
        public int $maxPixels = 12000000,
        public int $avatarSize = 256,
        public int $maxAssetsPerAccount = 1000,
        public int $maxTextLocales = 64,
    ) {
        foreach (
            [
                [$maxOriginalBytes, 1024, 52428800],
                [$maxPixels, 1, 24000000],
                [$avatarSize, 32, 1024],
                [$maxAssetsPerAccount, 1, 100000],
                [$maxTextLocales, 1, 512],
            ] as [$value, $minimum, $maximum]
        ) {
            if ($value < $minimum || $value > $maximum) {
                throw new InvalidInput('media.invalid_configuration');
            }
        }
    }
}
