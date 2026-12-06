<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Privacy;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use RuntimeException;

final class RecordingAccountCleanup implements AccountStateCleanup
{
    public int $checks = 0;
    public int $erases = 0;
    public bool $ready = true;
    public ?Identity $lastErased = null;

    public function __construct(private readonly string $participantKey = 'synthetic.cleanup.1') {}

    public function key(): string
    {
        return $this->participantKey;
    }

    public function assertReady(): void
    {
        ++$this->checks;
        if (!$this->ready) {
            throw new RuntimeException('synthetic.unmanaged_private_state');
        }
    }

    public function erase(Identity $account, int $limit): bool
    {
        ++$this->erases;
        $this->lastErased = $account;

        return $limit > 0;
    }
}
