<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Security;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/** Symfony's default CacheStorage ignores save(false); security state must fail closed.
 * @internal
 */
final readonly class LimiterStorage implements StorageInterface
{
    public function __construct(private CacheItemPoolInterface $pool) {}

    public function save(LimiterStateInterface $state): void
    {
        $item = $this->pool->getItem(hash('sha256', $state->getId()));
        $item->set($state);
        if (null !== $state->getExpirationTime()) {
            $item->expiresAfter($state->getExpirationTime());
        }
        if (!$this->pool->save($item)) {
            throw new EnvironmentFailure(
                'security.state_write_failed',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
    }

    public function fetch(string $id): ?LimiterStateInterface
    {
        $item = $this->pool->getItem(hash('sha256', $id));
        if (!$item->isHit()) {
            return null;
        }
        $value = $item->get();
        if (!$value instanceof LimiterStateInterface) {
            throw new EnvironmentFailure(
                'security.state_invalid',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }

        return $value;
    }

    public function delete(string $id): void
    {
        if (!$this->pool->deleteItem(hash('sha256', $id))) {
            throw new EnvironmentFailure(
                'security.state_delete_failed',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
    }
}
