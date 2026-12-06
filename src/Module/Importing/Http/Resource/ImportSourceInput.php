<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

final readonly class ImportSourceInput
{
    public function __construct(public string $publisher, public string $key, public string $format) {}
}
