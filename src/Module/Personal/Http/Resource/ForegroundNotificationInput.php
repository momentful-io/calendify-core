<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

final readonly class ForegroundNotificationInput
{
    /** @param list<string>|null $known */
    public function __construct(public ?array $known = null, public string $locale = 'en') {}
}
