<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Resource;

final readonly class WriteAcknowledgement
{
    /** @param list<string> $warnings Safe operation codes without protected related-resource data. */
    public function __construct(public string $id, public string $version, public array $warnings = []) {}
}
