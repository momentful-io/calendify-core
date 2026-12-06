<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Doctrine\DBAL\Exception\RetryableException;
use RuntimeException;

/** The source set changed before the target lock; retry the complete database transaction.
 * @internal
 */
final class SourceLockSetChanged extends RuntimeException implements RetryableException
{
    public function __construct()
    {
        parent::__construct('write.source_lock_set_changed');
    }
}
