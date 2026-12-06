<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Calendar;

use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Doctrine\DBAL\Connection;

/** Observe the actual standard serializer boundary using invented exports only. */
final class RecordingExportFormatter implements PublicationFormatter
{
    public ?AuthorizedExportSnapshot $snapshot = null;
    /** @var list<bool> */
    public array $transactions = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly PublicationFormatter $delegate,
    ) {}

    public function formats(): array
    {
        return $this->delegate->formats();
    }

    public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
    {
        $this->snapshot = $snapshot;
        $this->transactions[] = $this->connection->isTransactionActive();

        return $this->delegate->format($snapshot, $format);
    }
}
