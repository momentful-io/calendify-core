<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Persistence;

use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** Common account avatar relationship SQL; caller owns current profile audience admission.
 * @internal
 */
final readonly class AvatarQueries
{
    public function __construct(private Connection $connection) {}

    /** Advance the common account revision when its avatar relationship changes. */
    public function save(string $account, ?string $asset): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET avatar_asset_id=?,version=version+1 WHERE id=?',
            [$asset, $account],
        );
    }
}
