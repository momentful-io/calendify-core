<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Export;

/** Export-format plugin contract; format only the complete authorized snapshot and perform no source acquisition. */
interface PublicationFormatter
{
    /** @return array<string,string> Installed format keys and media types. */
    public function formats(): array;

    public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication;
}
