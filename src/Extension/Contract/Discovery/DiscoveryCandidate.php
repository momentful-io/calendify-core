<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Discovery;

use Calendify\Core\Api\Value\Identity;

/** Minimal currently admitted identity; no text, payload, owner or private preference. */
final readonly class DiscoveryCandidate
{
    public function __construct(public Identity $id, public string $kind, public ?string $type) {}

    public function key(): string
    {
        return $this->kind . ':' . $this->id;
    }
}
