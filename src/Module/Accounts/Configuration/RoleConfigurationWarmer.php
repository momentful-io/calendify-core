<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Configuration;

use Calendify\Core\Api\Operations\SystemConfigurationInterface;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/** Resolve validated policy during deployment cache warm-up, without database/security storage.
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
final class RoleConfigurationWarmer implements CacheWarmerInterface
{
    public function __construct(
        private readonly RoleRules $rules,
        private readonly ?SystemConfigurationInterface $configuration = null,
    ) {}

    public function isOptional(): bool
    {
        return false;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $this->rules->keys();
        $this->configuration?->inspect();

        return [];
    }
}
