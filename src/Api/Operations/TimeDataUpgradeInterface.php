<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface TimeDataUpgradeInterface
{
    /** @return array<string,mixed> Public runtime versions and safe progress, never source rows. */
    public function status(): array;

    /** Begin or explicitly restart from authored values. Never clears unrelated maintenance.
     * @return array<string,mixed>
     */
    public function start(bool $restart = false): array;

    /** One atomic source batch and durable cursor. A failed batch leaves prior progress intact.
     * @return array<string,mixed>
     */
    public function advance(int $limit = 100): array;
}
