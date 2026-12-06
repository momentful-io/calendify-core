<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Value;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use InvalidArgumentException;

/** Minimal declared public credit/source, distinct from uploader identity and usage permission.
 * Core never fetches this informational URL. Declaring a credit does not assign copyright.
 */
final readonly class RequiredAttribution
{
    public function __construct(
        public string $creator = '',
        public string $sourceUrl = '',
        public string $originalLicenseCode = '',
    ) {
        foreach ([[$creator, 255], [$originalLicenseCode, 64]] as [$value, $maximum]) {
            if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $maximum
                || preg_match(
                    '/[\x00-\x1f\x7f]/',
                    $value,
                )) {
                throw new InvalidInput('media.invalid_attribution');
            }
        }
        if ('' !== $sourceUrl) {
            try {
                new PublicationWebsite($sourceUrl);
            } catch (InvalidArgumentException) {
                throw new InvalidInput('media.invalid_attribution');
            }
        }
    }
}
