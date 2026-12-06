<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

final readonly class ProgrammeStartInput
{
    public function __construct(
        public string $run,
        public string $programme,
        public string $anchorDate,
        public string $timezone,
        public string $locale = 'en',
    ) {}
}
