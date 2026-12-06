<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Value;

use Calendify\Core\Api\Exception\InvalidInput;

/** An explicit usage declaration; storing an upload never assigns the application code license. */
final readonly class RightsDeclaration
{
    public function __construct(
        public string $status = 'unreviewed',
        public string $license = '',
        public string $rightsHolder = '',
        public string $usageNotes = '',
    ) {
        if (!\in_array($status, ['cleared', 'restricted', 'unreviewed'], true)) {
            throw new InvalidInput('media.invalid_rights');
        }
        foreach ([[$license, 128], [$rightsHolder, 255], [$usageNotes, 4000]] as [$value, $maximum]) {
            if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $maximum
                || preg_match(
                    '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',
                    $value,
                )) {
                throw new InvalidInput('media.invalid_rights');
            }
        }
        if ('cleared' === $status && ('' === trim($license) || '' === trim($rightsHolder))) {
            throw new InvalidInput('media.explicit_usage_rights_required');
        }
    }
}
