<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Value\Identity;

/** Core-captured personal context; no authority verdict or installation-local SQL keys. */
final readonly class RuleAnchor
{
    public function __construct(
        public Identity $run,
        public Identity $collection,
        public CivilDate $date,
        public string $timezone,
        public PlacementPath $path,
        public int $offsetDays,
        public int $offsetSeconds,
    ) {
        if ($offsetDays < 0 || $offsetDays > 17179869176 || $offsetSeconds < -17179869184
            || $offsetSeconds > 17179869176
            || '' === $timezone
            || \strlen($timezone) > 64) {
            throw new InvalidInput('time.invalid_anchor');
        }
    }

    /** @return list<string|int> */
    public function temporalInputs(): array
    {
        return [
            (string) $this->run,
            (string) $this->collection,
            (string) $this->date,
            $this->timezone,
            (string) $this->path,
            $this->offsetDays,
            $this->offsetSeconds,
        ];
    }
}
