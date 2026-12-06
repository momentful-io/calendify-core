<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

use Calendify\Core\Api\Value\Identity;

/** Current credential restrictions loaded under the account/credential guards. */
final readonly class ClientGrant
{
    /** @param list<string> $actions */
    public function __construct(
        public Identity $credential,
        public ?string $publisher,
        public ?string $publication,
        public array $actions,
    ) {}

    public function permits(string $action, ?string $publisher, ?string $publication): bool
    {
        return \in_array($action, $this->actions, true)
            && ((null !== $this->publisher && $this->publisher === $publisher)
                || (null !== $this->publication
                    && $this->publication === $publication));
    }
}
