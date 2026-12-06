<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

/** Full replacement of known authored fields; Core retains unrelated opaque details. */
final readonly class CategoryInput
{
    public function __construct(public CategoryDetailsInput $details) {}
}
