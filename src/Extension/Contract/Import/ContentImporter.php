<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

/** Installed trusted parser; pure bounded transformation, with no SQL/network effects. */
interface ContentImporter
{
    public function key(): string;

    public function contractVersion(): int;

    public function parse(BoundedDocument $document, SourceScope $scope): ImportBatch;
}
