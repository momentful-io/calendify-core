<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables;
use LogicException;

/** Closed ownership grammar; collection membership and editorial grants are separate facts. */
final readonly class OwnershipTarget
{
    public function __construct(public string $kind, public Identity $id)
    {
        if (!\in_array($kind, ['publisher', 'publication', 'media', 'run'], true)) {
            throw new InvalidInput('ownership.invalid_target');
        }
    }

    public function table(): string
    {
        return SchemaTables::ownership($this->kind);
    }

    public function column(): string
    {
        return match ($this->kind) {
            'publisher' => 'publisher_id',
            'publication' => 'publication_id',
            'media' => 'media_asset_id',
            'run' => 'collection_run_id',
            default => throw new LogicException('ownership.invalid_target'),
        };
    }
}
