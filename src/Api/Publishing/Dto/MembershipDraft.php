<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Placement input; the client supplies its UUID separately to attach(). An identical retry requires the current parent revision. */
final readonly class MembershipDraft
{
    public function __construct(
        public Identity $collection,
        public Identity $child,
        public int $position = 0,
        public ?int $offsetDays = null,
        public ?int $offsetSeconds = null,
    ) {
        self::validatePosition($position);
        if (null !== $offsetDays && ($offsetDays < 0 || $offsetDays > 2147483647)) {
            throw new InvalidInput('membership.invalid_offset');
        }
        if (null !== $offsetSeconds) {
            self::validatePosition($offsetSeconds);
        }
    }

    public static function validatePosition(int $position): void
    {
        if ($position < -2147483648 || $position > 2147483647) {
            throw new InvalidInput('membership.invalid_position');
        }
    }
}
