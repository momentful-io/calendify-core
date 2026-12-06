<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Privacy;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use InvalidArgumentException;
use RuntimeException;

/** Synthetic installed host port; deliberately contains no real filesystem or private payload. */
final class ErasureRecoveryCleanup implements AccountStateCleanup
{
    public bool $ready = true;
    public bool $canFinish = true;
    public bool $hasPrivateState = true;
    public ?Identity $lastAccount = null;
    public int $calls = 0;

    public function __construct(private readonly string $registration = 'synthetic.restored_host.1') {}

    public function key(): string
    {
        return $this->registration;
    }

    public function assertReady(): void
    {
        if (!$this->ready) {
            throw new RuntimeException('synthetic.host_not_ready');
        }
    }

    public function erase(Identity $account, int $limit): bool
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('synthetic.invalid_limit');
        }
        ++$this->calls;
        $this->lastAccount = $account;
        if (!$this->canFinish) {
            return false;
        }
        $this->hasPrivateState = false;

        return true;
    }
}
