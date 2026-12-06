<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

final readonly class DeletionResultResource
{
    /** @param list<string> $deleted */
    public function __construct(public array $deleted) {}
}
